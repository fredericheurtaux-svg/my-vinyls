<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;

/**
 * Dépôt des collections (`var/collections.json`) et de leur répertoire privé.
 *
 * L'identifiant de collection est un UUID indépendant du compte et du login.
 */
final class Collections
{
    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        $data = Store::collections()->read();
        $collections = $data['collections'] ?? [];

        return is_array($collections) ? array_values(array_filter($collections, 'is_array')) : [];
    }

    /** @return array<string, mixed>|null */
    public static function find(string $id): ?array
    {
        if (!Context::valid($id)) {
            return null;
        }
        foreach (self::all() as $collection) {
            if (($collection['id'] ?? null) === $id) {
                return $collection;
            }
        }

        return null;
    }

    /** Crée la collection, son répertoire privé et son fichier de préférences. */
    public static function create(string $name, string $ownerUserId, ?string $id = null): array
    {
        $name = Text::clean($name, 80);
        if ($name === null) {
            throw new RuntimeException('Le nom de la collection est obligatoire.');
        }
        $id ??= Text::uuid();
        if (!Context::valid($id)) {
            throw new RuntimeException('Identifiant de collection invalide.');
        }
        $now = Text::nowIso();

        Store::collections()->mutate(static function (array $data) use ($id, $name, $ownerUserId, $now): array {
            $data['version'] = 1;
            $data['collections'] ??= [];
            $data['updated_at'] = $now;
            $data['collections'][] = [
                'id' => $id,
                'name' => $name,
                'owner_user_id' => $ownerUserId,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            return $data;
        });

        // Création du répertoire privé et des emplacements attendus.
        $dir = Config::path('collections') . '/' . $id;
        foreach (['', '/backups', '/imports', '/media', '/media/originals', '/media/covers', '/media/thumbs'] as $sub) {
            if (!is_dir($dir . $sub) && !mkdir($dir . $sub, 0o775, true) && !is_dir($dir . $sub)) {
                throw new RuntimeException("Répertoire de collection inaccessible : $dir$sub");
            }
        }
        (new Store($dir . '/settings.json', $dir . '/backups', 10))->write([
            'version' => 1,
            'created_at' => $now,
            'display' => [],
        ]);

        return [
            'id' => $id,
            'name' => $name,
            'owner_user_id' => $ownerUserId,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
}
