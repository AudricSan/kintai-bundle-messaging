<?php

declare(strict_types=1);

namespace Kintai\Bundles\Messaging\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Kintai\Bundles\Messaging\Messagerie;
use Kintai\Bundles\Messaging\TypeNouveauMessage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Lecture, réponse, masquage, suppression : un utilisateur ne touche que ses conversations. Acteurs : 1 Alice, 2 Bob,
 * 3 Carl (magasin 10, tous droits), 4 Dina (magasin 11, tous droits), 6 Fred (magasin 10, lecture seule), 7 Gus (global).
 * Trois fils : A (Alice, Bob), B (Carl, Alice) et C (Gus, Dina, magasin 11) servent aux croisements.
 */
final class MessagerieProtectionTest extends TestCase
{
    private CarbonImmutable $maintenant;

    /** Alice -> Bob */
    private int $filA;

    /** Carl -> Alice */
    private int $filB;

    /** Gus -> Dina (magasin 11) */
    private int $filC;

    protected function setUp(): void
    {
        parent::setUp();

        $this->maintenant = CarbonImmutable::parse('2027-03-10 12:00:00', 'UTC');

        foreach ([1 => 'Alice', 2 => 'Bob', 3 => 'Carl', 4 => 'Dina', 6 => 'Fred', 7 => 'Gus'] as $id => $nom) {
            $this->utilisateur($id, $nom);
        }
        $this->magasin(10);
        $this->magasin(11);

        foreach ([1, 2, 3, 6] as $id) {
            $this->affecter($id, 10);
        }
        $this->affecter(4, 11);
        $this->affecter(7, 11);

        foreach ([1, 2, 3] as $id) {
            $this->droits($id, ['messaging.view', 'messaging.send', 'messaging.delete'], 10);
        }
        $this->droits(4, ['messaging.view', 'messaging.send', 'messaging.delete'], 11);
        $this->droits(6, ['messaging.view'], 10);
        $this->droits(7, ['messaging.view', 'messaging.send', 'messaging.delete']);

        $this->filA = Messagerie::creer(1, 10, 'Fil A', 'Premier message de A', [2], $this->maintenant);
        $this->filB = Messagerie::creer(3, 10, 'Fil B', 'Message de Carl', [1], $this->maintenant->addMinute());
        $this->filC = Messagerie::creer(7, 11, 'Fil C', 'Secret de Gus et Dina', [4], $this->maintenant->addMinutes(2));
        $this->notifications->envois = [];
    }

    /** @param  callable(): mixed  $action */
    private function assertIntrouvable(callable $action, string $contexte = ''): void
    {
        try {
            $action();
            $this->fail('404 attendu '.$contexte);
        } catch (NotFoundHttpException) {
            $this->addToAssertionCount(1);
        }
    }

    // ── Liste ───────────────────────────────────────────────────────────────────

    public function test_la_liste_ne_contient_que_les_conversations_de_l_utilisateur(): void
    {
        $this->assertSame([$this->filB, $this->filA], $this->ids(Messagerie::conversations(1)));
        $this->assertSame([$this->filA], $this->ids(Messagerie::conversations(2)));
        $this->assertSame([$this->filC], $this->ids(Messagerie::conversations(4)));
        // Un propriétaire global qui n'est pas participant ne voit rien de plus.
        $this->assertSame([$this->filC], $this->ids(Messagerie::conversations(7)));
        $this->assertSame([], Messagerie::conversations(6));
        $this->assertSame([], Messagerie::conversations(99));
    }

    public function test_onglets_envoyes_et_non_lus_et_donnees_de_la_ligne(): void
    {
        $this->assertSame([$this->filA], $this->ids(Messagerie::conversations(1, 'envoyes')));
        $this->assertSame([$this->filB], $this->ids(Messagerie::conversations(1, 'non_lus')));
        $this->assertSame([$this->filA], $this->ids(Messagerie::conversations(2, 'non_lus')));

        $ligne = Messagerie::conversations(2)[0];
        $this->assertSame('Fil A', $ligne->subject);
        $this->assertSame('Magasin 10', $ligne->magasin);
        $this->assertSame('Alice', $ligne->createur);
        $this->assertSame('Premier message de A', $ligne->dernier_message);
        $this->assertSame('Alice', $ligne->dernier_auteur);
        $this->assertTrue($ligne->non_lue);
    }

    public function test_la_liste_est_triee_par_dernier_message(): void
    {
        Messagerie::repondre(2, $this->filA, 'Réponse récente', $this->maintenant->addHour());

        $this->assertSame([$this->filA, $this->filB], $this->ids(Messagerie::conversations(1)));
    }

