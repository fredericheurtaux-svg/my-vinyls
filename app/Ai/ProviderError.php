<?php

declare(strict_types=1);

namespace Vinyle\Ai;

use RuntimeException;

/** Erreur normalisée d'un fournisseur de reconnaissance visuelle. */
final class ProviderError extends RuntimeException
{
    public function __construct(
        string $message,
        private ?int $status = null,
        private string $reason = 'provider_error',
    ) {
        parent::__construct($message);
    }

    public function status(): ?int
    {
        return $this->status;
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
