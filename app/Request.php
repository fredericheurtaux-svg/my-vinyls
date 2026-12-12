<?php

declare(strict_types=1);

namespace Vinyle;

/** Requête HTTP courante (lecture seule). */
final class Request
{
    public static function method(): string
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if ($method === 'POST' && isset($_POST['_method'])) {
            $override = strtoupper((string) $_POST['_method']);
            if (in_array($override, ['PATCH', 'PUT', 'DELETE'], true)) {
                return $override;
            }
        }

        return $method;
    }

    public static function path(): string
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';

        $base = rtrim((string) Config::get('app.base_path', ''), '/');
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }

        // Accès direct au contrôleur : /index.php équivaut à la racine.
        if ($path === '/index.php' || str_starts_with($path, '/index.php/')) {
            $path = substr($path, strlen('/index.php'));
        }

        $path = '/' . trim($path, '/');

        return $path === '/' ? '/' : rtrim($path, '/');
    }

    /** @return array<string, mixed> */
    public static function json(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        $data = json_decode($raw, true);

        return is_array($data) ? $data : [];
    }

    /** Corps JSON, ou formulaire classique en repli. */
    public static function payload(): array
    {
        $json = self::json();

        return $json !== [] ? $json : $_POST;
    }

    public static function query(string $key, mixed $default = null): mixed
    {
        return $_GET[$key] ?? $default;
    }

    /** @return array<string, mixed>|null */
    public static function file(string $key): ?array
    {
        $file = $_FILES[$key] ?? null;

        return is_array($file) ? $file : null;
    }

    public static function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));

        return isset($_SERVER[$key]) ? (string) $_SERVER[$key] : null;
    }

    /** Jeton CSRF envoyé en en-tête ou dans le corps. */
    public static function csrfToken(): ?string
    {
        $header = self::header('X-CSRF-Token');
        if (is_string($header) && $header !== '') {
            return $header;
        }
        $payload = self::payload();
        $token = $payload['_csrf'] ?? null;

        return is_string($token) ? $token : null;
    }
}
