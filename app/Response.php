<?php

declare(strict_types=1);

namespace Vinyle;

/** Réponses HTTP: JSON pour l'API, redirections pour les pages. */
final class Response
{
    public static function json(mixed $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('Vary: Cookie');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        exit;
    }

    /** @param array<string, mixed> $extra */
    public static function error(string $message, int $status = 400, array $extra = []): never
    {
        self::json(['error' => $message] + $extra, $status);
    }

    public static function redirect(string $target, int $status = 302): never
    {
        $base = rtrim((string) Config::get('app.base_path', ''), '/');
        header('Location: ' . $base . $target, true, $status);
        exit;
    }

    public static function html(string $html, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('Pragma: no-cache');
        header('Vary: Cookie');
        echo $html;
        exit;
    }
}
