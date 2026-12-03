<?php

declare(strict_types=1);

namespace Kintai\Bundles\Messaging\Tests;

use Kintai\Bundles\Messaging\Droits;

final class DroitsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->droits(1, ['messaging.view', 'messaging.create']);          // global
        $this->droits(2, ['messaging.view'], 10);                         // magasin 10
        $this->droits(2, ['messaging.manage', 'messaging.view'], 11);      // magasin 11 (doublon de view)
    }

    public function test_un_droit_global_vaut_pour_tout_magasin_et_pour_l_organisation(): void
    {
        $this->assertTrue(Droits::global(1, 'messaging.create'));
        $this->assertTrue(Droits::peut(1, 'messaging.create', null));
        $this->assertTrue(Droits::peut(1, 'messaging.create', 99));
        $this->assertFalse(Droits::peut(1, 'messaging.manage', 99));
    }

    public function test_un_droit_de_magasin_ne_vaut_que_pour_ce_magasin(): void
    {
        $this->assertFalse(Droits::global(2, 'messaging.view'));
        $this->assertSame([10, 11], Droits::magasins(2, 'messaging.view'));
        $this->assertTrue(Droits::peut(2, 'messaging.view', 10));
        $this->assertFalse(Droits::peut(2, 'messaging.view', 12));
    }

    public function test_quelque_part_ne_suffit_pas_pour_l_organisation(): void
    {
        $this->assertFalse(Droits::peut(2, 'messaging.manage', null));
        $this->assertTrue(Droits::peut(2, 'messaging.manage', 11));
    }

    public function test_sans_droit_rien_n_est_permis(): void
    {
        $this->assertFalse(Droits::global(3, 'messaging.view'));
        $this->assertSame([], Droits::magasins(3, 'messaging.view'));
        $this->assertFalse(Droits::peut(3, 'messaging.view', 10));
    }
}
