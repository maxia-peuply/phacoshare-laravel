<?php

namespace PhacoShare\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \PhacoShare\Laravel\PhacoShare document(string $type, string $classe, \Closure $fiche)
 * @method static \PhacoShare\Laravel\PhacoShare page(string $nom, string $titre, \Closure|string $url)
 * @method static \PhacoShare\Laravel\PhacoShare appli(string $titre, \Closure|string|null $url = null)
 * @method static \PhacoShare\Laravel\PhacoShare reserverA(\Closure $qui)
 * @method static \PhacoShare\Laravel\PhacoShare emailVerifieSi(\Closure $regle)
 * @method static bool peutVoir(\Illuminate\Database\Eloquent\Model|string $quoi)
 * @method static bool peutModifier(\Illuminate\Database\Eloquent\Model|string $quoi)
 * @method static bool invite()
 * @method static \Illuminate\Contracts\Auth\Authenticatable|null proprietaire()
 * @method static \PhacoShare\Laravel\Acces acces(\Illuminate\Database\Eloquent\Model|string $quoi)
 * @method static string|null pourBouton(\Illuminate\Database\Eloquent\Model|string $quoi)
 * @method static \Illuminate\Support\HtmlString script()
 * @method static void quitter()
 *
 * @see \PhacoShare\Laravel\PhacoShare
 */
final class PhacoShare extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \PhacoShare\Laravel\PhacoShare::class;
    }
}
