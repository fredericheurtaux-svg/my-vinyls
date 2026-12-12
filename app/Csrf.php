<?php

declare(strict_types=1);

namespace Vinyle;

/** Jeton CSRF en session, exigé sur toute requête mutante. */
final class Csrf
{
    private const KEY = 'csrf_token';

    public static function token(): string
    {
        Auth::start();
        if (!is_string($_SESSION[self::KEY] ?? null) || strlen((string) $_SESSION[self::KEY]) < 32) {
            $_SESSION[self::KEY] = bin2hex(random_bytes(32));
        }

        return (string) $_SESSION[self::KEY];
    }

    public static function valid(?string $token): bool
    {
        Auth::start();
        $known = $_SESSION[self::KEY] ?? null;
        if (!is_string($known) || !is_string($token) || $token === '') {
            return false;
        }

        return hash_equals($known, $token);
    }

    public static function rotate(): void
    {
        Auth::start();
        unset($_SESSION[self::KEY]);
    }
}
