<?php

declare(strict_types=1);

namespace Vinyle;

/** Rendu de gabarits PHP simples (aucun moteur de template). */
final class View
{
    /** @param array<string, mixed> $data */
    public static function render(string $name, array $data = []): string
    {
        $file = __DIR__ . '/Views/' . $name . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException("Vue introuvable : $name");
        }

        extract($data, EXTR_SKIP);
        ob_start();
        require $file;

        return (string) ob_get_clean();
    }

    public static function escape(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Préfixe d'URL tenant compte d'un éventuel sous-dossier. */
    public static function url(string $path = '/'): string
    {
        $base = rtrim((string) Config::get('app.base_path', ''), '/');

        return $base . ($path === '' ? '/' : $path);
    }

    /** Version d'asset pour éviter les caches trop longs après mise à jour. */
    public static function asset(string $file): string
    {
        $path = Config::path('public') . '/' . ltrim($file, '/');
        $version = is_file($path) ? (string) filemtime($path) : '1';

        return self::url('/' . ltrim($file, '/')) . '?v=' . $version;
    }
}
