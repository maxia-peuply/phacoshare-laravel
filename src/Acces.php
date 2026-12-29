<?php

namespace PhacoShare\Laravel;

/** Ce qu'une personne peut faire, maintenant, avec un document ou une page. */
final class Acces
{
    public function __construct(
        public readonly bool $voir = false,
        public readonly bool $modifier = false,
        public readonly bool $proprietaire = false,
        public readonly bool $panne = false,
        /** Pour une page : l'identifiant de la personne qui a partagé. */
        public readonly int|string|null $chez = null,
        /** L'email de l'invité, ou null s'il est venu par un lien. */
        public readonly ?string $email = null,
    ) {}

    public static function duProprietaire(): self
    {
        return new self(voir: true, modifier: true, proprietaire: true);
    }

    public function peut(string $droit): bool
    {
        return match ($droit) {
            'voir' => $this->voir,
            'modifier' => $this->modifier,
            default => false,
        };
    }
}
