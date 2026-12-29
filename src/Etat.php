<?php

namespace PhacoShare\Laravel;

use Illuminate\Contracts\Auth\Authenticatable;

/** @internal Vit le temps d'une demande : une réponse de PhacoShare ne sert jamais à la suivante. */
final class Etat
{
    public ?Acces $invite = null;

    public ?Authenticatable $proprietaire = null;

    /** @var array<string, Acces> les modèles de la route, une fois vérifiés */
    public array $acquis = [];

    public array $listes = [];

    public array $reponses = [];

    public bool $script = false;
}
