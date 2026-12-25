<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;

/**
 * Jetons à usage unique envoyés par e-mail (vérification d'adresse,
 * réinitialisation de mot de passe).
 *
 * Seule l'empreinte SHA-256 du jeton est conservée dans var/tokens.json :
 * une lecture du fichier ne permet jamais de reconstituer un lien valide.
 * L'ouverture d'un lien ne consomme rien (Tokens::peek) ; seule la
 * validation du formulaire consomme le jeton (Tokens::consume).
 */
final class Tokens
{
    public const VERIFY_EMAIL = 'verify_email';
    public const RESET_PASSWORD = 'reset_password';
    public const PURPOSES = [self::VERIFY_EMAIL, self::RESET_PASSWORD];

    private const BYTES = 32;

    public static function hash(string $raw): string
    {
        return hash('sha256', $raw);
    }

    /**
     * Émet un nouveau jeton et invalide les précédents du même type pour ce compte.
     * Retourne le jeton en clair, à n'utiliser que dans le lien e-mail.
     */
    public static function issue(string $purpose, string $userId, int $ttlSeconds, ?string $email = null): string
    {
        if (!in_array($purpose, self::PURPOSES, true)) {
            throw new RuntimeException('Type de jeton invalide.');
        }
        if (Users::find($userId) === null) {
            throw new RuntimeException('Compte introuvable.');
        }
        $ttlSeconds = max(60, $ttlSeconds);
        $raw = self::random();
        $hash = self::hash($raw);
        $now = time();

        Store::tokens()->mutate(static function (array $data) use ($purpose, $userId, $ttlSeconds, $email, $hash, $now): array {
            $data['version'] = 1;
            $kept = [];
            foreach (self::entries($data) as $entry) {
                if (($entry['purpose'] ?? null) === $purpose && ($entry['user_id'] ?? null) === $userId) {
                    continue;
                }
                if (self::obsolete($entry, $now)) {
                    continue;
                }
                $kept[] = $entry;
            }
            $kept[] = [
                'id' => Text::uuid(),
                'purpose' => $purpose,
                'user_id' => $userId,
                'email' => $email === null ? null : Users::normalizeEmail($email),
                'hash' => $hash,
                'created_at' => self::iso($now),
                'expires_at' => self::iso($now + $ttlSeconds),
                'used_at' => null,
            ];
            $data['tokens'] = $kept;
            $data['updated_at'] = self::iso($now);

            return $data;
        });

        return $raw;
    }

    /**
     * Examine un jeton sans le consommer.
     *
     * @return array<string, mixed>|null
     */
    public static function peek(string $purpose, string $raw): ?array
    {
        if (!self::plausible($raw)) {
            return null;
        }
        $hash = self::hash($raw);
        $now = time();
        foreach (self::entries(Store::tokens()->read()) as $entry) {
            if (self::obsolete($entry, $now)) {
                continue;
            }
            if (($entry['purpose'] ?? null) === $purpose
                && is_string($entry['hash'] ?? null)
                && hash_equals($entry['hash'], $hash)
            ) {
                return self::publicEntry($entry);
            }
        }

        return null;
    }

    /**
     * Consomme un jeton valide (usage unique, atomique). Retourne l'entrée
     * consommée ou `null` si le jeton est inconnu, expiré ou déjà utilisé.
     *
     * @return array<string, mixed>|null
     */
    public static function consume(string $purpose, string $raw): ?array
    {
        if (!self::plausible($raw)) {
            return null;
        }
        $hash = self::hash($raw);
        $found = null;
        Store::tokens()->mutate(static function (array $data) use ($purpose, $hash, &$found): array {
            $now = time();
            $kept = [];
            foreach (self::entries($data) as $entry) {
                if (self::obsolete($entry, $now)) {
                    continue;
                }
                if ($found === null
                    && ($entry['purpose'] ?? null) === $purpose
                    && is_string($entry['hash'] ?? null)
                    && hash_equals($entry['hash'], $hash)
                ) {
                    $found = self::publicEntry($entry);
                    continue;
                }
                $kept[] = $entry;
            }
            $data['version'] = 1;
            $data['tokens'] = $kept;
            if ($found !== null) {
                $data['updated_at'] = self::iso($now);
            }

            return $data;
        });

        return $found;
    }

    /** Invalide tous les jetons d'un compte pour un type donné (ou tous). */
    public static function invalidate(string $userId, ?string $purpose = null): int
    {
        $removed = 0;
        Store::tokens()->mutate(static function (array $data) use ($userId, $purpose, &$removed): array {
            $kept = [];
            foreach (self::entries($data) as $entry) {
                if (($entry['user_id'] ?? null) === $userId && ($purpose === null || ($entry['purpose'] ?? null) === $purpose)) {
                    $removed++;
                    continue;
                }
                $kept[] = $entry;
            }
            if ($removed > 0) {
                $data['version'] = 1;
                $data['tokens'] = $kept;
                $data['updated_at'] = Text::nowIso();
            }

            return $data;
        });

        return $removed;
    }

    public static function purge(): int
    {
        $removed = 0;
        Store::tokens()->mutate(static function (array $data) use (&$removed): array {
            $now = time();
            $kept = [];
            foreach (self::entries($data) as $entry) {
                if (self::obsolete($entry, $now)) {
                    $removed++;
                    continue;
                }
                $kept[] = $entry;
            }
            if ($removed > 0) {
                $data['version'] = 1;
                $data['tokens'] = $kept;
                $data['updated_at'] = self::iso($now);
            }

            return $data;
        });

        return $removed;
    }

    private static function random(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(self::BYTES)), '+/', '-_'), '=');
    }

    private static function plausible(string $raw): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{20,200}$/', $raw) === 1;
    }

    /** @param array<string, mixed> $entry */
    private static function obsolete(array $entry, int $now): bool
    {
        if (($entry['used_at'] ?? null) !== null) {
            return true;
        }
        $expires = is_string($entry['expires_at'] ?? null) ? strtotime($entry['expires_at']) : false;

        return $expires === false || $expires <= $now;
    }

    /** @param array<string, mixed> $entry @return array<string, mixed> */
    private static function publicEntry(array $entry): array
    {
        return [
            'id' => (string) ($entry['id'] ?? ''),
            'purpose' => (string) ($entry['purpose'] ?? ''),
            'user_id' => (string) ($entry['user_id'] ?? ''),
            'email' => is_string($entry['email'] ?? null) ? $entry['email'] : null,
            'created_at' => (string) ($entry['created_at'] ?? ''),
            'expires_at' => (string) ($entry['expires_at'] ?? ''),
        ];
    }

    /** @param array<string, mixed> $data @return list<array<string, mixed>> */
    private static function entries(array $data): array
    {
        $entries = $data['tokens'] ?? [];
        if (!is_array($entries)) {
            return [];
        }

        return array_values(array_filter($entries, 'is_array'));
    }

    private static function iso(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }
}
