<?php

declare(strict_types=1);

namespace Vinyle;

/**
 * Accès à la configuration par clé pointée : Config::get('ai.deepseek.model').
 */
final class Config
{
    /** @var array<string, mixed> */
    private static array $data = [];

    /** @param array<string, mixed> $data */
    public static function load(array $data): void
    {
        self::$data = $data;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $value = self::$data;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }

        return $value;
    }

    /** Surcharge ponctuelle d'une valeur (tests, migration). */
    public static function set(string $key, mixed $value): void
    {
        $ref = &self::$data;
        foreach (explode('.', $key) as $part) {
            if (!is_array($ref)) {
                $ref = [];
            }
            $ref = &$ref[$part];
        }
        $ref = $value;
    }

    /**
     * Chemin absolu garanti existant (créé au besoin).
     */
    public static function path(string $key): string
    {
        $path = (string) self::get('paths.' . $key, '');
        if ($path === '') {
            $path = self::fallbackPath($key);
        }
        if ($path === '') {
            throw new \RuntimeException("Chemin de configuration inconnu : $key");
        }
        if (!is_dir($path) && !mkdir($path, 0o775, true) && !is_dir($path)) {
            throw new \RuntimeException("Impossible de créer le répertoire : $path");
        }

        return $path;
    }

    /**
     * Chemins introduits par la V1 multi-collections : déduits de paths.var
     * pour qu'un config/config.php plus ancien reste fonctionnel.
     */
    private static function fallbackPath(string $key): string
    {
        $var = rtrim((string) self::get('paths.var', ''), '/');
        if ($var === '') {
            return '';
        }

        return match ($key) {
            'collections' => $var . '/collections',
            'security' => $var . '/security',
            default => '',
        };
    }
}
