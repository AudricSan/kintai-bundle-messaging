<?php

declare(strict_types=1);

namespace Kintai\Bundles\Messaging\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Kintai\Bundles\Messaging\Messagerie;
use Kintai\Bundles\Messaging\TypeNouveauMessage;

/**
 * Création d'une conversation. Acteurs : 1 = Alice (magasin 10 : voir, écrire, supprimer) ; 2 = Bob et 3 = Carl (membres
 * du magasin 10) ; 4 = Dina (membre et droits du magasin 11) ; 5 = Eve (compte désactivé, magasin 10) ; 6 = Fred (membre
 * du magasin 10, lecture seule) ; 7 = Gus (propriétaire, droits globaux, membre d'aucun magasin) ; 8 = Hana (membre
 * inactif du magasin 10).
 */
final class MessagerieCreationTest extends TestCase
{
    private CarbonImmutable $maintenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->maintenant = CarbonImmutable::parse('2027-03-10 12:00:00', 'UTC');

        foreach ([1 => 'Alice', 2 => 'Bob', 3 => 'Carl', 4 => 'Dina', 6 => 'Fred', 7 => 'Gus', 8 => 'Hana'] as $id => $nom) {
            $this->utilisateur($id, $nom);
        }
        $this->utilisateur(5, 'Eve', false);

        $this->magasin(10);
        $this->magasin(11);
        $this->magasin(12, supprimeLe: '2027-01-01 00:00:00');

        foreach ([1, 2, 3, 5, 6] as $id) {
            $this->affecter($id, 10);
        }
        $this->affecter(8, 10, false);
        $this->affecter(4, 11);
        $this->affecter(1, 12);

