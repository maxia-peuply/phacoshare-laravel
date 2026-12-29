# PhacoShare pour Laravel

Un bouton « Partager », un bouton « Inviter », et des invités sans compte, dans une appli Laravel qui existe déjà. Laravel 12 et 13, PHP 8.2 ou plus.

*In English: a Share button, an Invite button and guest access (no account needed) for an existing Laravel app. PhacoShare stores who may open what and answers yes or no; your app shows or blocks. It never receives the content. The share window, the emails and these docs are in French.*

## Installer

```bash
composer config repositories.phacoshare vcs https://github.com/maxia-peuply/phacoshare-laravel
composer require "phacoshare/laravel:^0.1@dev"
```

Crée ta clé sur https://phacoshare.com/dev, puis dans `.env` :

```
PHACO_CLE=phs_ta_cle
```

## 1. Dire ce qui se partage

Dans `AppServiceProvider::boot()`. Tout ce que tu n'écris pas reste fermé.

```php
use PhacoShare\Laravel\Facades\PhacoShare;

PhacoShare::document('recette', Recette::class, fn (Recette $r) => [
    'title' => $r->nom,
    'url' => route('recettes.show', $r),
    'owner' => $r->user,          // le compte à qui il est, ou son email
]);

PhacoShare::page('stock', 'Stock', fn () => route('stock'));   // un écran où chacun a ses données
PhacoShare::appli('Mon appli');                                // « Inviter »
```

« Inviter » ouvre toutes les pages déclarées et tous les documents déclarés de la personne qui invite.

## 2. Protéger les routes

`phacoshare:...` remplace `auth` sur les routes partagées.

```php
Route::resource('recettes', RecetteController::class)->only(['show', 'update'])->middleware('phacoshare:recette');
Route::get('/stock', [StockController::class, 'index'])->name('stock')->middleware('phacoshare:page-stock');
```

Dans un groupe qui a déjà `auth`, ajoute `->withoutMiddleware('auth')` à la route.

| Qui | Ce qui se passe |
| --- | --- |
| Le propriétaire | Comme avant. PhacoShare n'est pas interrogé. |
| Un autre compte | Tes policies d'abord. Si elles refusent, PhacoShare est interrogé avec son email vérifié. |
| Un invité, avec « Voir » | `GET` passe. Tout le reste est refusé (403). |
| Un invité, avec « Modifier » | Tout passe, sauf `DELETE` du document partagé lui-même. |
| Personne | La page de connexion, comme avec `auth`. |

- **Une route `GET` ne doit rien modifier** : un invité qui peut seulement voir l'ouvre.
- **Deux modèles dans l'adresse** (`/recettes/{recette}/ingredients/{ingredient}`) : le paquet suit la relation `ingredients()`. L'ingrédient d'une autre recette est introuvable. Sans cette relation, l'invité est refusé et le journal de Laravel dit pourquoi.
- **Un paramètre qui n'est pas un modèle** est refusé à un invité, sauf si tu le nommes : `phacoshare:recette,format`.
- **Un numéro reçu dans un formulaire** n'est pas vérifié : cherche-le à partir du modèle partagé, `$recette->ingredients()->findOrFail($id)`.
- **Email vérifié exigé** (`verified`) : publie la configuration et mets `connexion` à `['auth', 'verified']`.

## 3. Placer les boutons

```blade
{{-- Dans le layout, avant </head>, page de connexion comprise --}}
{{ PhacoShare::script() }}

<x-phacoshare::bouton :de="$recette" class="btn">Partager</x-phacoshare::bouton>
<x-phacoshare::bouton de="page-stock" class="btn">Partager</x-phacoshare::bouton>
<x-phacoshare::bouton de="appli" class="btn">Inviter</x-phacoshare::bouton>
```

Ils ne se montrent qu'à la personne qui peut partager. Avec Vue ou React : `<button data-phaco="recette-12">`, si `PhacoShare::pourBouton($recette)` n'est pas `null`.

## 4. Adapter les écrans à l'invité

Un invité n'a pas de compte : `auth()->user()` est vide.

| | |
| --- | --- |
| `PhacoShare::proprietaire()` | Le compte dont on montre les données : la personne qui a partagé, ou celle qui est connectée. C'est le compte entier : choisis ce que tu montres. |
| `PhacoShare::invite()` | Vrai si la personne vient par un partage. |
| `PhacoShare::peutVoir($recette)`, `peutModifier($recette)` | Le droit de la personne, propriétaire compris. Marche aussi avec `'page-stock'`. |
| `@can('update', $recette)`, `Gate::authorize('view', $recette)` | Marchent pour un invité, avec `view` et `update`. D'autres gestes : `gestes` dans la configuration. |
| `route('phacoshare.quitter')` | En `POST`, avec `@csrf` : l'invité quitte. |

**Livewire** : chaque action qui modifie commence par `$this->authorize('update', $this->recette)`. Une action passe toujours par la même adresse, donc la route ne peut pas dire à ta place si elle lit ou si elle modifie. Un accès coupé ferme aussi les composants déjà ouverts.

## Bon à savoir

- **Email vérifié.** PhacoShare croit l'email que ton appli lui donne. Pour partager, ou pour entrer avec son compte, `email_verified_at` doit être rempli. Si tu crées toi-même les comptes : `PhacoShare::emailVerifieSi(fn ($user) => true)`. Jamais si n'importe qui peut s'inscrire.
- **Qui peut partager.** Chacun partage ce qui est à lui. Pour réserver ce droit : `PhacoShare::reserverA(fn ($user) => $user->is_admin)`.
- **Un accès coupé** se ferme dès la demande suivante. PhacoShare est interrogé une fois par page ouverte par un invité.
- **Pendant une panne de PhacoShare**, tes comptes travaillent comme avant. Un invité accepté il y a moins de 10 minutes entre encore (`secours`, gardé dans le cache de Laravel), les autres attendent.
- **Pas encore là** : « Je demande un envoi », les rôles à toi, les applis à jetons (Sanctum pour mobile, Passport).

Configuration : `php artisan vendor:publish --tag=phacoshare`.

Guide complet : https://phacoshare.com/guide. Une question : hello@phacoshare.com. Licence MIT.
