<?php

declare(strict_types=1);

namespace Kintai\Bundles\Messaging\Tests;

use Kintai\Contract\Notifications\Notificateur;
use RuntimeException;

/** Double du notificateur du noyau pour les tests : enregistre les envois, ou échoue si demandé. */
final class NotificateurEnregistre implements Notificateur
{
    /** @var list<array{destinataires: list<int>, type: string, titre: string, params: array<string, scalar|null>, chemin: string}> */
    public array $envois = [];

    public bool $echoue = false;

    public function envoyer(array $destinataires, string $type, string $titre, array $params, string $chemin): int
    {
        if ($this->echoue) {
            throw new RuntimeException('Panne d\'envoi simulée.');
        }

        $this->envois[] = compact('destinataires', 'type', 'titre', 'params', 'chemin');

        return count($destinataires);
    }
}
