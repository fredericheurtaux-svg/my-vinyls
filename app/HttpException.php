<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;

/** Erreur de transport HTTP (réseau, délai). */
final class HttpException extends RuntimeException
{
    public function __construct(string $message, private string $reason = 'network')
    {
        parent::__construct($message);
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
