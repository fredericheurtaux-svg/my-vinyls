<?php

declare(strict_types=1);

namespace Vinyle;

/** Authentification personnelle : un seul mot de passe, stocké sous forme de hash. */
final class Auth
{
    private const SESSION_KEY = 'auth';

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $lifetime = (int) Config::get('auth.lifetime_minutes', 43200) * 60;
        session_name((string) Config::get('auth.session_name', 'vinyles_session'));
        session_set_cookie_params([
            'lifetime' => $lifetime,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off'),
        ]);
        session_start();
    }

    public static function enabled(): bool
    {
        return trim((string) Config::get('auth.password_hash', '')) !== '';
    }

    public static function check(): bool
    {
        self::start();

        return ($_SESSION[self::SESSION_KEY] ?? null) === true;
    }

    public static function attempt(string $password): bool
    {
        if (!self::enabled()) {
            $_SESSION[self::SESSION_KEY] = true;

            return true;
        }

        $hash = (string) Config::get('auth.password_hash');

        return password_verify($password, $hash);
    }

    public static function login(): void
    {
        self::start();
        session_regenerate_id(true);
        $_SESSION[self::SESSION_KEY] = true;
    }

    public static function logout(): void
    {
        self::start();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name() ?: 'vinyles_session', '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        session_destroy();
    }

    /** Limitation des tentatives pour éviter le bourrage de mot de passe. */
    public static function locked(): bool
    {
        $state = self::attempts();

        return (int) ($state['until'] ?? 0) > time();
    }

    public static function recordFailure(): void
    {
        Store::attempts()->mutate(static function (array $state): array {
            $count = (int) ($state['count'] ?? 0) + 1;
            $max = (int) Config::get('auth.max_attempts', 8);
            $lock = (int) Config::get('auth.lock_minutes', 15) * 60;

            return [
                'count' => $count >= $max ? 0 : $count,
                'until' => $count >= $max ? time() + $lock : 0,
                'last' => Text::nowIso(),
            ];
        });
    }

    public static function recordSuccess(): void
    {
        Store::attempts()->mutate(static fn (): array => ['count' => 0, 'until' => 0, 'last' => Text::nowIso()]);
    }

    /** @return array<string, mixed> */
    private static function attempts(): array
    {
        return Store::attempts()->read();
    }
}
