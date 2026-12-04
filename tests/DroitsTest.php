<?php

declare(strict_types=1);

namespace Kintai\Bundles\Messaging\Tests;

use Kintai\Bundles\Messaging\Messagerie;
use Kintai\Contract\Droits\DroitsMagasin;

/**
 * Le bundle lit ses droits dans le service `DroitsMagasin` du contrat (faux ici, même sémantique que le noyau) :
 * périmètre nul = rôle global, liste = magasins du rôle, liste vide = aucun droit.
 */
final class DroitsTest extends TestCase
{
    private DroitsMagasin $droitsContrat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->droits(1, ['messaging.view', 'messaging.create']);          // global
        $this->droits(2, ['messaging.view'], 10);                    // magasin 10
        $this->droits(2, ['messaging.manage', 'messaging.view'], 11);      // magasin 11 (doublon de view)

        $this->droitsContrat = app(DroitsMagasin::class);
    }

    public function test_un_droit_global_vaut_pour_tout_magasin_et_pour_l_organisation(): void
    {
        $this->assertNull($this->droitsContrat->magasinsPour(1, 'messaging.create'));
        $this->assertTrue($this->droitsContrat->peut(1, 'messaging.create'));
        $this->assertTrue($this->droitsContrat->peut(1, 'messaging.create', 99));
        $this->assertFalse($this->droitsContrat->peut(1, 'messaging.manage', 99));
    }

    public function test_un_droit_de_magasin_ne_vaut_que_pour_ce_magasin(): void
    {
        $this->assertSame([10, 11], $this->droitsContrat->magasinsPour(2, 'messaging.view'));
        $this->assertTrue($this->droitsContrat->peut(2, 'messaging.view', 10));
        $this->assertFalse($this->droitsContrat->peut(2, 'messaging.view', 12));
    }

    public function test_quelque_part_ne_suffit_pas_pour_l_organisation(): void
    {
        $this->assertFalse($this->droitsContrat->peut(2, 'messaging.manage'));
        $this->assertTrue($this->droitsContrat->peut(2, 'messaging.manage', 11));
    }

    public function test_sans_droit_rien_n_est_permis(): void
    {
        $this->assertSame([], $this->droitsContrat->magasinsPour(3, 'messaging.view'));
        $this->assertFalse($this->droitsContrat->peut(3, 'messaging.view', 10));
        $this->assertFalse($this->droitsContrat->peut(3, 'messaging.view'));
    }

    public function test_le_bundle_se_sert_du_service_lie_au_conteneur(): void
    {
        // Sans aucun droit, le bundle ne montre rien : le périmètre vient bien du service lié.
        $this->utilisateur(3, 'Sans droit');
        $this->assertSame([], Messagerie::conversations(3));
    }
}
