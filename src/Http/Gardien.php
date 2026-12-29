<?php

namespace PhacoShare\Laravel\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use PhacoShare\Laravel\Api;
use PhacoShare\Laravel\PhacoShare;
use PhacoShare\Laravel\Refus;

/** Ce que la fenêtre de partage appelle. Seule la personne à qui est le document partage. */
final class Gardien
{
    private const ACTIONS = ['etat', 'partager', 'retirer', 'lien', 'couper', 'equipe', 'dissoudre', 'oublier'];

    public function __construct(private PhacoShare $phaco, private Api $api) {}

    public function __invoke(Request $request): JsonResponse
    {
        $non = fn (int $statut, string $code) => $this->dire($statut, ['error' => ['code' => $code]]);
        if (strlen($request->getContent()) > 200000) {
            return $non(413, 'too_large');
        }
        $c = $request->isJson() ? json_decode($request->getContent(), true) : null;
        if (! is_array($c)) {
            return $non(400, 'invalid_request');
        }
        try {
            if (in_array($c['action'] ?? null, ['formulaire', 'deposer'], true)) {       // pas de dépôts ici, mais « Vérifier mon installation » passe par là pour voir la clé
                if (is_string($c['passe'] ?? null)) {
                    $this->api->appeler('POST', 'links/open', ['token' => $c['passe']]);
                }

                return $non(404, 'not_found');
            }
            // Cette adresse n'a pas de jeton CSRF : la demande doit venir d'une page de l'appli.
            if (! $this->dIci($request)) {
                return $non(403, 'origin_not_allowed');
            }
            if (! in_array($c['action'] ?? null, self::ACTIONS, true) || ! is_string($c['document'] ?? null)) {
                return $non(400, 'invalid_request');
            }
            if (! $moi = $this->phaco->user()) {
                return $non(401, 'unauthorized');
            }
            if (! $d = $this->phaco->aPartager($c['document'], $moi)) {
                return $non(404, 'not_found');
            }

            return $this->dire(200, $this->agir($c, $d));
        } catch (Refus $e) {
            if (in_array($e->statut, [400, 404, 409, 429], true)) {
                return $non($e->statut, $e->motif);
            }
            Log::error($e->getMessage());

            return $non(502, 'unavailable');
        }
    }

    private function agir(array $c, array $d): array
    {
        ['id' => $id, 'owner' => $owner] = $d;
        $chemin = 'documents/'.rawurlencode($id);
        $garder = fn (string ...$cles) => array_filter(array_intersect_key($c, array_flip($cles)), fn ($v) => $v !== null);
        $this->api->appeler('PUT', $chemin, array_diff_key($d, ['id' => 1]));

        $action = $c['action'];
        $equipe = null;
        if ($action === 'partager') {
            $this->api->appeler('POST', 'shares', ['document' => $id] + $garder('email', 'name', 'team', 'role', 'expires_at'));
        }
        if ($action === 'lien') {
            $l = $this->api->appeler('POST', 'links', ['document' => $id] + $garder('expires_at', 'single_use', 'code') + (isset($c['role']) ? ['action' => $c['role']] : []));

            return ['url' => $l['url'], 'code' => $l['code'] ?? null];
        }
        if (in_array($action, ['retirer', 'couper', 'dissoudre'], true) || $action === 'equipe' && ! empty($c['id'])) {
            // L'identifiant doit appartenir à CE document, ou à CE propriétaire pour une équipe.
            $quoi = ['retirer' => 'shares', 'couper' => 'links'][$action] ?? 'teams';
            if (! is_string($c['id'] ?? null) || ! in_array($c['id'], array_column($this->api->appeler('GET', $chemin)[$quoi], 'id'), true)) {
                throw new Refus(404, 'not_found');
            }
            if ($action !== 'equipe') {
                $this->api->appeler('DELETE', $quoi.'/'.rawurlencode($c['id']));
            }
            $this->api->oublier();
        }
        if ($action === 'oublier') {
            $this->api->appeler('POST', 'contacts/forget', ['document' => $id] + $garder('email'));
        }
        if ($action === 'equipe') {
            $deja = ! empty($c['id']);
            $equipe = $this->api->appeler($deja ? 'PUT' : 'POST', $deja ? 'teams/'.rawurlencode($c['id']) : 'teams', ['owner' => $owner] + $garder('name', 'members'))['id'];
        }
        $f = $this->api->appeler('GET', $chemin);

        return ['title' => $f['title'], 'kind' => $f['kind'], 'roles' => $f['roles'], 'opens' => $f['opens'] ?? [], 'can_drop' => false, 'can_forget' => true,
            'shares' => $f['shares'], 'links' => $f['links'], 'answers' => $f['answers'], 'teams' => $f['teams'], 'contacts' => $f['contacts'] ?? []] + ($equipe ? ['team' => $equipe] : []);
    }

    private function dIci(Request $request): bool
    {
        // Sec-Fetch-Site est écrit par le navigateur : une page ne peut pas le changer. Il marche aussi derrière un proxy.
        if ($request->headers->get('Sec-Fetch-Site') === 'same-origin') {
            return true;
        }
        $appli = parse_url((string) config('app.url'));
        $permises = [$request->getSchemeAndHttpHost(), isset($appli['host']) ? ($appli['scheme'] ?? 'https').'://'.$appli['host'].(isset($appli['port']) ? ':'.$appli['port'] : '') : null, ...(array) config('phacoshare.origines')];

        return in_array($request->headers->get('Origin'), array_filter($permises), true);
    }

    private function dire(int $statut, array $corps): JsonResponse
    {
        return response()->json($corps, $statut, ['Cache-Control' => 'no-store, private']);
    }
}
