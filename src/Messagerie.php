<?php

declare(strict_types=1);

namespace Kintai\Bundles\Messaging;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Kintai\Contract\Droits\DroitsMagasin;
use Kintai\Contract\Notifications\Notificateur;
use stdClass;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Règles de la messagerie (tables `messaging_threads`, `messaging_participants`, `messaging_messages`). Tout est
 * revérifié en base à chaque appel : ni un identifiant de fil ou de message, ni un identifiant de destinataire venus du
 * client ne prouvent un droit.
 *
 *  - lecture, réponse, masquage, suppression d'un message : participant seulement ; un non-participant, un fil masqué
 *    ou inconnu répondent tous 404 (aucune fuite sur l'existence d'un fil), de même qu'un fil dont le magasin sort du
 *    périmètre de `messaging.view` de l'utilisateur ;
 *  - création : `messaging.send` dans le magasin visé, destinataires = comptes actifs membres actifs de ce magasin ;
 *  - réponse : `messaging.send` ; masquage et suppression d'un message (le sien) : `messaging.delete` ;
 *  - masquer ne retire le fil que de sa liste ; un nouveau message le fait réapparaître (non lu) ; il est effacé quand
 *    tous les participants l'ont masqué.
 * Notification « nouveau message » : après validation de la transaction ; un échec d'envoi n'annule jamais le message.
 */
final class Messagerie
{
    public const OBJET_MAX = 150;

    public const MESSAGE_MAX = 5000;

    public const LIMITE_LISTE = 100;

    private const APERCU_NOTIFICATION = 60;

    /**
     * Conversations visibles de l'utilisateur, la plus récemment active d'abord. `$onglet` : `recus` (toutes), `envoyes`
     * (qu'il a ouvertes) ou `non_lus`. Chaque ligne porte : `magasin`, `createur`, `dernier_message`, `dernier_auteur`,
     * `non_lue`.
     *
     * @return list<stdClass>
     */
    public static function conversations(int $userId, string $onglet = 'recus'): array
    {
        $requete = self::filsVisibles($userId);

        if ($requete === null) {
            return [];
        }

        if ($onglet === 'envoyes') {
            $requete->where('t.creator_id', $userId);
        } elseif ($onglet === 'non_lus') {
            $requete->where('p.is_read', false);
        }

        /** @var list<stdClass> $fils */
        $fils = $requete
            ->select('t.*', 'p.is_read', 's.nom as magasin', 'c.nom as createur')
            ->orderByDesc('t.last_message_at')->orderByDesc('t.id')
            ->limit(self::LIMITE_LISTE)
            ->get()->all();

        $derniers = self::derniersMessages(array_map(fn (stdClass $fil): int => (int) $fil->id, $fils));

        foreach ($fils as $fil) {
            $dernier = $derniers[(int) $fil->id] ?? null;
            $fil->non_lue = ! (bool) $fil->is_read;
            $fil->dernier_message = $dernier->body ?? '';
            $fil->dernier_auteur = $dernier->auteur ?? null;
        }

        return $fils;
    }

    /**
     * Ouvre une conversation (la marque lue pour l'utilisateur) : `conversation`, `messages` (du plus ancien au plus
     * récent, avec `auteur`), `participants` (avec `nom`).
     *
     * @return array{conversation: stdClass, messages: list<stdClass>, participants: list<stdClass>}
     *
     * @throws NotFoundHttpException
     */
    public static function ouvrir(int $userId, int $filId, ?CarbonImmutable $maintenant = null): array
    {
        $fil = self::filDuParticipant($userId, $filId);

        if (! (bool) $fil->is_read) {
            DB::table('messaging_participants')->where('thread_id', $filId)->where('user_id', $userId)->update([
                'is_read' => true,
                'last_read_at' => ($maintenant ?? CarbonImmutable::now('UTC'))->utc()->format('Y-m-d H:i:s'),
            ]);
        }

        /** @var list<stdClass> $messages */
        $messages = DB::table('messaging_messages as m')
            ->leftJoin('users as u', 'u.id', '=', 'm.sender_id')
            ->where('m.thread_id', $filId)
            ->orderBy('m.sent_at')->orderBy('m.id')
            ->get(['m.*', 'u.nom as auteur'])->all();

        /** @var list<stdClass> $participants */
        $participants = DB::table('messaging_participants as p')
            ->leftJoin('users as u', 'u.id', '=', 'p.user_id')
            ->where('p.thread_id', $filId)
            ->orderBy('u.nom')
            ->get(['p.user_id', 'u.nom'])->all();

        return ['conversation' => $fil, 'messages' => $messages, 'participants' => $participants];
    }

