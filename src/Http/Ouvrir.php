<?php

namespace PhacoShare\Laravel\Http;

use BackedEnum;
use BadMethodCallException;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use LogicException;
use PhacoShare\Laravel\Acces;
use PhacoShare\Laravel\Api;
use PhacoShare\Laravel\PhacoShare;

/**
 * Remplace « auth » sur une route qui se partage : ->middleware('phacoshare:recette') ou ->middleware('phacoshare:page-stock').
 * Un compte passe comme avant. Un invité passe si PhacoShare dit oui : GET pour voir, le reste pour modifier.
 * Un paramètre de route qui n'est pas un modèle est refusé à un invité, sauf s'il est nommé ici : 'phacoshare:recette,format'.
 */
final class Ouvrir
{
    public function __construct(private PhacoShare $phaco, private Api $api, private Router $router) {}

    public function handle(Request $request, Closure $next, string $quoi, string ...$libres)
    {
        $route = $request->route();
        $lecture = $request->isMethodSafe();
        $modele = $fiche = null;
        if (! $this->phaco->estPage($quoi)) {
            $classe = $this->phaco->classe($quoi) ?? throw new LogicException("PhacoShare : « $quoi » n’est pas déclaré dans AppServiceProvider.");
            $modele = collect($route->parameters())->first(fn ($p) => $p instanceof $classe) ?? throw new LogicException("PhacoShare : la route « {$route->uri()} » n’a pas de paramètre $classe. Type-le dans ton contrôleur, ou utilise « phacoshare:page-... ».");
            $fiche = $this->phaco->fiche($modele);
        }
        $user = $this->phaco->user();
        $normal = fn () => (new Pipeline(app()))->send($request)->through($this->connexion())->then($next);

        // D'abord les règles de l'appli, sans les changer. PhacoShare n'est interrogé que si elles ne suffisent pas.
        if ($user && $modele && ! $this->phaco->passe() && Gate::getPolicyFor($modele) && Gate::forUser($user)->check($lecture ? 'view' : 'update', $modele)) {
            return $normal();
        }
        $acces = $this->phaco->acces($modele ?? $quoi);
        if ($acces->proprietaire) {
            return $normal();
        }
        if (! $acces->voir) {
            if ($user || ! $this->phaco->passe()) {
                return $normal();
            }
            abort($acces->panne ? 503 : 403, $acces->panne ? 'Le partage ne répond pas pour le moment. Recharge la page dans un instant.' : 'Cet accès n’est pas ouvert, ou ne l’est plus.');
        }

        // ---------- Un invité ----------
        $titre = $fiche['title'] ?? $this->phaco->titre($quoi);
        $objet = $modele ? $modele->getTable() : str_replace('-', '_', $quoi);
        $non = function (string $phrase) use ($request, $acces, $modele, $quoi, $objet) {
            $geste = ['POST' => 'insert', 'DELETE' => 'delete'][$request->method()] ?? 'update';
            $this->api->signaler('access/blocked', ['items' => [['page' => $modele ? $quoi : $this->phaco->titre($quoi), 'action' => $geste, 'target' => $objet, 'access' => $acces->modifier ? 'edit' : 'view']]], 10);
            abort(403, $phrase);
        };
        if (! $lecture && ! $acces->modifier) {
            $non('Avec cet accès, tu peux voir mais pas modifier.');
        }
        $dernier = collect($route->parameters())->filter(fn ($p) => $p instanceof Model)->last();
        if ($modele && $request->isMethod('DELETE') && $dernier === $modele) {
            $non('Seule la personne qui a partagé peut supprimer ceci.');
        }

        $etat = $this->phaco->etat();
        $proprietaire = $this->phaco->compte($acces, $fiche);
        $etat->acquis = $this->suivre($route->parameters(), $modele, $proprietaire, $acces, $libres, $route->uri());
        $etat->invite = $acces;
        $etat->proprietaire = $proprietaire;

        $reponse = $next($request);
        $reponse->headers->set('Cache-Control', 'no-store, private');
        $reponse->headers->set('Referrer-Policy', 'same-origin');
        if ($request->isMethod('GET') && $reponse->getStatusCode() < 300) {
            $this->api->signaler('access/check', [
                'document' => $fiche['id'] ?? "$quoi@{$acces->chez}", 'owner' => $fiche['owner'] ?? mb_strtolower($proprietaire->email), 'seen' => ['title' => $titre],
            ] + ($this->phaco->passe() && ! ($user && $acces->email === mb_strtolower((string) $user->email)) ? ['pass' => $this->phaco->passe()] : ['email' => $acces->email]), 30);
        }

        return $reponse;
    }

    /**
     * /recettes/{recette}/ingredients/{ingredient} : l'ingrédient doit être à cette recette, sinon un invité
     * changerait le numéro dans l'adresse pour atteindre ceux d'une autre. On suit les relations, comme Laravel avec scopeBindings().
     *
     * @return array<string, Acces>
     */
    private function suivre(array $parametres, ?Model $modele, mixed $proprietaire, Acces $acces, array $libres, string $uri): array
    {
        $acquis = [];
        $parent = $modele ? null : $proprietaire;
        $dedans = ! $modele;
        foreach ($parametres as $nom => $p) {
            if ($p === null || $p instanceof BackedEnum || in_array($nom, $libres, true)) {
                continue;
            }
            if (! $p instanceof Model) {
                Log::warning("PhacoShare : sur « $uri », {{$nom}} n’est pas un modèle, donc rien ne dit qu’il est à la bonne personne. Un invité est refusé. Type-le dans ton contrôleur, ou ajoute « ,$nom » après phacoshare:... s’il est sans danger.");
                abort(403, 'Cette page n’est pas ouverte aux invités.');
            }
            if ($parent instanceof Model && ! $this->est($p, $parent, $nom, $proprietaire, $uri)) {
                abort(404);
            }
            $dedans = $dedans || $p === $modele;
            if ($dedans) {
                $acquis[$p::class.' '.$p->getKey()] = $acces;
            }
            $parent = $p;
        }

        return $acquis;
    }

    private function est(Model $enfant, Model $parent, string $nom, mixed $proprietaire, string $uri): bool
    {
        if ($parent === $proprietaire && ($f = $this->phaco->fiche($enfant))) {
            return $f['user'] ? $parent->is($f['user']) : $f['owner'] === mb_strtolower((string) $parent->email);
        }
        try {
            $x = $parent->resolveChildRouteBinding($nom, $enfant->getKey(), $enfant->getKeyName());

            return $x instanceof Model && $x->is($enfant);
        } catch (BadMethodCallException) {
            Log::warning("PhacoShare : sur « $uri », ".$parent::class." n’a pas de relation pour {{$nom}}. Un invité est refusé. Ajoute cette relation à ton modèle.");

            return false;
        }
    }

    private function connexion(): array
    {
        return $this->router->resolveMiddleware((array) config('phacoshare.connexion', ['auth']));
    }
}
