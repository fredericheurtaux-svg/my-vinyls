<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;

/**
 * Dépôt des comptes (`var/users.json`).
 *
 * Chaque compte porte son rôle, son état, l'activation de l'IA et un numéro
 * d'époque de session : toute désactivation, réinitialisation ou changement
 * de mot de passe incrémente l'époque et invalide ainsi les sessions ouvertes.
 */
final class Users
{
    public const ADMIN = 'admin';
    public const MANAGER = 'manager';
    public const ROLES = [self::ADMIN, self::MANAGER];

    private const PASSWORD_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        $data = Store::users()->read();
        $users = $data['users'] ?? [];

        return is_array($users) ? array_values(array_filter($users, 'is_array')) : [];
    }

    /** @return array<string, mixed>|null */
    public static function find(string $id): ?array
    {
        foreach (self::all() as $user) {
            if (($user['id'] ?? null) === $id) {
                return $user;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public static function byLogin(string $login): ?array
    {
        $login = self::normalizeLogin($login);
        if ($login === '') {
            return null;
        }
        foreach (self::all() as $user) {
            if (($user['login'] ?? null) === $login) {
                return $user;
            }
        }

        return null;
    }

    public static function normalizeLogin(string $login): string
    {
        return mb_strtolower(trim($login), 'UTF-8');
    }

    public static function validLogin(string $login): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9._-]{2,39}$/', $login) === 1;
    }

    /**
     * Crée un compte actif avec un mot de passe temporaire.
     *
     * @return array{user: array<string, mixed>, password: string}
     */
    public static function create(string $login, string $displayName, string $role, string $collectionId, ?string $id = null): array
    {
        $login = self::normalizeLogin($login);
        if (!self::validLogin($login)) {
            throw new RuntimeException('Identifiant invalide (3 à 40 caractères : lettres, chiffres, point, tiret, souligné).');
        }
        if (!in_array($role, self::ROLES, true)) {
            throw new RuntimeException('Rôle invalide.');
        }
        if (!Context::valid($collectionId)) {
            throw new RuntimeException('Collection invalide.');
        }
        $displayName = Text::clean($displayName, 80) ?? ucfirst($login);
        $id ??= Text::uuid();
        if (!Context::valid($id)) {
            throw new RuntimeException('Identifiant de compte invalide.');
        }
        $password = self::randomPassword();
        $now = Text::nowIso();

        $user = [
            'id' => $id,
            'login' => $login,
            'display_name' => $displayName,
            'role' => $role,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'must_change_password' => true,
            'active' => true,
            'ai_enabled' => true,
            'quotas' => Quota::defaults(),
            'preferences' => self::cleanPreferences([]),
            'collection_id' => $collectionId,
            'session_epoch' => 1,
            'created_at' => $now,
            'updated_at' => $now,
            'last_login_at' => null,
        ];

        Store::users()->mutate(static function (array $data) use ($user): array {
            $data['version'] = 1;
            $data['users'] ??= [];
            foreach ($data['users'] as $existing) {
                if (($existing['login'] ?? null) === $user['login']) {
                    throw new RuntimeException('Cet identifiant est déjà utilisé.');
                }
            }
            $data['users'][] = $user;
            $data['updated_at'] = $user['created_at'];

            return $data;
        });

        return ['user' => $user, 'password' => $password];
    }

    /** @return array<string, mixed>|null */
    public static function setActive(string $id, bool $active): ?array
    {
        return self::update($id, static function (array $user) use ($active): array {
            if ($user['active'] !== $active) {
                $user['active'] = $active;
                if (!$active) {
                    $user['session_epoch'] = (int) ($user['session_epoch'] ?? 0) + 1;
                }
            }

            return $user;
        });
    }

    /** @return array<string, mixed>|null */
    public static function setAi(string $id, bool $enabled): ?array
    {
        return self::update($id, static function (array $user) use ($enabled): array {
            $user['ai_enabled'] = $enabled;

            return $user;
        });
    }

    /**
     * Remplace les quotas d'un compte (valeurs absentes conservées).
     *
     * @param array<string, mixed> $quotas
     * @return array<string, mixed>|null
     */
    public static function setQuotas(string $id, array $quotas): ?array
    {
        return self::update($id, static function (array $user) use ($quotas): array {
            $user['quotas'] = Quota::clean($quotas, is_array($user['quotas'] ?? null) ? $user['quotas'] : []);

            return $user;
        });
    }

    /**
     * Modifie le nom affiché et les préférences personnelles.
     *
     * @param array<string, mixed> $patch
     * @return array<string, mixed>|null
     */
    public static function setProfile(string $id, array $patch): ?array
    {
        return self::update($id, static function (array $user) use ($patch): array {
            if (array_key_exists('display_name', $patch)) {
                $name = Text::clean($patch['display_name'], 80);
                if ($name === null) {
                    throw new RuntimeException('Le nom affiché est obligatoire.');
                }
                $user['display_name'] = $name;
            }
            if (array_key_exists('preferences', $patch) && is_array($patch['preferences'])) {
                $user['preferences'] = self::cleanPreferences(
                    array_merge(is_array($user['preferences'] ?? null) ? $user['preferences'] : [], $patch['preferences']),
                );
            }

            return $user;
        });
    }

    /**
     * Préférences personnelles (indépendantes de la collection).
     *
     * @param array<string, mixed> $value
     * @return array{resolution: string}
     */
    private static function cleanPreferences(array $value): array
    {
        return ['resolution' => Presets::resolve(is_string($value['resolution'] ?? null) ? $value['resolution'] : null)];
    }

    /** @return array<string, mixed>|null */
    public static function setPassword(string $id, string $hash, bool $mustChange): ?array
    {
        return self::update($id, static function (array $user) use ($hash, $mustChange): array {
            $user['password_hash'] = $hash;
            $user['must_change_password'] = $mustChange;
            $user['session_epoch'] = (int) ($user['session_epoch'] ?? 0) + 1;

            return $user;
        });
    }

    /** Supprime un compte (utilisé pour annuler une création incomplète). */
    public static function delete(string $id): void
    {
        Store::users()->mutate(static function (array $data) use ($id): array {
            $data['users'] = array_values(array_filter(
                $data['users'] ?? [],
                static fn (mixed $user): bool => !is_array($user) || ($user['id'] ?? null) !== $id
            ));
            $data['updated_at'] = Text::nowIso();

            return $data;
        });
    }

    public static function recordLogin(string $id): void
    {
        self::update($id, static function (array $user): array {
            $user['last_login_at'] = Text::nowIso();
            $user['updated_at'] = Text::nowIso();

            return $user;
        });
    }

    public static function randomPassword(): string
    {
        $chars = [];
        $max = strlen(self::PASSWORD_ALPHABET) - 1;
        for ($i = 0; $i < 12; $i++) {
            $chars[] = self::PASSWORD_ALPHABET[random_int(0, $max)];
        }

        return implode('-', array_map('strval', [
            implode('', array_slice($chars, 0, 4)),
            implode('', array_slice($chars, 4, 4)),
            implode('', array_slice($chars, 8, 4)),
        ]));
    }

    /**
     * Vue publique d'un compte : jamais de hash ni d'époque de session.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function publicView(array $user): array
    {
        return [
            'id' => $user['id'] ?? null,
            'login' => $user['login'] ?? null,
            'display_name' => $user['display_name'] ?? null,
            'role' => $user['role'] ?? null,
            'active' => (bool) ($user['active'] ?? false),
            'ai_enabled' => (bool) ($user['ai_enabled'] ?? true),
            'quotas' => Quota::forUser($user),
            'preferences' => self::cleanPreferences(is_array($user['preferences'] ?? null) ? $user['preferences'] : []),
            'must_change_password' => (bool) ($user['must_change_password'] ?? false),
            'collection_id' => $user['collection_id'] ?? null,
            'created_at' => $user['created_at'] ?? null,
            'last_login_at' => $user['last_login_at'] ?? null,
        ];
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $fn
     * @return array<string, mixed>|null
     */
    private static function update(string $id, callable $fn): ?array
    {
        $result = null;

        Store::users()->mutate(static function (array $data) use ($id, $fn, &$result): array {
            $data['users'] ??= [];
            foreach ($data['users'] as $index => $user) {
                if (($user['id'] ?? null) !== $id) {
                    continue;
                }
                $next = $fn($user);
                $next['updated_at'] = Text::nowIso();
                $data['users'][$index] = $next;
                $data['updated_at'] = $next['updated_at'];
                $result = $next;
                break;
            }

            return $data;
        });

        return $result;
    }
}
