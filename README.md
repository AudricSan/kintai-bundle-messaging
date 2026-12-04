# kintai-bundle-messaging

Bundle officiel **messagerie** de Kintai (slug `messaging`) : conversations entre membres d'un même magasin (objet, fil de
messages, non lus, masquage individuel) et notification « nouveau message ».

## Fonctionnement

- **Page** `/extensions/messaging` (menu « Messagerie ») : liste des conversations (onglets Toutes / Envoyées / Non lues),
  nouveau message, fil, réponse, retrait de sa liste, suppression de son message. Une seule surface pour tous (l'ancien bundle
  dupliquait `/admin/messages` et `/employee/messages`).
- **Écrire** : `messaging.send` **dans le magasin visé** (rôle global ou rôle de ce magasin). Les destinataires doivent être
  des comptes actifs, membres actifs de ce magasin (appartenance `store_user`) ; soi-même et les doublons sont ignorés.
  Objet : 150 caractères au plus ; message : 5000.
- **Lire** : seulement les conversations auxquelles on participe, et dans les magasins où l'on détient `messaging.view`.
  Un non-participant, une conversation masquée ou inconnue répondent **404** (aucune fuite sur l'existence d'un fil) ; un
  propriétaire à droits globaux n'est pas pour autant participant.
- **Répondre** : `messaging.send`. Le fil repasse « non lu » chez les autres, et réapparaît chez ceux qui l'avaient masqué.
- **Masquer** (`messaging.delete`) : retire le fil de sa seule liste ; effacé de la base quand tous les participants l'ont
  masqué. **Supprimer un message** (`messaging.delete`) : ses propres messages seulement, dans un fil auquel on participe.
- **Notification** : type `messaging:nouveau_message` (réglable dans les préférences de chaque utilisateur), envoyée par
  `Kintai\Contract\Notifications\Notificateur` aux autres participants, après l'enregistrement du message. Un échec d'envoi est
  journalisé et n'annule jamais le message.
- **Bundle désactivé** : plus de menu ni de routes ; les conversations restent en base.

## Permissions

`messaging.view`, `messaging.send`, `messaging.delete`. À l'activation, seul le rôle propriétaire les reçoit : les autres
rôles se règlent dans l'écran des rôles. Le middleware du noyau ne dit que « détenue quelque part » : le périmètre exact est
revérifié par magasin à chaque action par le service `DroitsMagasin` du contrat (périmètre nul = rôle global).

## Couplage au noyau

Le bundle n'importe rien de l'application (`App\`). Il lit par requêtes les tables du noyau `users` (`nom`, `actif`),
`stores` (`nom`, `actif`, `deleted_at`) et `store_user` (`actif`) : un changement de ce schéma côté noyau est à répercuter
dans `Messagerie`. Les droits viennent de `DroitsMagasin` (révision 6), les notifications de `Notificateur` (révision 4).
Contrat : `contrat` 1, `contrat_revision` 6.

## Données

Tables `messaging_threads`, `messaging_participants` (unique `thread_id, user_id`), `messaging_messages` (migration
`messaging_create_tables`). Pas de clés étrangères (tables du noyau hors du bundle) ; les suppressions sont explicites. Les
horodatages sont en UTC.

## Non porté de l'ancien bundle (voir le plan 7.2, « Suite »)

- Flux en direct (SSE) : la page se recharge à la main.
- API REST `/api/v1/messages/*`, ajout de participant à un fil existant.
- Pièces jointes (inexistantes dans l'ancien ; le contrat n'a pas de stockage de fichiers).
- Fonctionnalité « messages » activable par magasin, journal d'activité, webhooks.
- Notification marquée lue à l'ouverture du fil (pas de méthode au contrat), compteur de non lus dans le menu.
- Reprise des données de l'ancien schéma (`message_threads`, `thread_participants`, `thread_messages`).

## Tests

```
../kintai-app/vendor/bin/phpunit
```

Les tests s'appuient sur `kintai-app` voisin (ou `KINTAI_APP_PATH`) pour le contrat et Illuminate, dans un mini-conteneur
(SQLite en mémoire, tables du noyau reproduites, faux notificateur).

## Analyse statique

PHPStan niveau 6, sans baseline (`phpstan.neon`), avec le binaire et larastan de l'application hôte. Depuis la racine du bundle :

```
KINTAI_APP_PATH=D:/audri/Xamp/htdocs/kintai-app ../kintai-app/vendor/bin/phpstan analyse -c phpstan.neon --no-progress --memory-limit=1G
```

Toute erreur doit être corrigée : ni baseline ni `@phpstan-ignore`.