    public function test_la_perte_du_droit_de_lecture_du_magasin_masque_les_conversations(): void
    {
        DB::table('role_permissions')->where('cle', 'messaging.view')->delete();

        $this->assertSame([], Messagerie::conversations(1));
        $this->assertIntrouvable(fn () => Messagerie::ouvrir(1, $this->filA));
    }

    // ── Lecture ─────────────────────────────────────────────────────────────────

    public function test_ouvrir_marque_lu_et_renvoie_fil_messages_participants(): void
    {
        $fil = Messagerie::ouvrir(2, $this->filA);

        $this->assertSame('Fil A', $fil['conversation']->subject);
        $this->assertSame(['Premier message de A'], array_map(fn ($m): string => $m->body, $fil['messages']));
        $this->assertSame('Alice', $fil['messages'][0]->auteur);
        $this->assertEqualsCanonicalizing(['Alice', 'Bob'], array_map(fn ($p): string => $p->nom, $fil['participants']));
        $this->assertTrue((bool) DB::table('messaging_participants')->where('thread_id', $this->filA)->where('user_id', 2)->value('is_read'));
    }

    public function test_un_non_participant_ne_peut_rien_faire_sur_un_fil_et_obtient_404(): void
    {
        // Bob lit le fil B (Carl-Alice), Dina le fil A, Alice le fil C, Fred et Gus (propriétaire global) le fil A.
        foreach ([[2, $this->filB], [4, $this->filA], [1, $this->filC], [6, $this->filA], [7, $this->filA], [99, $this->filA]] as [$acteur, $fil]) {
            $this->assertIntrouvable(fn () => Messagerie::ouvrir($acteur, $fil), "ouvrir {$acteur}/{$fil}");
            $this->assertIntrouvable(fn () => Messagerie::repondre($acteur, $fil, 'Intrusion', $this->maintenant), "répondre {$acteur}/{$fil}");
            $this->assertIntrouvable(fn () => Messagerie::masquer($acteur, $fil), "masquer {$acteur}/{$fil}");
            $message = (int) DB::table('messaging_messages')->where('thread_id', $fil)->value('id');
            $this->assertIntrouvable(fn () => Messagerie::supprimerMessage($acteur, $fil, $message), "supprimer {$acteur}/{$fil}");
        }

        $this->assertIntrouvable(fn () => Messagerie::ouvrir(1, 9999), 'fil inconnu');
        // Rien n'a bougé.
        $this->assertSame(3, DB::table('messaging_messages')->count());
        $this->assertSame(6, DB::table('messaging_participants')->count());
        $this->assertSame(0, DB::table('messaging_participants')->whereNotNull('hidden_at')->count());
    }

    // ── Réponse ─────────────────────────────────────────────────────────────────

    public function test_repondre_ajoute_le_message_remet_non_lu_et_notifie_les_autres(): void
    {
        $this->langue('fr');
        Messagerie::ouvrir(1, $this->filA);

        $messageId = Messagerie::repondre(2, $this->filA, '  Je prends le samedi  ', $this->maintenant->addHour());

        $message = DB::table('messaging_messages')->where('id', $messageId)->first();
        $this->assertSame('Je prends le samedi', $message->body);
        $this->assertSame(2, (int) $message->sender_id);
        $this->assertSame('2027-03-10 13:00:00', DB::table('messaging_threads')->where('id', $this->filA)->value('last_message_at'));
        $this->assertFalse((bool) DB::table('messaging_participants')->where('thread_id', $this->filA)->where('user_id', 1)->value('is_read'));
        $this->assertTrue((bool) DB::table('messaging_participants')->where('thread_id', $this->filA)->where('user_id', 2)->value('is_read'));

        $this->assertCount(1, $this->notifications->envois);
        $this->assertSame([1], $this->notifications->envois[0]['destinataires']);
        $this->assertSame(TypeNouveauMessage::IDENTIFIANT, $this->notifications->envois[0]['type']);
        $this->assertSame('messaging.notif_new_reply', $this->notifications->envois[0]['titre']);
        $this->assertSame("/extensions/messaging/{$this->filA}", $this->notifications->envois[0]['chemin']);
    }

    public function test_repondre_exige_le_droit_d_ecriture_et_un_message_valide(): void
    {
        // Fred est participant mais en lecture seule.
        $fil = Messagerie::creer(1, 10, 'Pour Fred', 'Bonjour', [6], $this->maintenant);

        try {
            Messagerie::repondre(6, $fil, 'Réponse', $this->maintenant);
            $this->fail('403 attendu');
        } catch (AuthorizationException) {
            $this->assertSame(1, DB::table('messaging_messages')->where('thread_id', $fil)->count());
        }

        $this->expectException(ValidationException::class);
        Messagerie::repondre(2, $this->filA, '   ', $this->maintenant);
    }

