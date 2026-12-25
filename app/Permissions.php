<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;

/**
 * Autorisations d'accès aux collections (`var/permissions.json`).
 *
 * Une collection possède un gestionnaire (écriture) et zéro ou plusieurs
 * lecteurs (consultation seule). Le propriétaire déclaré dans
 * `collections.json` (`owner_user_id`) est gestionnaire à titre implicite :
 * les données V1/V2 restent ainsi valides sans migration préalable.
 *
 * Aucune méthode ne renvoie les autres autorisations d'un utilisateur :
 * un lecteur ne découvre jamais les collections qu'il ne consulte pas.
 */
final class Permissions
{
    public const MANAGER = 'manager';
    public const READER = 'reader';
    public const ROLES = [self::MANAGER, self::READER];

    /** Intervalle minimal entre deux écritures de `last_access_at` (secondes). */
    private const TOUCH_INTERVAL = 300;

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        $data = Store::permissions()->read();
        $entries = $data['permissions'] ?? [];

        return is_array($entries) ? array_values(array_filter($entries, 'is_array')) : [];
    }

    public static function roleFor(string $userId, string $collectionId): ?string
    {
        $entry = self::entry($userId, $collectionId);
        if ($entry !== null) {
            $role = $entry['role'] ?? null;

            return in_array($role, self::ROLES, true) ? $role : null;
        }

        $collection = Collections::find($collectionId);
        if ($collection !== null && ($collection['owner_user_id'] ?? null) === $userId) {
            return self::MANAGER;
        }

        return null;
    }

    /**
     * Collections accessibles par un compte, indexées par identifiant.
     *
     * @return array<string, array{id: string, name: string, manager: string, role: string, last_access_at: string|null}>
     */
    public static function collectionsOf(string $userId): array
    {
        $entries = self::all();
        $users = [];
        foreach (Users::all() as $user) {
            $users[(string) ($user['id'] ?? '')] = $user;
        }

        $out = [];
        foreach (Collections::all() as $collection) {
            $id = (string) ($collection['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $role = null;
            $last = null;
            foreach ($entries as $entry) {
                if (($entry['user_id'] ?? null) === $userId && ($entry['collection_id'] ?? null) === $id) {
                    $role = in_array($entry['role'] ?? null, self::ROLES, true) ? (string) $entry['role'] : null;
                    $last = is_string($entry['last_access_at'] ?? null) ? $entry['last_access_at'] : null;
                    break;
                }
            }
            if ($role === null && ($collection['owner_user_id'] ?? null) === $userId) {
                $role = self::MANAGER;
            }
            if ($role === null) {
                continue;
            }
            $owner = $users[(string) ($collection['owner_user_id'] ?? '')] ?? null;
            $out[$id] = [
                'id' => $id,
                'name' => (string) ($collection['name'] ?? ''),
                'manager' => (string) ($owner['display_name'] ?? $owner['login'] ?? ''),
                'role' => $role,
                'last_access_at' => $last,
            ];
        }

        return $out;
    }

    /**
     * Autorisations portant sur une collection, avec l'identité minimale des
     * comptes concernés (jamais leurs autres accès).
     *
     * @return list<array<string, mixed>>
     */
    public static function forCollection(string $collectionId): array
    {
        $users = [];
        foreach (Users::all() as $user) {
            $users[(string) ($user['id'] ?? '')] = $user;
        }

        $out = [];
        foreach (self::all() as $entry) {
            if (($entry['collection_id'] ?? null) !== $collectionId) {
                continue;
            }
            $user = $users[(string) ($entry['user_id'] ?? '')] ?? null;
            if ($user === null) {
                continue;
            }
            $out[] = [
                'user_id' => (string) $user['id'],
                'display_name' => (string) ($user['display_name'] ?? ''),
                'login' => (string) ($user['login'] ?? ''),
                'email' => (string) ($user['email'] ?? ''),
                'email_verified' => ($user['email_verified_at'] ?? null) !== null,
                'active' => ($user['active'] ?? false) === true,
                'role' => (string) ($entry['role'] ?? self::READER),
                'granted_at' => $entry['granted_at'] ?? null,
                'granted_by' => $entry['granted_by'] ?? null,
                'last_access_at' => $entry['last_access_at'] ?? null,
            ];
        }

        return $out;
    }

    /**
     * Accorde (ou confirme) un accès. Idempotent : un accès existant n'est pas
     * dupliqué ; son rôle n'est modifié que s'il diffère.
     *
     * @return array<string, mixed>
     */
    public static function grant(string $userId, string $collectionId, string $role, string $grantedBy): array
    {
        if (!in_array($role, self::ROLES, true)) {
            throw new RuntimeException('Rôle de collection invalide.');
        }
        if (Collections::find($collectionId) === null) {
            throw new RuntimeException('Collection inconnue.');
        }
        if (Users::find($userId) === null) {
            throw new RuntimeException('Compte introuvable.');
        }

        $stored = [];
        $now = Text::nowIso();

        Store::permissions()->mutate(static function (array $data) use ($userId, $collectionId, $role, $grantedBy, $now, &$stored): array {
            $data['version'] = 1;
            $data['permissions'] ??= [];
            foreach ($data['permissions'] as $index => $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                if (($entry['user_id'] ?? null) === $userId && ($entry['collection_id'] ?? null) === $collectionId) {
                    $entry['role'] = $role;
                    $data['permissions'][$index] = $entry;
                    $stored = $entry;
                    $data['updated_at'] = $now;

                    return $data;
                }
            }
            $entry = [
                'user_id' => $userId,
                'collection_id' => $collectionId,
                'role' => $role,
                'granted_by' => $grantedBy,
                'granted_at' => $now,
                'last_access_at' => null,
            ];
            $data['permissions'][] = $entry;
            $data['updated_at'] = $now;
            $stored = $entry;

            return $data;
        });

        return $stored;
    }

    /** Retire un accès. Retourne `true` si une entrée a été supprimée. */
    public static function revoke(string $userId, string $collectionId): bool
    {
        $removed = false;

        Store::permissions()->mutate(static function (array $data) use ($userId, $collectionId, &$removed): array {
            $data['permissions'] ??= [];
            $before = count($data['permissions']);
            $data['permissions'] = array_values(array_filter(
                $data['permissions'],
                static fn (mixed $entry): bool => !is_array($entry)
                    || ($entry['user_id'] ?? null) !== $userId
                    || ($entry['collection_id'] ?? null) !== $collectionId
            ));
            $removed = count($data['permissions']) < $before;
            if ($removed) {
                $data['updated_at'] = Text::nowIso();
            }

            return $data;
        });

        return $removed;
    }

    /**
     * Horodate la dernière consultation d'une collection (écriture limitée
     * dans le temps pour préserver les fichiers JSON et les performances).
     */
    public static function touch(string $userId, string $collectionId, ?int $now = null): void
    {
        $now ??= time();
        $entry = self::entry($userId, $collectionId);
        if ($entry === null) {
            return;
        }

        $last = $entry['last_access_at'] ?? null;
        if (is_string($last)) {
            $stamp = strtotime($last);
            if ($stamp !== false && $now - $stamp < self::TOUCH_INTERVAL) {
                return;
            }
        }

        $iso = gmdate('Y-m-d\TH:i:s\Z', $now);
        Store::permissions()->mutate(static function (array $data) use ($userId, $collectionId, $iso): array {
            $data['permissions'] ??= [];
            foreach ($data['permissions'] as $index => $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                if (($entry['user_id'] ?? null) === $userId && ($entry['collection_id'] ?? null) === $collectionId) {
                    if (($entry['last_access_at'] ?? null) === $iso) {
                        return $data;
                    }
                    $data['permissions'][$index]['last_access_at'] = $iso;
                    $data['updated_at'] = $iso;
                    break;
                }
            }

            return $data;
        });
    }

    /** @return array<string, mixed>|null */
    private static function entry(string $userId, string $collectionId): ?array
    {
        if ($userId === '' || !Context::valid($collectionId)) {
            return null;
        }
        foreach (self::all() as $entry) {
            if (($entry['user_id'] ?? null) === $userId && ($entry['collection_id'] ?? null) === $collectionId) {
                return $entry;
            }
        }

        return null;
    }
}
