<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;

/** Erreur d'une source de discographie externe (statut HTTP, réponse illisible). */
final class DiscographyError extends RuntimeException
{
    public function __construct(
        string $message,
        private ?int $status = null,
        private string $reason = 'discography_error',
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
