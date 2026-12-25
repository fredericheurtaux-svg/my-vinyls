<?php

declare(strict_types=1);

namespace Vinyle;

/**
 * Espace personnel de l'utilisateur connecté : informations du compte,
 * consommation, quotas, stockage et préférences.
 *
 * Tout est calculé à partir de la collection de la session courante : aucune
 * donnée d'un autre compte n'est lue ici.
 */
final class Account
{
    /**
     * @param array<string, mixed>|null $user
     * @return array<string, mixed>
     */
    public static function summary(?array $user = null): array
    {
        $user ??= Auth::user();
        if ($user === null) {
            throw new \RuntimeException('Session expirée.');
        }

        $collectionId = (string) ($user['collection_id'] ?? '');
        try {
            $collectionId = Context::id();
        } catch (RuntimeException) {
            // Compte sans collection : la session reste utilisable pour « Mon compte ».
        }
        $collection = Collections::find($collectionId);
        $reader = Auth::collectionRole() === Permissions::READER;
        $albums = $reader ? [] : Collection::albums();
        $pending = 0;
        foreach ($albums as $album) {
            if (($album['status'] ?? '') !== Collection::VALIDATED) {
                $pending++;
            }
        }

        return [
            'user' => Users::publicView($user),
            'collection' => [
                'id' => $collectionId,
                'name' => (string) ($collection['name'] ?? ''),
                'created_at' => (string) ($collection['created_at'] ?? ''),
            ],
            'albums' => [
                'total' => count($albums),
                'validated' => count($albums) - $pending,
                'pending' => $pending,
            ],
            'storage' => ($reader || $collectionId === '') ? [
                'bytes' => 0, 'used_mb' => 0.0, 'files' => 0,
                'media' => [
                    'originals' => ['files' => 0, 'bytes' => 0],
                    'covers' => ['files' => 0, 'bytes' => 0],
                    'thumbs' => ['files' => 0, 'bytes' => 0],
                ],
                'backups' => ['files' => 0, 'bytes' => 0],
                'json_bytes' => 0,
            ] : self::storage($collectionId),
            // Un lecteur ne consulte ni les quotas du gestionnaire ni la consommation IA.
            'quota' => $reader ? null : Quota::status($user),
            'usage' => $reader ? null : Usage::report(),
            'settings' => $collectionId === '' ? Settings::defaults() : Settings::read($collectionId),
        ];
    }

    /**
     * Identité complète du compte connecté (e-mail, vérification, accès).
     *
     * @return array<string, mixed>
     */
    public static function identity(): array
    {
        $user = Auth::user();
        if ($user === null) {
            throw new RuntimeException('Session expirée.');
        }
        $role = Auth::collectionRole();

        return [
            'id' => (string) $user['id'],
            'login' => (string) $user['login'],
            'display_name' => (string) $user['display_name'],
            'email' => (string) ($user['email'] ?? ''),
            'email_verified' => ($user['email_verified_at'] ?? null) !== null,
            'role' => (string) $user['role'],
            'is_admin' => Auth::isAdmin(),
            'collection_role' => $role,
            'can_write' => $role === Permissions::MANAGER,
            'read_only' => $role === Permissions::READER,
            'must_change_password' => Auth::mustChangePassword(),
        ];
    }

    /** Consommation d'un mois donné (ou du mois courant) et depuis la création. */
    public static function usage(string $month = ''): array
    {
        $user = Auth::user();
        if ($user === null) {
            throw new \RuntimeException('Session expirée.');
        }

        if (Auth::collectionRole() === Permissions::READER) {
            throw new ReadOnlyException('Les statistiques de consommation ne sont pas accessibles en lecture seule.');
        }

        return [
            'usage' => Usage::report($month === '' ? null : $month),
            'quota' => Quota::status($user),
        ];
    }

    /** Modifie le nom affiché et/ou les préférences du compte connecté. */
    public static function update(array $patch): array
    {
        $user = Auth::user();
        if ($user === null) {
            throw new \RuntimeException('Session expirée.');
        }

        $updated = Users::setProfile((string) $user['id'], $patch);
        if ($updated === null) {
            throw new \RuntimeException('Compte introuvable.');
        }
        Auth::refresh();

        return self::summary($updated);
    }

    /**
     * Détail du stockage d'une collection (lecture seule, sans dépendre de la
     * session) : médias, sauvegardes et fichiers JSON.
     *
     * @return array{bytes: int, used_mb: float, files: int, media: array<string, array{files: int, bytes: int}>, backups: array{files: int, bytes: int}, json_bytes: int}
     */
    public static function storage(string $collectionId): array
    {
        $dir = Context::dir($collectionId);
        $media = [];
        $total = 0;
        $files = 0;
        foreach (['originals', 'covers', 'thumbs'] as $kind) {
            $scan = self::scan($dir . '/media/' . $kind);
            $media[$kind] = $scan;
            $total += $scan['bytes'];
            $files += $scan['files'];
        }
        $backups = self::scan($dir . '/backups');
        $total += $backups['bytes'];
        $files += $backups['files'];

        $jsonBytes = 0;
        foreach (glob($dir . '/*.json') ?: [] as $path) {
            if (is_file($path)) {
                $jsonBytes += (int) filesize($path);
            }
        }
        $total += $jsonBytes;
        $files += count(glob($dir . '/*.json') ?: []);

        return [
            'bytes' => $total,
            'used_mb' => round($total / 1048576, 2),
            'files' => $files,
            'media' => $media,
            'backups' => $backups,
            'json_bytes' => $jsonBytes,
        ];
    }

    /** @return array{files: int, bytes: int} */
    private static function scan(string $directory): array
    {
        $files = 0;
        $bytes = 0;
        if (!is_dir($directory)) {
            return ['files' => 0, 'bytes' => 0];
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            if (is_file($path) && !is_link($path)) {
                $files++;
                $bytes += (int) filesize($path);
            }
        }

        return ['files' => $files, 'bytes' => $bytes];
    }
}