        foreach ([1, 2, 3] as $id) {
            $this->droits($id, ['messaging.view', 'messaging.send', 'messaging.delete'], 10);
        }
        $this->droits(4, ['messaging.view', 'messaging.send', 'messaging.delete'], 11);
        $this->droits(6, ['messaging.view'], 10);
        $this->droits(7, ['messaging.view', 'messaging.send', 'messaging.delete']);
    }

    public function test_cas_nominal(): void
    {
        $id = Messagerie::creer(1, 10, '  Planning de samedi ', "  Qui peut échanger ?\n", [2, 3], $this->maintenant);

        $fil = DB::table('messaging_threads')->where('id', $id)->first();
        $this->assertSame(10, (int) $fil->store_id);
        $this->assertSame(1, (int) $fil->creator_id);
        $this->assertSame('Planning de samedi', $fil->subject);
        $this->assertSame('2027-03-10 12:00:00', $fil->last_message_at);

        $message = DB::table('messaging_messages')->where('thread_id', $id)->first();
        $this->assertSame('Qui peut échanger ?', $message->body);
        $this->assertSame(1, (int) $message->sender_id);
        $this->assertSame('2027-03-10 12:00:00', $message->sent_at);

        $lu = DB::table('messaging_participants')->where('thread_id', $id)->pluck('is_read', 'user_id')->map(fn ($v): bool => (bool) $v)->all();
        $this->assertSame([1 => true, 2 => false, 3 => false], $lu);
    }

    public function test_un_proprietaire_global_ecrit_a_des_membres_du_magasin(): void
    {
        $id = Messagerie::creer(7, 10, 'Annonce', 'Bonjour', [1, 2], $this->maintenant);

        $this->assertSame([1, 2, 7], DB::table('messaging_participants')->where('thread_id', $id)->orderBy('user_id')->pluck('user_id')->map(intval(...))->all());
    }

    public function test_sans_droit_d_ecriture_dans_ce_magasin_c_est_refuse(): void
    {
        foreach ([[6, 10], [4, 10], [1, 11]] as [$acteur, $magasin]) {
            try {
                Messagerie::creer($acteur, $magasin, 'Objet', 'Texte', [2], $this->maintenant);
                $this->fail("acteur {$acteur} magasin {$magasin} aurait dû être refusé");
            } catch (AuthorizationException) {
                $this->assertSame(0, DB::table('messaging_threads')->count());
            }
        }
    }

    public function test_un_magasin_inconnu_ou_supprime_est_refuse(): void
    {
        foreach ([99, 12] as $magasin) {
            $this->assertRefus('store_id', fn () => Messagerie::creer(7, $magasin, 'Objet', 'Texte', [1], $this->maintenant));
        }
    }

    public function test_objet_et_message_sont_obligatoires_et_bornes(): void
    {
        $this->assertRefus('subject', fn () => Messagerie::creer(1, 10, '   ', 'Texte', [2], $this->maintenant));
        $this->assertRefus('subject', fn () => Messagerie::creer(1, 10, str_repeat('a', Messagerie::OBJET_MAX + 1), 'Texte', [2], $this->maintenant));
        $this->assertRefus('body', fn () => Messagerie::creer(1, 10, 'Objet', " \n ", [2], $this->maintenant));
        $this->assertRefus('body', fn () => Messagerie::creer(1, 10, 'Objet', str_repeat('a', Messagerie::MESSAGE_MAX + 1), [2], $this->maintenant));

        // Limites exactes acceptées (en caractères, pas en octets).
        $id = Messagerie::creer(1, 10, str_repeat('é', Messagerie::OBJET_MAX), str_repeat('é', Messagerie::MESSAGE_MAX), [2], $this->maintenant);
        $this->assertGreaterThan(0, $id);
    }

    public function test_les_destinataires_sont_controles(): void
    {
        // Aucun destinataire, ou soi-même seulement.
        $this->assertRefus('recipients', fn () => Messagerie::creer(1, 10, 'Objet', 'Texte', [], $this->maintenant));
        $this->assertRefus('recipients', fn () => Messagerie::creer(1, 10, 'Objet', 'Texte', [1], $this->maintenant));
        // Membre d'un autre magasin, compte désactivé, appartenance inactive, inexistant, non membre (propriétaire global).
        foreach ([4, 5, 8, 99, 7] as $destinataire) {
            $this->assertRefus('recipients', fn () => Messagerie::creer(1, 10, 'Objet', 'Texte', [2, $destinataire], $this->maintenant));
        }

        $this->assertSame(0, DB::table('messaging_threads')->count());
        $this->assertSame(0, DB::table('messaging_messages')->count());
        $this->assertSame(0, DB::table('messaging_participants')->count());
        $this->assertSame([], $this->notifications->envois);
    }

    public function test_soi_meme_et_les_doublons_sont_ecartes_sans_erreur(): void
    {
        $id = Messagerie::creer(1, 10, 'Objet', 'Texte', [1, 2, 2], $this->maintenant);

        $this->assertSame(2, DB::table('messaging_participants')->where('thread_id', $id)->count());
    }

    public function test_les_destinataires_seuls_sont_notifies(): void
    {
        $this->langue('fr');
        $id = Messagerie::creer(1, 10, str_repeat('x', 100), 'Texte', [2, 3], $this->maintenant);

        $this->assertCount(1, $this->notifications->envois);
        $envoi = $this->notifications->envois[0];
        $this->assertSame([2, 3], $envoi['destinataires']);
        $this->assertSame(TypeNouveauMessage::IDENTIFIANT, $envoi['type']);
        $this->assertSame('messaging.notif_new_thread', $envoi['titre']);
        $this->assertSame('Alice', $envoi['params']['sender']);
        $this->assertSame(mb_strimwidth(str_repeat('x', 100), 0, 60, '…'), $envoi['params']['subject']);
        $this->assertSame("/extensions/messaging/{$id}", $envoi['chemin']);
    }

    public function test_un_echec_de_notification_ne_fait_pas_perdre_le_message(): void
    {
        $this->notifications->echoue = true;

        $id = Messagerie::creer(1, 10, 'Objet', 'Texte', [2], $this->maintenant);

        $this->assertSame(1, DB::table('messaging_messages')->where('thread_id', $id)->count());
        $this->assertCount(1, $this->journal->getRecords(), 'un avertissement est journalisé');
    }

    /** @param  callable(): mixed  $action */
    private function assertRefus(string $champ, callable $action): void
    {
        try {
            $action();
            $this->fail("Refus attendu sur {$champ}");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($champ, $e->errors());
        }
    }
}