    /**
     * Où l'utilisateur peut écrire : magasins actifs où il détient `messaging.send` (tous si rôle global), avec les
     * membres actifs auxquels écrire (hors lui-même). Format : id du magasin => `nom`, `membres` (id => nom).
     *
     * @return array<int, array{nom: string, membres: array<int, string>}>
     */
    public static function cibles(int $userId): array
    {
        $requete = DB::table('stores')->whereNull('deleted_at')->where('actif', true)->orderBy('nom');

        // Périmètre nul = rôle global : tous les magasins.
        $perimetre = self::droits()->magasinsPour($userId, 'messaging.send');

        if ($perimetre !== null) {
            $requete->whereIn('id', $perimetre);
        }

        $cibles = [];

        foreach ($requete->get(['id', 'nom']) as $magasin) {
            $cibles[(int) $magasin->id] = ['nom' => (string) $magasin->nom, 'membres' => []];
        }

        if ($cibles === []) {
            return [];
        }

        $membres = DB::table('store_user as su')
            ->join('users as u', 'u.id', '=', 'su.user_id')
            ->whereIn('su.store_id', array_keys($cibles))
            ->where('su.actif', true)->where('u.actif', true)
            ->where('u.id', '!=', $userId)
            ->orderBy('u.nom')
            ->get(['su.store_id', 'u.id', 'u.nom']);

        foreach ($membres as $membre) {
            $cibles[(int) $membre->store_id]['membres'][(int) $membre->id] = (string) $membre->nom;
        }

        return $cibles;
    }

