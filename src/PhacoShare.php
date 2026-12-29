<?php

namespace PhacoShare\Laravel;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;

/**
 * Ce qui se partage se déclare une fois, dans AppServiceProvider::boot(). Tout le reste demeure fermé.
 *
 *   PhacoShare::document('recette', Recette::class, fn (Recette $r) => [
 *       'title' => $r->nom, 'url' => route('recettes.show', $r), 'owner' => $r->user,
 *   ]);
 *   PhacoShare::page('stock', 'Stock', fn () => route('stock'));
 *   PhacoShare::appli('Mon appli');
 */
final class PhacoShare
{
    /** @var array<string, array{classe: class-string<Model>, fiche: Closure}> */
    private array $documents = [];

    /** @var array<string, array{titre: string, url: Closure|string}> */
    private array $pages = [];

    private ?array $appli = null;

    private ?Closure $quiPartage = null;

    private ?Closure $emailVerifie = null;

    public function __construct(private Api $api, private Auth $auth) {}

    // ---------- Déclarer ----------

    /** @param  Closure  $fiche  reçoit le modèle, rend ['title' => ..., 'url' => ..., 'owner' => le User ou son email] */
    public function document(string $type, string $classe, Closure $fiche): self
    {
        $this->nommer($type);
        $this->documents[$type] = ['classe' => $classe, 'fiche' => $fiche];

        return $this;
    }

    /** Un écran où chacun a ses données. $url : une adresse, ou une fonction qui la rend. */
    public function page(string $nom, string $titre, Closure|string $url): self
    {
        $this->nommer($nom);
        $this->pages[$nom] = ['titre' => $titre, 'url' => $url];

        return $this;
    }

    /** Le bouton « Inviter » : ouvre toutes les pages et tous les documents de la personne qui invite. */
    public function appli(string $titre, Closure|string|null $url = null): self
    {
        $this->appli = ['titre' => $titre, 'url' => $url];

        return $this;
    }

    /** Qui peut partager. Sans cette ligne : chacun partage ce qui est à lui. */
    public function reserverA(Closure $qui): self
    {
        $this->quiPartage = $qui;

        return $this;
    }

    /** Dit si l'email d'un compte est vérifié. Sans cette ligne : hasVerifiedEmail(), donc la colonne email_verified_at. */
    public function emailVerifieSi(Closure $regle): self
    {
        $this->emailVerifie = $regle;

        return $this;
    }

