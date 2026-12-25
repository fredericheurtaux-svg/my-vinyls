<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;
use ZipArchive;

/**
 * Exports et sauvegardes d'une collection, générés uniquement à la demande.
 *
 * Un export ne contient jamais de secret (clé API, mot de passe, identifiant de
 * compte) ni de donnée d'une autre collection : uniquement les albums, les
 * réglages de la collection, les statistiques agrégées et éventuellement les
 * photographies.
 */
final class Export
{
    public const FORMAT = 'vinyle-backup';

    public const VERSION = 2;

    public const MEDIA_KINDS = ['originals', 'covers', 'thumbs'];

    /** Lignes de l'inventaire CSV (en-tête compris). */
    public static function csvRows(): array
    {
        $rows = [[
            'artiste', 'album', 'annee', 'type', 'genres', 'styles', 'categorie', 'proprietaire',
            'valeur_basse_eur', 'valeur_haute_eur', 'valeur_moyenne_eur', 'valorise_le', 'source_valeur',
            'statut', 'date_ajout', 'commentaire', 'pochette', 'musicbrainz_id',
        ]];

        foreach (Collection::albums() as $album) {
            $market = is_array($album['market'] ?? null) ? $album['market'] : [];
            $rows[] = [
                (string) ($album['artist'] ?? ''),
                (string) ($album['album'] ?? ''),
                $album['year'] === null ? '' : (string) $album['year'],
                (string) ($album['speed'] ?? Collection::DEFAULT_SPEED),
                implode(', ', (array) ($album['genres'] ?? [])),
                implode(', ', (array) ($album['styles'] ?? [])),
                (string) ($album['category'] ?? ''),
                (string) ($album['owner'] ?? ''),
                self::number($market['low_eur'] ?? null),
                self::number($market['high_eur'] ?? null),
                self::number($market['value_eur'] ?? null),
                (string) ($market['checked_at'] ?? ''),
                (string) ($market['source'] ?? ''),
                (string) ($album['status'] ?? ''),
                (string) ($album['added_at'] ?? ''),
                (string) ($album['comment'] ?? ''),
                (string) ($album['media']['cover'] ?? ''),
                (string) ($album['musicbrainz_id'] ?? ''),
            ];
        }

        return $rows;
    }

    /** Inventaire CSV exploitable dans un tableur. */
    public static function csv(): never
    {
        $rows = self::csvRows();

        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            Response::error('Export impossible.', 500);
        }
        fwrite($handle, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($handle, $row, ';', '"', '\\');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        self::send('text/csv; charset=utf-8', 'vinyles-' . date('Y-m-d') . '.csv', $csv);
    }

    /** Collection complète (albums, réglages, statistiques agrégées) en JSON. */
    public static function json(): never
    {
        self::send('application/json; charset=utf-8', 'vinyles-' . date('Y-m-d') . '.json', self::encode(self::payload()));
    }

    /**
     * Sauvegarde ZIP complète : JSON, réglages, statistiques et photographies.
     * Les originaux ne sont inclus que s'ils sont demandés (poids).
     */
    public static function backup(bool $originals = true): never
    {
        $tmp = Config::path('tmp') . '/export-' . bin2hex(random_bytes(6)) . '.zip';
        $files = self::files($originals);

        try {
            if (class_exists(ZipArchive::class)) {
                self::zipArchive($tmp, $files);
            } else {
                Zip::write($tmp, $files);
            }
            $data = (string) file_get_contents($tmp);
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }

        self::send('application/zip', 'vinyles-' . date('Y-m-d') . '.zip', $data);
    }

    /**
     * Contenu logique d'un export JSON (sans aucun secret).
     *
     * @return array<string, mixed>
     */
    public static function payload(): array
    {
        $settings = Settings::read();

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'exported_at' => Text::nowIso(),
            'app' => (string) Config::get('app.name', 'Mes vinyles'),
            'collection' => self::meta(),
            'settings' => [
                'owners' => $settings['owners'],
                'categories' => $settings['categories'],
                'styles' => $settings['styles'],
                'display' => $settings['display'],
            ],
            'usage' => self::usage(),
            'albums' => Collection::albums(),
        ];
    }

    /**
     * Fichiers à archiver : nom dans le ZIP => données ou chemin local.
     *
     * @return array<string, array{path?: string, data?: string}>
     */
    public static function files(bool $originals): array
    {
        $files = [];
        $collection = self::meta();
        $albums = Collection::albums();

        $files['manifest.json'] = ['data' => self::encode([
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'exported_at' => Text::nowIso(),
            'app' => (string) Config::get('app.name', 'Mes vinyles'),
            'collection_name' => $collection['name'],
            'albums' => count($albums),
            'includes_originals' => $originals,
        ])];
        $files['collection.json'] = ['data' => self::encode(Collection::read())];
        $files['settings.json'] = ['data' => self::encode(Settings::read())];
        $files['usage.json'] = ['data' => self::encode(self::usage())];

        $root = Context::dir(Context::id());
        foreach (self::MEDIA_KINDS as $kind) {
            if ($kind === 'originals' && !$originals) {
                continue;
            }
            foreach (self::listMedia($root, $kind) as $name => $path) {
                $files['media/' . $kind . '/' . $name] = ['path' => $path];
            }
        }

        return $files;
    }

    /**
     * Liste des médias d'une collection (noms validés, fichiers réguliers uniquement).
     *
     * @return array<string, string> nom => chemin absolu
     */
    public static function listMedia(string $collectionDir, string $kind): array
    {
        if (!in_array($kind, self::MEDIA_KINDS, true)) {
            return [];
        }
        $directory = $collectionDir . '/media/' . $kind;
        if (!is_dir($directory) || is_link($directory)) {
            return [];
        }
        $found = [];
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            if (is_file($path) && !is_link($path) && Media::validName($entry)) {
                $found[$entry] = $path;
            }
        }

        return $found;
    }

    /** @return array{name: string, created_at: string} */
    private static function meta(): array
    {
        $user = Auth::user();
        $collection = $user === null ? null : Collections::find((string) ($user['collection_id'] ?? ''));

        return [
            'name' => (string) ($collection['name'] ?? ''),
            'created_at' => (string) ($collection['created_at'] ?? ''),
        ];
    }

    /** Statistiques agrégées, sans les réservations en cours. */
    private static function usage(): array
    {
        $usage = Usage::report();

        return [
            'month' => $usage['month'],
            'month_summary' => $usage['month_summary'],
            'all_time' => $usage['all_time'],
            'history' => $usage['history'],
        ];
    }

    /** @param array<string, array{path?: string, data?: string}> $files */
    private static function zipArchive(string $tmp, array $files): void
    {
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Création de l\'archive impossible.');
        }
        foreach ($files as $name => $file) {
            if (isset($file['path'])) {
                $zip->addFile($file['path'], $name);
            } else {
                $zip->addFromString($name, (string) ($file['data'] ?? ''));
            }
        }
        if (!$zip->close()) {
            throw new RuntimeException('Écriture de l\'archive impossible.');
        }
    }

    /** @param array<string, mixed> $data */
    public static function encode(array $data): string
    {
        return (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function send(string $type, string $filename, string $body): never
    {
        header('Content-Type: ' . $type);
        header('Cache-Control: no-store, private');
        header('Vary: Cookie');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($body));
        echo $body;
        exit;
    }

    private static function number(mixed $value): string
    {
        return is_numeric($value) ? (string) round((float) $value, 2) : '';
    }
}
