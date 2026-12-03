<?php

declare(strict_types=1);

namespace Kintai\Bundles\Messaging\Http;

use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Kintai\Bundles\Messaging\Messagerie;

/**
 * Pages et actions de la messagerie. Le contrôleur ne décide rien : droits, participation et validation sont dans
 * `Messagerie`, qui lève 403/404/422 (rendus par le noyau).
 */
final class MessagingController
{
    private const ONGLETS = ['recus', 'envoyes', 'non_lus'];

    public function __construct(private readonly Factory $vues) {}

    public function index(Request $request): View
    {
        $onglet = $request->query('onglet');
        $onglet = is_string($onglet) && in_array($onglet, self::ONGLETS, true) ? $onglet : 'recus';

        return $this->vues->first(['messaging::index'], [
            'conversations' => Messagerie::conversations($this->utilisateur($request), $onglet),
            'onglet' => $onglet,
        ]);
    }

    public function create(Request $request): View
    {
        return $this->vues->first(['messaging::nouveau'], ['cibles' => Messagerie::cibles($this->utilisateur($request))]);
    }

    public function store(Request $request): RedirectResponse
    {
        $magasin = $request->input('store_id');
        $destinataires = $request->input('recipients');

        $filId = Messagerie::creer(
            $this->utilisateur($request),
            is_scalar($magasin) ? (int) $magasin : 0,
            $this->texte($request, 'subject'),
            $this->texte($request, 'body'),
            is_array($destinataires) ? array_values(array_map(fn (mixed $id): int => is_scalar($id) ? (int) $id : 0, $destinataires)) : [],
        );

        return redirect()->route('bundle.messaging.show', $filId)->with('statut', __('messaging.sent'));
    }

    public function show(Request $request): View
    {
        return $this->vues->first(['messaging::fil'], Messagerie::ouvrir($this->utilisateur($request), (int) $request->route('fil')) + ['utilisateur' => $this->utilisateur($request)]);
    }

    public function reply(Request $request): RedirectResponse
    {
        $filId = (int) $request->route('fil');
        Messagerie::repondre($this->utilisateur($request), $filId, $this->texte($request, 'body'));

        return redirect()->route('bundle.messaging.show', $filId)->with('statut', __('messaging.replied'));
    }

    public function hide(Request $request): RedirectResponse
    {
        Messagerie::masquer($this->utilisateur($request), (int) $request->route('fil'));

        return redirect()->route('bundle.messaging.index')->with('statut', __('messaging.hidden'));
    }

    public function destroyMessage(Request $request): RedirectResponse
    {
        $filId = (int) $request->route('fil');
        Messagerie::supprimerMessage($this->utilisateur($request), $filId, (int) $request->route('message'));

        return redirect()->route('bundle.messaging.show', $filId)->with('statut', __('messaging.message_deleted'));
    }

    private function utilisateur(Request $request): int
    {
        return (int) $request->user()?->id;
    }

    private function texte(Request $request, string $champ): string
    {
        $valeur = $request->input($champ);

        return is_string($valeur) ? $valeur : '';
    }
}
