<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;

/**
 * Quota atteint ou fonctionnalité IA interdite pour un compte.
 * Porte les détails utiles à l'affichage (dimension, limite, remise à zéro).
 */
final class QuotaExceeded extends RuntimeException
{
    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        string $message,
        private string $reason,
        private array $details = [],
    ) {
        parent::__construct($message);
    }

    public function reason(): string
    {
        return $this->reason;
    }

    /** @return array<string, mixed> */
    public function details(): array
    {
        return $this->details;
    }
}
