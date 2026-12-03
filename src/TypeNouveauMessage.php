<?php

declare(strict_types=1);

namespace Kintai\Bundles\Messaging;

use Kintai\Contract\Notifications\TypeDeNotification;

/** « Nouveau message » : réglable par l'utilisateur dans ses préférences ; identifiant global `messaging:nouveau_message`. */
final class TypeNouveauMessage implements TypeDeNotification
{
    public const IDENTIFIANT = 'messaging:nouveau_message';

    public function cle(): string
    {
        return 'nouveau_message';
    }

    public function libelle(): string
    {
        return 'messaging.notif_type';
    }
}
