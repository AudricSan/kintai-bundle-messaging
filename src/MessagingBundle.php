<?php

declare(strict_types=1);

namespace Kintai\Bundles\Messaging;

use Kintai\Contract\Bundle;
use Kintai\Contract\Navigation;
use Kintai\Contract\Notifications\TypeDeNotification;

/**
 * Bundle officiel « messagerie » : conversations entre membres d'un même magasin (objet, fil de messages, non lus,
 * masquage individuel), avec notification « nouveau message » qui respecte les préférences de chaque destinataire
 * (révision 4 du contrat). Il ne dépend que du contrat du noyau (`Kintai\Contract`) et lit les tables `users`, `stores`,
 * `store_user` et les rôles du noyau par requêtes.
 */
final class MessagingBundle extends Bundle
{
    public function routes(): string
    {
        return 'routes.php';
    }

    public function vues(): string
    {
        return 'resources/views';
    }

    public function langues(): string
    {
        return 'lang';
    }

    public function migrations(): string
    {
        return 'database/migrations';
    }

    /**
     * `view` : lire ses conversations ; `send` : écrire, répondre (dans les magasins où le droit est détenu) ;
     * `delete` : masquer une conversation de sa liste et supprimer ses propres messages.
     *
     * @return array<string, list<string>>
     */
    public function permissions(): array
    {
        return ['messaging' => ['view', 'send', 'delete']];
    }

    /** @return list<Navigation> */
    public function navigation(): array
    {
        return [new Navigation('messaging.nav', 'index', 'messaging.view', 50)];
    }

    /** @return list<TypeDeNotification> */
    public function typesNotification(): array
    {
        return [new TypeNouveauMessage];
    }
}