    // ── Masquage ────────────────────────────────────────────────────────────────

    public function test_masquer_ne_retire_la_conversation_que_de_sa_liste(): void
    {
        $this->assertFalse(Messagerie::masquer(1, $this->filA));

        $this->assertSame([$this->filB], $this->ids(Messagerie::conversations(1)));
        $this->assertSame([$this->filA], $this->ids(Messagerie::conversations(2)));
        $this->assertIntrouvable(fn () => Messagerie::ouvrir(1, $this->filA), 'fil masqué');
        $this->assertIntrouvable(fn () => Messagerie::masquer(1, $this->filA), 'déjà masqué');
    }

    public function test_une_reponse_fait_reapparaitre_la_conversation_chez_ceux_qui_l_avaient_masquee(): void
    {
        Messagerie::masquer(1, $this->filA);
        Messagerie::repondre(2, $this->filA, 'Tu es là ?', $this->maintenant->addHour());

        $this->assertSame([$this->filA, $this->filB], $this->ids(Messagerie::conversations(1)));
        $this->assertTrue(Messagerie::conversations(1)[0]->non_lue);
        // Le masqueur est bien notifié, comme les autres.
        $this->assertSame([1], $this->notifications->envois[0]['destinataires']);
    }

    public function test_la_conversation_est_effacee_quand_tous_les_participants_l_ont_masquee(): void
    {
        Messagerie::masquer(1, $this->filA);
        $this->assertTrue(Messagerie::masquer(2, $this->filA));

        $this->assertSame(0, DB::table('messaging_threads')->where('id', $this->filA)->count());
        $this->assertSame(0, DB::table('messaging_messages')->where('thread_id', $this->filA)->count());
        $this->assertSame(0, DB::table('messaging_participants')->where('thread_id', $this->filA)->count());
        // Les autres fils sont intacts.
        $this->assertSame(2, DB::table('messaging_threads')->count());
    }

    public function test_masquer_exige_le_droit_delete(): void
    {
        DB::table('role_permissions')->where('cle', 'messaging.delete')->delete();

        $this->expectException(AuthorizationException::class);
        Messagerie::masquer(1, $this->filA);
    }

    // ── Suppression d'un message ────────────────────────────────────────────────

    public function test_on_ne_supprime_que_ses_propres_messages_du_fil(): void
    {
        $mien = Messagerie::repondre(2, $this->filA, 'À effacer', $this->maintenant->addHour());
        $deAlice = (int) DB::table('messaging_messages')->where('thread_id', $this->filA)->where('sender_id', 1)->value('id');

        try {
            Messagerie::supprimerMessage(2, $this->filA, $deAlice);
            $this->fail('403 attendu');
        } catch (AuthorizationException) {
            $this->assertSame(1, DB::table('messaging_messages')->where('id', $deAlice)->count());
        }

        Messagerie::supprimerMessage(2, $this->filA, $mien);
        $this->assertSame(0, DB::table('messaging_messages')->where('id', $mien)->count());
    }

    public function test_un_message_d_un_autre_fil_est_refuse_meme_pour_son_auteur(): void
    {
        // Le message du fil B est désigné sous le fil A, par un non-participant de A (Carl) puis par une participante de A (Alice).
        $messageB = (int) DB::table('messaging_messages')->where('thread_id', $this->filB)->value('id');

        $this->assertIntrouvable(fn () => Messagerie::supprimerMessage(3, $this->filA, $messageB), 'fil non participant');
        $this->assertIntrouvable(fn () => Messagerie::supprimerMessage(1, $this->filA, $messageB), 'message d\'un autre fil');
        $this->assertSame(1, DB::table('messaging_messages')->where('id', $messageB)->count());
    }

    // ── Cibles de création ──────────────────────────────────────────────────────

    public function test_les_cibles_de_creation_sont_les_magasins_ou_l_on_peut_ecrire_avec_leurs_membres(): void
    {
        $cibles = Messagerie::cibles(1);
        $this->assertSame([10], array_keys($cibles));
        $this->assertSame('Magasin 10', $cibles[10]['nom']);
        $this->assertEqualsCanonicalizing([2, 3, 6], array_keys($cibles[10]['membres']));

        $this->assertSame([], Messagerie::cibles(6));
        // Droit global : tous les magasins actifs, mais seulement leurs membres.
        $this->assertSame([10, 11], array_keys(Messagerie::cibles(7)));
        $this->assertSame([4], array_keys(Messagerie::cibles(7)[11]['membres']));
    }

    /**
     * @param  list<\stdClass>  $lignes
     * @return list<int>
     */
    private function ids(array $lignes): array
    {
        return array_map(fn (\stdClass $ligne): int => (int) $ligne->id, $lignes);
    }
}
