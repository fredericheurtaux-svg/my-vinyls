<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;
use Throwable;

/**
 * Restauration d'une collection depuis une sauvegarde « vinyle-backup ».
 *
 * Deux temps : `check()` analyse l'archive et prépare un rapport, `apply()`
 * remplace la collection après confirmation explicite, en créant d'abord une
 * sauvegarde de sécurité. Les comptes, rôles, quotas et autorisations ne sont
 * jamais touchés : seuls le JSON de la collection, ses réglages et ses médias
 * sont remplacés.
 */
final class Restore
{
    public const MAX_ARCHIVE = 314572800;
    public const MAX_MEDIA_FILE = 26214400;
    public const MAX_JSON_FILE = 8388608;
    public const MAX_TOTAL = 1048576000;
    public const TTL = 1800;
    private const CONFIRM = 'RESTAURER';

    private const JSON_FILES = ['manifest.json', 'collection.json', 'settings.json', 'usage.json'];
    private const EXTENSIONS = [
        'originals' => ['jpg', 'jpeg', 'png', 'webp', 'gif'],
        'covers' => ['jpg', 'jpeg', 'png', 'webp'],
        'thumbs' => ['jpg', 'jpeg', 'png', 'webp'],
    ];

    /**
     * Analyse l'archive envoyée et prépare la restauration.
     *
     * @param array<string, mixed> $file entrée de $_FILES
     * @return array<string, mixed> rapport affiché avant confirmation
     */
    public static function check(array $file): array
    {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            throw new RuntimeException(self::uploadError($error));
        }
        $source = (string) ($file['tmp_name'] ?? '');
        if ($source === '' || !is_file($source)) {
            throw new RuntimeException('Archive introuvable.');
        }
        $size = filesize($source);
        if ($size === false || $size <= 0) {
            throw new RuntimeException('Archive vide.');
        }
        if ($size > self::MAX_ARCHIVE) {
            throw new RuntimeException('Archive trop volumineuse (300 Mo maximum).');
        }
        $magic = (string) file_get_contents($source, false, null, 0, 4);
        if ($magic !== "PK\x03\x04" && $magic !== "PK\x05\x06") {
            throw new RuntimeException('Format non reconnu : archive ZIP attendue.');
        }

        self::prune();
        $token = bin2hex(random_bytes(16));
        $archive = self::tokenPath($token) . '.zip';
        if (!is_uploaded_file($source)) {
            if (!@copy($source, $archive)) {
                throw new RuntimeException('Enregistrement de l’archive impossible.');
            }
        } elseif (!@move_uploaded_file($source, $archive)) {
            if (!@copy($source, $archive)) {
                throw new RuntimeException('Enregistrement de l’archive impossible.');
            }
        }
        @chmod($archive, 0o600);

        try {
            $zip = new Unzip($archive, 8000, self::MAX_TOTAL);
            $content = self::collect($zip);
            $zip->close();
        } catch (Throwable $e) {
            @unlink($archive);
            throw $e instanceof RuntimeException ? $e : new RuntimeException('Archive invalide : ' . $e->getMessage());
        }

        $report = self::report($content);
        $report['created_at'] = Text::nowIso();
        $report['expires_at'] = date(DATE_ATOM, time() + self::TTL);
        $report['collection_id'] = Context::id();
        $report['albums'] = count($content['albums']);

