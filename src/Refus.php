<?php

namespace PhacoShare\Laravel;

use RuntimeException;

/** PhacoShare a répondu non (statut sous 500), ou ne répond pas (statut 0 ou 5xx : une panne). */
final class Refus extends RuntimeException
{
    public function __construct(public readonly int $statut, public readonly string $motif, string $message = '')
    {
        parent::__construct($message ?: "PhacoShare : $motif");
    }

    public function panne(): bool
    {
        return $this->statut === 0 || $this->statut >= 500;
    }
}
