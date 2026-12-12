<?php

declare(strict_types=1);

namespace Vinyle;

/**
 * Fonctions transverses : identifiants, nettoyage de texte, normalisation
 * utilisée par la recherche et la détection de doublons.
 */
final class Text
{
    private const ACCENTS = [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a',
        'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
        'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
        'ý' => 'y', 'ÿ' => 'y', 'œ' => 'oe', 'æ' => 'ae', 'ß' => 'ss',
    ];

    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public static function nowIso(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->format('Y-m-d\TH:i:s\Z');
    }

    /** Chaîne nettoyée ou null si vide. */
    public static function clean(mixed $value, int $max = 200): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim((string) preg_replace('/\s+/u', ' ', $value));
        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, $max, 'UTF-8');
    }

    /**
     * Forme comparable : minuscules, sans accents, sans ponctuation.
     * Sert à la recherche et à la détection de doublons.
     */
    public static function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value), 'UTF-8');

        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($value, \Normalizer::FORM_D);
            if (is_string($decomposed)) {
                $value = (string) preg_replace('/\p{Mn}+/u', '', $decomposed);
            }
        } else {
            $value = strtr($value, self::ACCENTS);
        }

        $value = (string) preg_replace('/\([^)]*\)|\[[^\]]*\]/u', ' ', $value);
        $value = (string) preg_replace('/\bthe\b/u', ' ', $value);
        $value = (string) preg_replace('/[^a-z0-9]+/u', ' ', $value);

        return trim((string) preg_replace('/\s+/', ' ', $value));
    }

    /** Clé de comparaison artiste + titre. */
    public static function fingerprint(?string $artist, ?string $title): string
    {
        return self::normalize((string) $artist) . '|' . self::normalize((string) $title);
    }

    public static function limit(?string $value, int $max): ?string
    {
        return $value === null ? null : mb_substr($value, 0, $max, 'UTF-8');
    }
}