    /**
     * Ouvre une conversation dans un magasin ; renvoie son identifiant.
     *
     * @param  list<int>  $destinataires  membres actifs du magasin (soi-même et les doublons sont ignorés)
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public static function creer(int $userId, int $magasinId, string $objet, string $corps, array $destinataires, ?CarbonImmutable $maintenant = null): int
    {
        $maintenant ??= CarbonImmutable::now('UTC');

        if (! self::droits()->peut($userId, 'messaging.send', $magasinId)) {
            throw new AuthorizationException(__('messaging.error_forbidden'));
        }

        $magasinExiste = DB::table('stores')->where('id', $magasinId)->whereNull('deleted_at')->where('actif', true)->exists();

        if (! $magasinExiste) {
            throw ValidationException::withMessages(['store_id' => __('messaging.error_store')]);
        }

        $objet = self::texte($objet, 'subject', self::OBJET_MAX, 'subject_required', 'subject_too_long');
        $corps = self::texte($corps, 'body', self::MESSAGE_MAX, 'body_required', 'body_too_long');
        $destinataires = array_values(array_diff(array_unique(array_map(intval(...), $destinataires)), [$userId]));

        if ($destinataires === []) {
            throw ValidationException::withMessages(['recipients' => __('messaging.error_recipients_required')]);
        }

        // Chaque destinataire doit être un compte actif, membre actif de CE magasin : sinon rien n'est écrit.
        $valides = DB::table('store_user as su')
            ->join('users as u', 'u.id', '=', 'su.user_id')
            ->where('su.store_id', $magasinId)->where('su.actif', true)->where('u.actif', true)
            ->whereIn('u.id', $destinataires)
            ->count();

        if ($valides !== count($destinataires)) {
            throw ValidationException::withMessages(['recipients' => __('messaging.error_recipient_invalid')]);
        }

        $instant = $maintenant->utc()->format('Y-m-d H:i:s');

        $filId = DB::transaction(function () use ($userId, $magasinId, $objet, $corps, $destinataires, $instant): int {
            $filId = (int) DB::table('messaging_threads')->insertGetId([
                'store_id' => $magasinId,
                'creator_id' => $userId,
                'subject' => $objet,
                'last_message_at' => $instant,
                'created_at' => $instant,
                'updated_at' => $instant,
            ]);

            DB::table('messaging_messages')->insert(['thread_id' => $filId, 'sender_id' => $userId, 'body' => $corps, 'sent_at' => $instant]);
            DB::table('messaging_participants')->insert(['thread_id' => $filId, 'user_id' => $userId, 'is_read' => true, 'last_read_at' => $instant]);

            foreach ($destinataires as $destinataire) {
                DB::table('messaging_participants')->insert(['thread_id' => $filId, 'user_id' => $destinataire, 'is_read' => false]);
            }

            return $filId;
        });

        self::notifier($destinataires, $userId, $objet, $filId, 'messaging.notif_new_thread');

        return $filId;
    }

    /**
     * Ajoute un message à une conversation dont on est participant ; renvoie l'identifiant du message.
     *
     * @throws AuthorizationException
     * @throws NotFoundHttpException
     * @throws ValidationException
     */
    public static function repondre(int $userId, int $filId, string $corps, ?CarbonImmutable $maintenant = null): int
    {
        $maintenant ??= CarbonImmutable::now('UTC');
        $fil = self::filDuParticipant($userId, $filId);

        if (! self::droits()->peut($userId, 'messaging.send', (int) $fil->store_id)) {
            throw new AuthorizationException(__('messaging.error_forbidden'));
        }

        $corps = self::texte($corps, 'body', self::MESSAGE_MAX, 'body_required', 'body_too_long');
        $instant = $maintenant->utc()->format('Y-m-d H:i:s');

        $messageId = DB::transaction(function () use ($userId, $filId, $corps, $instant): int {
            $messageId = (int) DB::table('messaging_messages')->insertGetId(['thread_id' => $filId, 'sender_id' => $userId, 'body' => $corps, 'sent_at' => $instant]);
            DB::table('messaging_threads')->where('id', $filId)->update(['last_message_at' => $instant, 'updated_at' => $instant]);
            // Chez les autres : non lue, et de retour dans la liste de ceux qui l'avaient masquée.
            DB::table('messaging_participants')->where('thread_id', $filId)->where('user_id', '!=', $userId)->update(['is_read' => false, 'hidden_at' => null]);
            DB::table('messaging_participants')->where('thread_id', $filId)->where('user_id', $userId)->update(['is_read' => true, 'last_read_at' => $instant]);

            return $messageId;
        });

        $autres = array_map(intval(...), DB::table('messaging_participants')->where('thread_id', $filId)->where('user_id', '!=', $userId)->orderBy('user_id')->pluck('user_id')->all());
        self::notifier($autres, $userId, (string) $fil->subject, $filId, 'messaging.notif_new_reply');

        return $messageId;
    }

    /**
     * Retire la conversation de SA liste. Renvoie vrai si elle a été effacée de la base (plus personne ne la voyait).
     *
     * @throws AuthorizationException
     * @throws NotFoundHttpException
     */
    public static function masquer(int $userId, int $filId, ?CarbonImmutable $maintenant = null): bool
    {
        $fil = self::filDuParticipant($userId, $filId);

        if (! self::droits()->peut($userId, 'messaging.delete', (int) $fil->store_id)) {
            throw new AuthorizationException(__('messaging.error_forbidden'));
        }

        $instant = ($maintenant ?? CarbonImmutable::now('UTC'))->utc()->format('Y-m-d H:i:s');

        return DB::transaction(function () use ($userId, $filId, $instant): bool {
            DB::table('messaging_participants')->where('thread_id', $filId)->where('user_id', $userId)->update(['hidden_at' => $instant, 'is_read' => true]);

            if (DB::table('messaging_participants')->where('thread_id', $filId)->whereNull('hidden_at')->exists()) {
                return false;
            }

            DB::table('messaging_messages')->where('thread_id', $filId)->delete();
            DB::table('messaging_participants')->where('thread_id', $filId)->delete();
            DB::table('messaging_threads')->where('id', $filId)->delete();

            return true;
        });
    }

    /**
     * Supprime un de SES messages dans une conversation dont il est participant.
     *
     * @throws AuthorizationException
     * @throws NotFoundHttpException
     */
    public static function supprimerMessage(int $userId, int $filId, int $messageId): void
    {
        $fil = self::filDuParticipant($userId, $filId);
        $message = DB::table('messaging_messages')->where('id', $messageId)->where('thread_id', $filId)->first();

        if ($message === null) {
            throw new NotFoundHttpException(__('messaging.error_not_found'));
        }

        if (! self::droits()->peut($userId, 'messaging.delete', (int) $fil->store_id) || (int) $message->sender_id !== $userId) {
            throw new AuthorizationException(__('messaging.error_delete_own_only'));
        }

        DB::table('messaging_messages')->where('id', $messageId)->delete();
    }