        $encoded = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false || file_put_contents(self::tokenPath($token) . '.json', $encoded, LOCK_EX) === false) {
            @unlink($archive);
            throw new RuntimeException('Préparation de la restauration impossible.');
        }

        return ['token' => $token] + $report;
    }

    /**
     * Remplace la collection courante par la sauvegarde analysée.
     *
     * @return array{albums: int, media: array<string, int>, backup: string, restored_at: string}
     */
    public static function apply(string $token, string $confirm): array
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            throw new RuntimeException('Demande de restauration invalide.');
        }
        if (strtoupper(trim($confirm)) !== self::CONFIRM) {
            throw new RuntimeException('Confirmation explicite requise pour restaurer la collection.');
        }
        $archive = self::tokenPath($token) . '.zip';
        $reportFile = self::tokenPath($token) . '.json';
        if (!is_file($archive) || !is_file($reportFile)) {
            throw new RuntimeException('Sauvegarde expirée ou introuvable : relancez l’analyse.');
        }
        if (filemtime($archive) !== false && time() - (int) filemtime($archive) > self::TTL) {
            @unlink($archive);
            @unlink($reportFile);
            throw new RuntimeException('Sauvegarde expirée : relancez l’analyse.');
        }
        $report = json_decode((string) file_get_contents($reportFile), true);
        if (!is_array($report) || ($report['collection_id'] ?? '') !== Context::id()) {
            throw new RuntimeException('Cette sauvegarde n’est pas destinée à votre collection.');
        }

        $lock = fopen(Context::path() . '/restore.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new RuntimeException('Verrou de restauration indisponible.');
        }

        $staging = rtrim(Config::path('tmp'), '/') . '/restore-' . $token . '-' . bin2hex(random_bytes(4));
        $rollbackDir = null;
        $mediaDir = Context::dir(Context::id()) . '/media';
        $replaced = false;
        $oldCollection = null;
        $oldSettings = null;

        try {
            $user = Auth::user();
            if ($user === null) {
                throw new RuntimeException('Session requise.');
            }
            $oldCollection = Store::collection()->read();
            $oldSettings = Store::settings()->read();

            $zip = new Unzip($archive, 8000, self::MAX_TOTAL);
            $content = self::collect($zip);

            if (!mkdir($staging . '/media/originals', 0o775, true) && !is_dir($staging . '/media/originals')) {
                throw new RuntimeException('Espace temporaire indisponible.');
            }
            foreach (['covers', 'thumbs'] as $kind) {
                if (!is_dir($staging . '/media/' . $kind)) {
                    mkdir($staging . '/media/' . $kind, 0o775, true);
                }
            }

            $mediaCounts = ['originals' => 0, 'covers' => 0, 'thumbs' => 0];
            foreach ($content['media'] as $item) {
                $data = $zip->read($item['entry']);
                if (strlen($data) !== $item['size']) {
                    throw new RuntimeException('Fichier média incomplet : ' . $item['name']);
                }
                if (!self::signature($data, $item['extension'])) {
                    throw new RuntimeException('Fichier média invalide : ' . $item['name']);
                }
                $target = $staging . '/media/' . $item['kind'] . '/' . $item['name'];
                if (file_put_contents($target, $data) === false) {
                    throw new RuntimeException('Écriture du média impossible : ' . $item['name']);
                }
                @chmod($target, 0o640);
                unset($data);
                $mediaCounts[$item['kind']]++;
            }
            $zip->close();
            $zip = null;

            $albums = [];
            $ids = [];
            foreach ($content['albums'] as $album) {
                $built = Collection::build($album);
                $id = (string) $built['id'];
                if (isset($ids[$id])) {
                    throw new RuntimeException('Identifiant d’album en double : ' . $id);
                }
                $ids[$id] = true;
                $albums[] = $built;
            }

            $newCollection = [
                'version' => 1,
                'updated_at' => Text::nowIso(),
                'albums' => $albums,
            ];
            $newSettings = Settings::normalize($content['settings']);
            $newSettings['updated_at'] = Text::nowIso();

            $quotas = Quota::forUser($user);
            $limit = $quotas['storage_mb'] ?? null;
            if ($limit !== null) {
                $total = self::collectionBytes(true) + self::treeBytes($staging);
                if ($total > (float) $limit * 1048576) {
                    throw new RuntimeException(sprintf(
                        'Restauration refusée : %s Mo dépasserait votre limite de stockage (%s Mo).',
                        number_format($total / 1048576, 1, ',', ' '),
                        rtrim(rtrim(number_format((float) $limit, 1, ',', ' '), '0'), ','),
                    ));
                }
            }

            $safetyDir = Context::path('backups');
            $backupName = 'pre-restore-' . date('Ymd-His') . '-' . bin2hex(random_bytes(2)) . '.zip';
            Zip::write($safetyDir . '/' . $backupName, Export::files(true));

            if (is_dir($mediaDir)) {
                $rollbackDir = Context::dir(Context::id()) . '/media.pre-restore-' . bin2hex(random_bytes(4));
                if (!@rename($mediaDir, $rollbackDir)) {
                    throw new RuntimeException('Sauvegarde des médias actuels impossible.');
                }
            }
            if (!@rename($staging . '/media', $mediaDir)) {
                if ($rollbackDir !== null) {
                    @rename($rollbackDir, $mediaDir);
                    $rollbackDir = null;
                }
                throw new RuntimeException('Installation des nouveaux médias impossible.');
            }
            $replaced = true;

            Store::collection()->write($newCollection);
            Store::settings()->write($newSettings);

            self::removeTree($staging);
            if ($rollbackDir !== null) {
                self::removeTree($rollbackDir);
            }
            self::pruneSafety($safetyDir);
            @unlink($archive);
            @unlink($reportFile);

            return [
                'albums' => count($albums),
                'media' => $mediaCounts,
                'backup' => $backupName,
                'restored_at' => Text::nowIso(),
            ];
        } catch (Throwable $e) {
            if (isset($zip) && $zip instanceof Unzip) {
                $zip->close();
            }
            if ($replaced) {
                if ($rollbackDir !== null && is_dir($rollbackDir)) {
                    self::removeTree($mediaDir);
                    @rename($rollbackDir, $mediaDir);
                }
                try {
                    if (is_array($oldCollection)) {
                        Store::collection()->write($oldCollection);
                    }
                    if (is_array($oldSettings)) {
                        Store::settings()->write($oldSettings);
                    }
                } catch (Throwable) {
                    // On conserve l'erreur d'origine : les sauvegardes JSON restent disponibles.
                }
            } elseif ($rollbackDir !== null && is_dir($rollbackDir) && !is_dir($mediaDir)) {
                @rename($rollbackDir, $mediaDir);
            }
            self::removeTree($staging);
            throw $e instanceof RuntimeException ? $e : new RuntimeException('Restauration impossible : ' . $e->getMessage());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Lit et valide le contenu de l'archive.
     *
     * @return array{manifest: array<string, mixed>, albums: list<array<string, mixed>>, settings: array<string, mixed>, media: list<array{kind: string, name: string, extension: string, entry: string, size: int}>}
     */
    private static function collect(Unzip $zip): array
    {
        $entries = $zip->entries();
        $media = [];
        $json = [];

        foreach ($entries as $name => $size) {
            $name = (string) $name;
            if ($name === '' || str_contains($name, '\\') || str_contains($name, "\0") || str_starts_with($name, '/')) {
                throw new RuntimeException('Chemin non autorisé dans l’archive.');
            }
            if (str_ends_with($name, '/')) {
                continue;
            }
            $segments = explode('/', $name);
            foreach ($segments as $segment) {
                if ($segment === '' || $segment === '.' || $segment === '..') {
                    throw new RuntimeException('Chemin non autorisé dans l’archive : ' . $name);
                }
            }
            if (in_array($name, self::JSON_FILES, true)) {
                if ($size > self::MAX_JSON_FILE) {
                    throw new RuntimeException('Fichier JSON trop volumineux : ' . $name);
                }
                $json[$name] = true;
                continue;
            }
            if (count($segments) === 3 && $segments[0] === 'media') {
                $kind = $segments[1];
                $file = $segments[2];
                if (!isset(self::EXTENSIONS[$kind]) || !Media::validName($file)) {
                    throw new RuntimeException('Média non autorisé dans l’archive : ' . $name);
                }
                $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                if (!in_array($extension, self::EXTENSIONS[$kind], true)) {
                    throw new RuntimeException('Format de média non autorisé : ' . $name);
                }
                if ($size <= 0 || $size > self::MAX_MEDIA_FILE) {
                    throw new RuntimeException('Média trop volumineux : ' . $name);
                }
                $media[] = [
                    'kind' => $kind,
                    'name' => $file,
                    'extension' => $extension,
                    'entry' => $name,
                    'size' => $size,
                ];
                continue;
            }
            throw new RuntimeException('Fichier non autorisé dans l’archive : ' . $name);
        }

        if (!isset($json['manifest.json'])) {
            throw new RuntimeException('Sauvegarde incomplète : manifest.json manquant.');
        }
        $manifest = self::decode($zip->read('manifest.json'), 'manifest.json');
        if (($manifest['format'] ?? null) !== Export::FORMAT) {
            throw new RuntimeException('Format de sauvegarde non reconnu.');
        }
        $version = $manifest['version'] ?? null;
        if (!is_int($version) || $version < 1 || $version > Export::VERSION) {
            throw new RuntimeException('Version de sauvegarde non prise en charge.');
        }

        if (!isset($json['collection.json'])) {
            throw new RuntimeException('Sauvegarde incomplète : collection.json manquant.');
        }
        $collection = self::decode($zip->read('collection.json'), 'collection.json');
        $albums = $collection['albums'] ?? null;
        if (!is_array($albums) || !array_is_list($albums)) {
            throw new RuntimeException('Structure des albums invalide.');
        }
        $seen = [];
        $cleanAlbums = [];
        foreach ($albums as $index => $album) {
            if (!is_array($album)) {
                throw new RuntimeException('Album invalide à la position ' . ($index + 1) . '.');
            }
            $id = $album['id'] ?? null;
            if (!is_string($id) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $id) !== 1) {
                throw new RuntimeException('Identifiant d’album invalide à la position ' . ($index + 1) . '.');
            }
            if (isset($seen[$id])) {
                throw new RuntimeException('Identifiant d’album en double : ' . $id);
            }
            $seen[$id] = true;
            if (isset($album['media']) && is_array($album['media'])) {
                foreach (['original', 'cover', 'thumb'] as $key) {
                    $value = $album['media'][$key] ?? null;
                    if ($value !== null && $value !== '' && (!is_string($value) || !Media::validName($value))) {
                        throw new RuntimeException('Référence média invalide dans l’album ' . $id . '.');
                    }
                }
            }
            $cleanAlbums[] = $album;
        }

        $settings = [];
        if (isset($json['settings.json'])) {
            $settings = self::decode($zip->read('settings.json'), 'settings.json');
            if (!is_array($settings)) {
                throw new RuntimeException('Réglages de collection invalides.');
            }
        }

        return [
            'manifest' => $manifest,
            'albums' => $cleanAlbums,
            'settings' => $settings,
            'media' => $media,
        ];
    }

    /** @return array<string, mixed> */
    private static function decode(string $json, string $name): array
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new RuntimeException('JSON invalide : ' . $name);
        }

        return $data;
    }

    /**
     * @param array{manifest: array<string, mixed>, albums: list<array<string, mixed>>, settings: array<string, mixed>, media: list<array{kind: string, name: string, extension: string, entry: string, size: int}>} $content
     * @return array<string, mixed>
     */
    private static function report(array $content): array
    {
        $counts = ['originals' => 0, 'covers' => 0, 'thumbs' => 0];
        $bytes = ['originals' => 0, 'covers' => 0, 'thumbs' => 0];
        foreach ($content['media'] as $item) {
            $counts[$item['kind']]++;
            $bytes[$item['kind']] += $item['size'];
        }
        $settings = Settings::normalize($content['settings']);
        $manifest = $content['manifest'];

        return [
            'format' => (string) ($manifest['format'] ?? ''),
            'version' => (int) ($manifest['version'] ?? 0),
            'exported_at' => is_string($manifest['exported_at'] ?? null) ? $manifest['exported_at'] : null,
            'app' => is_string($manifest['app'] ?? null) ? $manifest['app'] : '',
            'collection_name' => is_string($manifest['collection_name'] ?? null) ? $manifest['collection_name'] : '',
            'includes_originals' => (bool) ($manifest['includes_originals'] ?? false),
            'album_count' => count($content['albums']),
            'media' => $counts,
            'media_bytes' => $bytes,
            'settings' => [
                'owners' => count($settings['owners']),
                'categories' => count($settings['categories']),
                'styles' => count($settings['styles']),
            ],
            'consequences' => [
                'Tous les albums, réglages et médias actuels de votre collection seront remplacés.',
                'Vos comptes, rôles, quotas et autorisations ne sont pas concernés.',
                'Vos statistiques de consommation API sont conservées telles quelles.',
                'Une sauvegarde de sécurité de la collection actuelle est créée avant remplacement.',
            ],
        ];
    }

    private static function signature(string $data, string $extension): bool
    {
        return match ($extension) {
            'jpg', 'jpeg' => str_starts_with($data, "\xFF\xD8\xFF"),
            'png' => str_starts_with($data, "\x89PNG\r\n\x1A\n"),
            'gif' => str_starts_with($data, 'GIF87a') || str_starts_with($data, 'GIF89a'),
            'webp' => strlen($data) >= 12 && substr($data, 0, 4) === 'RIFF' && substr($data, 8, 4) === 'WEBP',
            default => false,
        };
    }

    private static function tokenPath(string $token): string
    {
        $dir = rtrim(Config::path('tmp'), '/') . '/restore';
        if (!is_dir($dir) && !mkdir($dir, 0o700, true) && !is_dir($dir)) {
            throw new RuntimeException('Espace temporaire indisponible.');
        }

        return $dir . '/' . $token;
    }

    private static function prune(): void
    {
        $dir = rtrim(Config::path('tmp'), '/') . '/restore';
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_file($path) && filemtime($path) !== false && time() - (int) filemtime($path) > self::TTL) {
                @unlink($path);
            }
        }
    }

    private static function pruneSafety(string $dir): void
    {
        $files = glob(rtrim($dir, '/') . '/pre-restore-*.zip') ?: [];
        if (count($files) <= 5) {
            return;
        }
        sort($files);
        foreach (array_slice($files, 0, count($files) - 5) as $old) {
            @unlink($old);
        }
    }

    private static function collectionBytes(bool $withoutMedia): int
    {
        $dir = Context::dir(Context::id());

        return self::dirBytes($dir, $withoutMedia ? ['media'] : []);
    }

    private static function dirBytes(string $dir, array $skip = []): int
    {
        $total = 0;
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || is_link($dir . '/' . $entry)) {
                continue;
            }
            if (in_array($entry, $skip, true)) {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $total += self::dirBytes($path, []);
            } elseif (is_file($path)) {
                $total += (int) filesize($path);
            }
        }

        return $total;
    }

    private static function treeBytes(string $dir): int
    {
        return is_dir($dir) ? self::dirBytes($dir, []) : 0;
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                self::removeTree($path);
            }
        }
        @rmdir($dir);
    }

    private static function uploadError(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Archive trop volumineuse pour le serveur.',
            UPLOAD_ERR_PARTIAL => 'Envoi incomplet : réessayez.',
            UPLOAD_ERR_NO_FILE => 'Aucune archive sélectionnée.',
            default => 'Envoi de l’archive impossible.',
        };
    }
}