    private function nommer(string $nom): void
    {
        if (! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $nom) || in_array($nom, ['page', 'appli'], true)) {
            throw new InvalidArgumentException("PhacoShare : « $nom » ne peut pas servir de nom. Prends des lettres minuscules, sans tiret, et ni « page » ni « appli ».");
        }
    }

    // ---------- Demander ----------

    public function peutVoir(Model|string $quoi): bool
    {
        return $this->acces($quoi)->voir;
    }

    public function peutModifier(Model|string $quoi): bool
    {
        return $this->acces($quoi)->modifier;
    }

    /** La personne vient-elle par un partage, sur cette page ? */
    public function invite(): bool
    {
        return $this->etat()->invite !== null;
    }

    /**
     * La personne dont on montre les données : celle qui a partagé pour un invité, sinon celle qui est connectée.
     * Sur une route « phacoshare:... », écris PhacoShare::proprietaire()->produits à la place de auth()->user()->produits.
     */
    public function proprietaire(): ?Authenticatable
    {
        $e = $this->etat();

        return $e->invite ? $e->proprietaire : $this->user();
    }

    /** Le droit de la personne qui fait cette demande. $quoi : un modèle déclaré, 'recette-12', 'page-stock' ou 'appli'. */
    public function acces(Model|string $quoi): Acces
    {
        if (is_string($quoi) && ! $this->estPage($quoi)) {
            if (! $quoi = $this->trouver($quoi)) {
                return new Acces;
            }
        }

        return $quoi instanceof Model ? $this->accesDocument($quoi) : $this->accesPage($quoi);
    }

    private function accesDocument(Model $m): Acces
    {
        if (! $f = $this->fiche($m)) {
            return new Acces;
        }
        $user = $this->user();
        if ($user && $this->estA($f, $user)) {
            return Acces::duProprietaire();
        }
        $panne = false;
        if ($this->passe()) {
            $a = $this->parPasse($f['id'], $f['owner']);
            if ($a->voir) {
                return $a;
            }
            $panne = $a->panne;
        }
        if ($user && $email = $this->emailDe($user)) {
            return $this->verifier($f, ['email' => $email]);
        }

        return new Acces(panne: $panne);
    }

    private function accesPage(string $id): Acces
    {
        $user = $this->user();
        $liste = $this->liste();
        if (is_array($liste)) {
            $voir = $modifier = false;
            $chez = null;
            foreach ($liste['data'] as $x) {
                [$nom, $qui] = explode('@', $x['document'], 2) + [1 => null];
                if ($qui === null || ! in_array($nom, [$id, 'appli'], true) || ! in_array($x['access'], ['view', 'edit'], true) || $chez !== null && $chez !== $qui) {
                    continue;
                }
                $chez = $qui;
                $voir = $voir || $x['can_view'] === true;
                $modifier = $modifier || $x['can_edit'] === true;
            }
            if ($chez !== null && $user && (string) $user->getAuthIdentifier() === $chez) {
                return Acces::duProprietaire();     // son propre lien
            }
            $p = $voir ? $this->comptes()->retrieveById($chez) : null;
            if ($p && $this->email($p) === mb_strtolower($liste['owner'])) {
                return new Acces($voir, $modifier, chez: $chez, email: $liste['email'] ?? null);
            }
        }

        // Sans partage, chacun est chez soi.
        return $user ? Acces::duProprietaire() : new Acces(panne: $liste === false);
    }

    /** Une seule question par demande, même pour une liste de cent recettes. */
    private function parPasse(string $id, string $owner): Acces
    {
        $l = $this->liste();
        if (! is_array($l)) {
            return new Acces(panne: $l === false);
        }
        if (mb_strtolower($l['owner']) !== $owner) {
            return new Acces;
        }
        $voir = $modifier = false;
        foreach ($l['data'] as $x) {
            if ($x['document'] === $id || str_starts_with($x['document'], 'appli@') && in_array($x['access'], ['view', 'edit'], true)) {
                $voir = $voir || $x['can_view'] === true;
                $modifier = $modifier || $x['can_edit'] === true;
            }
        }
        if (! $voir && count($l['data']) >= 200) {      // la liste s'arrête là : on demande pour ce document seul
            return $this->verifier(['id' => $id, 'owner' => $owner], ['pass' => $this->passe()]);
        }

        return new Acces($voir, $modifier, email: $l['email'] ?? null);
    }

    private function verifier(array $f, array $qui): Acces
    {
        $e = $this->etat();

        return $e->reponses[$f['id'].' '.json_encode($qui)] ??= (function () use ($f, $qui) {
            try {
                $r = $this->api->demander('access/check', ['document' => $f['id'], 'owner' => $f['owner']] + $qui, fn ($r) => ($r['can_view'] ?? null) === true);

                return new Acces(($r['can_view'] ?? null) === true, ($r['can_edit'] ?? null) === true, email: $qui['email'] ?? null);
            } catch (Refus $x) {
                $this->dire($x);

                return new Acces(panne: $x->panne());
            }
        })();
    }

    /** Tout ce que le passe ouvre. null : pas de passe, ou il n'ouvre plus rien. false : PhacoShare ne répond pas. */
    private function liste(): array|false|null
    {
        if (! $passe = $this->passe()) {
            return null;
        }
        $e = $this->etat();
        if (! array_key_exists($passe, $e->listes)) {
            try {
                $r = $this->api->demander('access/list', ['pass' => $passe], fn () => true);
                $e->listes[$passe] = is_array($r['data'] ?? null) && is_string($r['owner'] ?? null) ? $r : null;
            } catch (Refus $x) {
                $this->dire($x);
                $e->listes[$passe] = $x->panne() ? false : null;
            }
        }

        return $e->listes[$passe];
    }

    private function dire(Refus $x): void
    {
        if ($x->statut !== 404) {
            Log::warning($x->statut === 401 ? 'PhacoShare refuse la clé : regarde PHACO_CLE dans le fichier .env.' : 'PhacoShare : '.$x->getMessage());
        }
    }

    // ---------- Pour le bouton ----------

    /** L'identifiant à mettre dans data-phaco, ou null si cette personne ne peut pas partager ceci. */
    public function pourBouton(Model|string $quoi): ?string
    {
        $user = $this->user();
        if (! $user || $this->invite()) {
            return null;
        }
        $id = is_string($quoi) ? $quoi : ($this->fiche($quoi)['id'] ?? '');

        return $this->aPartager($quoi, $user) ? $id : null;
    }

    /** La balise du bouton. Dans ton layout, avant </head> : {{ PhacoShare::script() }}. Elle ne sort qu'une fois par page. */
    public function script(): HtmlString
    {
        if ($this->etat()->script) {
            return new HtmlString;
        }
        $this->etat()->script = true;
        $nonce = Vite::cspNonce();

        return new HtmlString('<script type="module" async src="'.e(rtrim(config('phacoshare.api'), '/')).'/bouton.js" data-gardien="'.e(route('phacoshare.gardien', absolute: false)).'"'.($nonce ? ' nonce="'.e($nonce).'"' : '')
            .' onerror="addEventListener(\'click\',function(e){if(e.target.closest(\'[data-phaco]\'))alert(\'Le partage ne répond pas pour le moment. Recharge la page dans un instant.\')})"></script>');
    }

    /**
     * Ce que cette personne veut partager, si elle en a le droit.
     *
     * @internal
     */
    public function aPartager(Model|string $quoi, Authenticatable $user): ?array
    {
        if (! $email = $this->emailDe($user)) {
            Log::notice('PhacoShare : cette personne ne peut pas partager, son email n’est pas vérifié (email_verified_at est vide). Voir PhacoShare::emailVerifieSi().');

            return null;
        }
        if ($this->quiPartage && ! ($this->quiPartage)($user)) {
            return null;
        }
        $moi = $user->getAuthIdentifier();
        if ($quoi === 'appli') {
            return $this->appli ? ['id' => "appli@$moi", 'title' => $this->appli['titre'], 'url' => $this->urlAppli($user), 'owner' => $email, 'kind' => 'app', 'opens' => array_column($this->pages, 'titre')] : null;
        }
        if (is_string($quoi) && $this->estPage($quoi)) {
            $p = $this->pages[substr($quoi, 5)];

            return ['id' => "$quoi@$moi", 'title' => $p['titre'], 'url' => $this->url($p['url'], $user), 'owner' => $email, 'kind' => 'document'];
        }
        $m = is_string($quoi) ? $this->trouver($quoi) : $quoi;
        $f = $m ? $this->fiche($m) : null;

        return $f && $this->estA($f, $user) ? ['id' => $f['id'], 'title' => $f['title'], 'url' => $f['url'], 'owner' => $email, 'kind' => 'document'] : null;
    }

    // ---------- Interne ----------

    /** @internal Le modèle de ce type, dans la route. */
    public function classe(string $type): ?string
    {
        return $this->documents[$type]['classe'] ?? null;
    }

    /** @internal */
    public function estPage(string $id): bool
    {
        return $id === 'appli' || str_starts_with($id, 'page-') && isset($this->pages[substr($id, 5)]);
    }

    /** @internal @return array{id: string, title: string, url: string, owner: string, user: ?Authenticatable}|null */
    public function fiche(Model $m): ?array
    {
        foreach ($this->documents as $type => $d) {
            if ($m instanceof $d['classe'] && $m->exists) {
                $f = ($d['fiche'])($m);
                $o = $f['owner'] ?? null;
                $email = $o instanceof Authenticatable ? $this->email($o) : (is_string($o) ? mb_strtolower(trim($o)) : '');

                return $email ? ['id' => $type.'-'.$m->getKey(), 'title' => mb_substr((string) ($f['title'] ?? '') ?: 'Document', 0, 200), 'url' => (string) $f['url'], 'owner' => $email, 'user' => $o instanceof Authenticatable ? $o : null] : null;
            }
        }

        return null;
    }

    private function estDeclare(Model $m): bool
    {
        return collect($this->documents)->contains(fn ($d) => $m instanceof $d['classe']);
    }

    /** @internal Le compte de la personne qui a partagé. */
    public function compte(Acces $a, ?array $fiche): ?Authenticatable
    {
        return $fiche ? $fiche['user'] ?? $this->comptes()->retrieveByCredentials(['email' => $fiche['owner']]) : $this->comptes()->retrieveById($a->chez);
    }

    /** @internal */
    public function titre(string $page): string
    {
        return $page === 'appli' ? $this->appli['titre'] ?? 'Appli' : $this->pages[substr($page, 5)]['titre'];
    }

    /** @internal La première chose partagée avec cet invité, pour ne pas le laisser devant une page de connexion. */
    public function premiereAdresse(): ?string
    {
        if (! is_array($l = $this->liste())) {
            return null;
        }
        $ids = array_column(array_filter($l['data'], fn ($x) => $x['can_view'] === true), 'document');
        usort($ids, fn ($a, $b) => ($b === $l['document']) <=> ($a === $l['document']));
        foreach ($ids as $id) {
            [$nom, $qui] = explode('@', $id, 2) + [1 => null];
            if ($qui !== null && $this->estPage($nom)) {
                if (! $p = $this->comptes()->retrieveById($qui)) {
                    continue;
                }

                return $nom === 'appli' ? $this->urlAppli($p) : $this->url($this->pages[substr($nom, 5)]['url'], $p);
            }
            if ($qui === null && ($m = $this->trouver($id)) && $f = $this->fiche($m)) {
                return $f['url'];
            }
        }

        return null;
    }

    /** @internal */
    public function passe(): ?string
    {
        $r = request();
        $p = $r->hasSession() ? $r->session()->get('phacoshare.passe') : null;

        return is_string($p) ? $p : null;
    }

    /** L'invité quitte : son passe est oublié. */
    public function quitter(): void
    {
        if (request()->hasSession()) {
            request()->session()->forget('phacoshare.passe');
        }
    }

    /** @internal Ce qu'on sait pendant cette demande, et seulement pendant elle. */
    public function etat(): Etat
    {
        $a = request()->attributes;
        if (! $a->has(Etat::class)) {
            $a->set(Etat::class, new Etat);
        }

        return $a->get(Etat::class);
    }

    /** @internal Répond à la place d'une policy, seulement pour un invité et seulement pour dire oui. */
    public function porte(?Authenticatable $user, string $geste, array $arguments): ?bool
    {
        $m = $arguments[0] ?? null;
        if (! $m instanceof Model || $user && ! $this->memePersonne($user, $this->user())) {
            return null;
        }
        $acquis = $this->etat()->acquis[$m::class.' '.$m->getKey()] ?? null;
        // Ce qui est rangé dans un document partagé (un ingrédient) peut s'effacer. Le document lui-même, jamais.
        $droit = config('phacoshare.gestes')[$geste] ?? ($geste === 'delete' && $acquis && ! $this->estDeclare($m) ? 'modifier' : null);
        if (! $droit) {
            return null;
        }
        $a = $acquis ?? ($this->passe() ? $this->accesDocument($m) : null);

        return $a && ! $a->proprietaire && $a->peut($droit) ? true : null;
    }

    /** @internal */
    public function user(): ?Authenticatable
    {
        return $this->auth->guard()->user();
    }

    /** L'email d'un compte, s'il est vérifié : PhacoShare croit l'email que ton appli lui donne. */
    private function emailDe(Authenticatable $u): ?string
    {
        $sur = $this->emailVerifie ? ($this->emailVerifie)($u) : (method_exists($u, 'hasVerifiedEmail') && $u->hasVerifiedEmail());

        return $sur ? ($this->email($u) ?: null) : null;
    }

    private function email(Authenticatable $u): string
    {
        return mb_strtolower(trim((string) ($u->email ?? '')));
    }

    private function estA(array $f, Authenticatable $user): bool
    {
        return $f['user'] ? $this->memePersonne($f['user'], $user) : $f['owner'] === $this->emailDe($user);
    }

    private function memePersonne(?Authenticatable $a, ?Authenticatable $b): bool
    {
        return $a && $b && $a::class === $b::class && (string) $a->getAuthIdentifier() === (string) $b->getAuthIdentifier();
    }

    private function trouver(string $id): ?Model
    {
        [$type, $cle] = explode('-', $id, 2) + [1 => ''];

        return $cle !== '' && isset($this->documents[$type]) ? $this->documents[$type]['classe']::query()->find($cle) : null;
    }

    private function comptes()
    {
        return $this->auth->guard()->getProvider();
    }

    private function url(Closure|string $u, Authenticatable $user): string
    {
        return $u instanceof Closure ? (string) $u($user) : url($u);
    }

    private function urlAppli(Authenticatable $user): string
    {
        return $this->url($this->appli['url'] ?? (reset($this->pages) ?: ['url' => '/'])['url'], $user);
    }
}