    /** Droits par magasin calculés par le noyau (contrat, révision 6). */
    private static function droits(): DroitsMagasin
    {
        return app(DroitsMagasin::class);
    }

    /** Fils de l'utilisateur, non masqués, dans le périmètre de `messaging.view` ; nul s'il n'a ce droit nulle part. */
    private static function filsVisibles(int $userId): ?Builder
    {
        $perimetre = self::droits()->magasinsPour($userId, 'messaging.view');
        $global = $perimetre === null;
        $magasins = $perimetre ?? [];

        if (! $global && $magasins === []) {
            return null;
        }

        $requete = DB::table('messaging_participants as p')
            ->join('messaging_threads as t', 't.id', '=', 'p.thread_id')
            ->leftJoin('stores as s', 's.id', '=', 't.store_id')
            ->leftJoin('users as c', 'c.id', '=', 't.creator_id')
            ->where('p.user_id', $userId)
            ->whereNull('p.hidden_at');

        if (! $global) {
            $requete->whereIn('t.store_id', $magasins);
        }

        return $requete;
    }

    /** Le fil (avec `is_read` de l'utilisateur), s'il est participant et le voit ; sinon il « n'existe pas » pour lui. */
    private static function filDuParticipant(int $userId, int $filId): stdClass
    {
        /** @var stdClass|null $fil */
        $fil = self::filsVisibles($userId)?->where('t.id', $filId)->first(['t.*', 'p.is_read', 's.nom as magasin', 'c.nom as createur']);

        return $fil ?? throw new NotFoundHttpException(__('messaging.error_not_found'));
    }

    /**
     * Dernier message de chaque fil : id du fil => message (`body`, `auteur`).
     *
     * @param  list<int>  $filsIds
     * @return array<int, stdClass>
     */
    private static function derniersMessages(array $filsIds): array
    {
        if ($filsIds === []) {
            return [];
        }

        $derniers = DB::table('messaging_messages')->whereIn('thread_id', $filsIds)->selectRaw('max(id) as id')->groupBy('thread_id')->pluck('id')->all();
        $resultat = [];

        foreach (DB::table('messaging_messages as m')->leftJoin('users as u', 'u.id', '=', 'm.sender_id')->whereIn('m.id', $derniers)->get(['m.thread_id', 'm.body', 'u.nom as auteur']) as $message) {
            $resultat[(int) $message->thread_id] = $message;
        }

        return $resultat;
    }

    /**
     * Notifie les destinataires par le contrat (préférences respectées par le noyau). Jamais bloquant : le message est
     * déjà enregistré, un échec est seulement journalisé.
     *
     * @param  list<int>  $destinataires
     */
    private static function notifier(array $destinataires, int $auteurId, string $objet, int $filId, string $titre): void
    {
        if ($destinataires === []) {
            return;
        }

        try {
            $nom = DB::table('users')->where('id', $auteurId)->value('nom');

            app(Notificateur::class)->envoyer(
                $destinataires,
                TypeNouveauMessage::IDENTIFIANT,
                $titre,
                ['sender' => is_string($nom) ? $nom : '#'.$auteurId, 'subject' => mb_strimwidth($objet, 0, self::APERCU_NOTIFICATION, '…')],
                "/extensions/messaging/{$filId}",
            );
        } catch (Throwable $e) {
            Log::warning("Messagerie : notification du fil {$filId} non envoyée : {$e->getMessage()}");
        }
    }

    /** Texte rogné, non vide et borné en caractères ; l'erreur est rattachée au champ. */
    private static function texte(string $texte, string $champ, int $max, string $cleVide, string $cleLong): string
    {
        $texte = trim($texte);

        if ($texte === '') {
            throw ValidationException::withMessages([$champ => __("messaging.error_{$cleVide}")]);
        }

        if (mb_strlen($texte) > $max) {
            throw ValidationException::withMessages([$champ => __("messaging.error_{$cleLong}", ['max' => $max])]);
        }

        return $texte;
    }
}
