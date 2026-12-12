<?php

declare(strict_types=1);

namespace Vinyle\Ai;

use RuntimeException;
use Vinyle\Config;

/** Fabrique unique : le reste du code ne connaît jamais un fournisseur précis. */
final class Factory
{
    public static function create(?string $name = null): Provider
    {
        $name ??= (string) Config::get('ai.provider', 'mock');

        return match ($name) {
            'mock' => new Mock(),
            'deepseek' => new DeepSeek((array) Config::get('ai.deepseek', [])),
            default => throw new RuntimeException(
                sprintf('Fournisseur IA inconnu : « %s ». Valeurs acceptées : deepseek, mock.', $name),
            ),
        };
    }
}
