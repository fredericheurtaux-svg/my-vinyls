<?php

declare(strict_types=1);

namespace Vinyle;

/**
 * Points d'entrée JSON consommés par le frontend.
 *
 * Le serveur ne fait que lire et écrire : le filtrage, le tri et la recherche
 * sont assurés côté navigateur à partir de la collection complète.
 */
final class Api
{
    public static function meta(): never
    {
        $provider = Ai\Factory::create();

        Response::json([
            'app' => [
                'name' => (string) Config::get('app.name', 'Mes vinyles'),
                'auth_enabled' => Auth::enabled(),
            ],
            'presets' => Presets::list(),
            'default_resolution' => Presets::resolve(null),
            'provider' => $provider->name(),
            'model' => $provider->model(),
            'available' => $provider->available(),
            'pricing' => Pricing::snapshot(),
            'limits' => [
                'max_bytes' => (int) Config::get('upload.max_bytes'),
                'allowed_mime' => (array) Config::get('upload.allowed_mime', []),
            ],
            'counters' => self::counters(),
            'imports' => Import::open(),
            'csrf' => Csrf::token(),
        ]);
    }

    public static function collection(): never
    {
        $data = Collection::read();
        $data['counters'] = self::counters();

        Response::json($data);
    }

    public static function createAlbum(): never
    {
        $payload = Request::payload();
        if (Text::clean($payload['artist'] ?? null) === null && Text::clean($payload['album'] ?? null) === null) {
            Response::error('Renseignez au moins un artiste ou un titre.');
        }

        Response::json(['album' => Collection::insert($payload)], 201);
    }

    public static function patchAlbum(string $id): never
    {
        $album = Collection::update($id, Request::payload());
        if ($album === null) {
            throw new NotFoundException('Album introuvable.');
        }

        Response::json(['album' => $album]);
    }

    public static function deleteAlbum(string $id): never
    {
        $removed = Collection::remove($id);
        if ($removed === null) {
            throw new NotFoundException('Album introuvable.');
        }

        $media = is_array($removed['media'] ?? null) ? $removed['media'] : [];
        Media::remove($media['original'] ?? null, $media['cover'] ?? null, $media['thumb'] ?? null);

        Response::json(['deleted' => $id, 'counters' => self::counters()]);
    }

    public static function createImport(): never
    {
        $state = Import::create();

        Response::json(['import' => ['id' => $state['id'], 'progress' => ['total' => 0, 'done' => 0, 'pending' => 0, 'error' => 0, 'remaining' => 0]]], 201);
    }

    public static function listImports(): never
    {
        Response::json(['imports' => Import::open()]);
    }

    public static function importState(string $id): never
    {
        Response::json(['import' => Import::state($id)]);
    }

    public static function addPhoto(string $id): never
    {
        $file = Request::file('photo');
        if ($file === null) {
            Response::error('Aucune photo reçue.');
        }

        $result = Import::add($id, $file);

        Response::json([
            'album' => $result['album'],
            'item' => $result['item'],
            'import' => Import::state($id),
        ], 201);
    }

    public static function analyzeNext(string $id): never
    {
        $payload = Request::payload();
        $resolution = is_string($payload['resolution'] ?? null) ? $payload['resolution'] : null;

        $result = Import::next($id, $resolution);

        Response::json([
            'idle' => $result['idle'],
            'album' => $result['album'],
            'item' => $result['item'],
            'progress' => $result['progress'],
            'import' => Import::state($id),
        ]);
    }

    public static function closeImport(string $id): never
    {
        Response::json(['import' => Import::close($id)]);
    }

    public static function exportCsv(): never
    {
        $rows = [[
            'artiste', 'album', 'annee', 'genres', 'styles', 'categorie',
            'statut', 'date_ajout', 'commentaire', 'pochette', 'musicbrainz_id',
        ]];

        foreach (Collection::albums() as $album) {
            $rows[] = [
                (string) ($album['artist'] ?? ''),
                (string) ($album['album'] ?? ''),
                $album['year'] === null ? '' : (string) $album['year'],
                implode(', ', (array) ($album['genres'] ?? [])),
                implode(', ', (array) ($album['styles'] ?? [])),
                (string) ($album['category'] ?? ''),
                (string) ($album['status'] ?? ''),
                (string) ($album['added_at'] ?? ''),
                (string) ($album['comment'] ?? ''),
                (string) ($album['media']['cover'] ?? ''),
                (string) ($album['musicbrainz_id'] ?? ''),
            ];
        }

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

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="vinyles-' . date('Y-m-d') . '.csv"');
        header('Content-Length: ' . strlen($csv));
        echo $csv;
        exit;
    }

    /** Archive ZIP de la collection et des photos, hors configuration (clés API). */
    public static function backup(): never
    {
        if (!class_exists('\ZipArchive')) {
            $json = json_encode(Collection::read(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="collection-' . date('Y-m-d') . '.json"');
            echo $json;
            exit;
        }

        $tmp = Config::path('tmp') . '/backup-' . bin2hex(random_bytes(6)) . '.zip';
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            Response::error('Création de l\'archive impossible.', 500);
        }

        $zip->addFromString(
            'collection.json',
            (string) json_encode(Collection::read(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );

        foreach (['originals', 'covers', 'thumbs'] as $kind) {
            $directory = Config::path($kind);
            foreach (glob($directory . '/*') ?: [] as $path) {
                if (is_file($path)) {
                    $zip->addFile($path, 'media/' . $kind . '/' . basename($path));
                }
            }
        }

        $zip->close();

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="vinyles-' . date('Y-m-d') . '.zip"');
        header('Content-Length: ' . filesize($tmp));
        readfile($tmp);
        @unlink($tmp);
        exit;
    }

    /** @return array<string, int> */
    private static function counters(): array
    {
        $albums = Collection::albums();
        $pending = 0;
        foreach ($albums as $album) {
            if (($album['status'] ?? '') !== Collection::VALIDATED) {
                $pending++;
            }
        }

        return [
            'total' => count($albums),
            'validated' => count($albums) - $pending,
            'pending' => $pending,
        ];
    }
}
