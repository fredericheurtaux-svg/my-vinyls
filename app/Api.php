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
        $user = Auth::user();
        $role = Auth::collectionRole();
        $canWrite = $role === Permissions::MANAGER;
        $selected = Auth::collectionId();
        $collection = $selected === null ? null : Collections::find($selected);
        $collections = [];
        foreach (Auth::collections() as $item) {
            $collections[] = [
                'id' => $item['id'],
                'name' => $item['name'],
                'manager' => $item['manager'],
                'role' => $item['role'],
            ];
        }

        Response::json([
            'app' => [
                'name' => (string) Config::get('app.name', 'Mes vinyles'),
            ],
            'user' => $user === null ? null : [
                'login' => $user['login'],
                'display_name' => $user['display_name'],
                'role' => $user['role'],
                'is_admin' => Auth::isAdmin(),
                'must_change_password' => Auth::mustChangePassword(),
                'ai_enabled' => Auth::aiEnabled(),
            ],
            'collection' => $collection === null ? null : [
                'id' => $collection['id'],
                'name' => $collection['name'],
            ],
            'collection_role' => $role,
            'can_write' => $canWrite,
            'read_only' => $role === Permissions::READER,
            'collections' => $collections,
            'presets' => Presets::list(),
            'default_resolution' => Presets::resolve(null),
            'provider' => $provider->name(),
            'model' => $provider->model(),
            'available' => $provider->available() && Auth::aiEnabled(),
            'valuation' => ['model' => Ai\Factory::estimator()->model()],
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

        // La valorisation n'est communiquée qu'aux gestionnaires : un lecteur ne
        // reçoit aucune estimation, même si elle est enregistrée sur l'album.
        if (!Auth::canWrite()) {
            $data['albums'] = Collection::withoutMarket($data['albums']);
        }

        Response::json($data);
    }

    /**
     * Consommation cumulée de l'IA, séparée par catégorie : une reconnaissance
     * envoie une image par appel, une valorisation se contente de texte.
     */
    public static function usage(): never
    {
        Context::assertWrite();
        Response::json(Usage::summary());
    }

    /**
     * Recherche d'artistes pour la discographie. Aucune IA ici : seulement une
     * base publique, sans clé, appelée depuis le serveur.
     */
    public static function searchArtists(): never
    {
        $name = Request::query('name', '');
        $name = is_string($name) ? $name : '';
        if (Text::clean($name, 120) === null) {
            Response::error('Renseignez un nom d\'artiste.');
        }

        Response::json(Discography::search(MusicBrainz::create(), $name));
    }

    /** Discographie d'un artiste, réduite aux sorties éditées en vinyle. */
    public static function artistAlbums(string $artistId): never
    {
        $name = Request::query('name', '');

        Response::json(
            Discography::catalog(MusicBrainz::create(), $artistId, is_string($name) ? $name : ''),
        );
    }

    public static function createAlbum(): never
    {
        Context::assertWrite();
        $payload = Request::payload();
        if (Text::clean($payload['artist'] ?? null) === null && Text::clean($payload['album'] ?? null) === null) {
            Response::error('Renseignez au moins un artiste ou un titre.');
        }

        Response::json(['album' => Collection::insert($payload)], 201);
    }

    public static function patchAlbum(string $id): never
    {
        Context::assertWrite();
        $album = Collection::update($id, Request::payload());
        if ($album === null) {
            throw new NotFoundException('Album introuvable.');
        }

        Response::json(['album' => $album]);
    }

    /** Affecte un même propriétaire à plusieurs albums en une seule écriture. */
    public static function assignOwner(): never
    {
        Context::assertWrite();
        $payload = Request::payload();
        $ids = array_values(array_filter(
            array_map(static fn ($id): string => (string) $id, (array) ($payload['ids'] ?? [])),
            static fn (string $id): bool => $id !== '',
        ));

        if ($ids === []) {
            Response::error('Aucun vinyle sélectionné.');
        }

        $owner = array_key_exists('owner', $payload) ? Text::clean($payload['owner'], 60) : null;
        $updated = Collection::updateMany($ids, ['owner' => $owner]);

        Response::json(['albums' => $updated, 'counters' => self::counters()]);
    }

    /** Affecte un même type (33T ou 45T) à plusieurs albums en une seule écriture. */
    public static function assignSpeed(): never
    {
        Context::assertWrite();
        $payload = Request::payload();
        $ids = array_values(array_filter(
            array_map(static fn ($id): string => (string) $id, (array) ($payload['ids'] ?? [])),
            static fn (string $id): bool => $id !== '',
        ));

        if ($ids === []) {
            Response::error('Aucun vinyle sélectionné.');
        }

        $speed = Collection::normalizeSpeed($payload['speed'] ?? null);
        if ($speed === null) {
            Response::error('Type invalide : choisissez 33T ou 45T.');
        }

        $updated = Collection::updateMany($ids, ['speed' => $speed]);

        Response::json(['albums' => $updated, 'counters' => self::counters()]);
    }

    /**
     * Valorisation volontaire : bornes basses et hautes seules, la moyenne est
     * calculée côté application.
     *
     * Deux portées distinctes :
     * - `selection` (défaut) : uniquement les identifiants fournis, en sautant
     *   par défaut les vinyles déjà valorisés ;
     * - `collection` : toute la collection, quels que soient les filtres et la
     *   sélection en cours, y compris les vinyles déjà valorisés. Les nouvelles
     *   bornes remplacent les anciennes ; un vinyle dont l'estimation échoue
     *   conserve la sienne.
     */
    public static function valueAlbums(): never
    {
        Context::assertWrite();
        self::requireAi(Quota::VALUATION);
        $payload = Request::payload();
        $collectionScope = (string) ($payload['scope'] ?? 'selection') === 'collection';
        $ids = array_values(array_filter(
            array_map(static fn ($id): string => (string) $id, (array) ($payload['ids'] ?? [])),
            static fn (string $id): bool => $id !== '',
        ));

        if (!$collectionScope && $ids === []) {
            Response::error('Aucun vinyle sélectionné.');
        }

        $skipValued = !$collectionScope && (bool) ($payload['skip_valued'] ?? true);
        $requested = [];
        $ignored = [];
        $wanted = $collectionScope ? null : array_fill_keys($ids, true);

        foreach (Collection::albums() as $album) {
            $id = (string) ($album['id'] ?? '');
            if ($wanted !== null && !isset($wanted[$id])) {
                continue;
            }
            $artist = Text::clean($album['artist'] ?? null);
            $title = Text::clean($album['album'] ?? null);
            if ($artist === null || $title === null) {
                $ignored[] = $id;
                continue;
            }
            if ($skipValued && ($album['market']['value_eur'] ?? null) !== null) {
                $ignored[] = $id;
                continue;
            }
            $requested[] = ['id' => $id, 'artist' => $artist, 'album' => $title];
        }

        $scope = $collectionScope ? 'collection' : 'selection';

        // Une revalorisation porte sur toute la collection : le client la découpe
        // en tranches pour rester sous les limites d'exécution de PHP.
        $offset = max(0, (int) ($payload['offset'] ?? 0));
        $limit = max(0, (int) ($payload['limit'] ?? 0));
        if ($collectionScope) {
            $limit = min(60, $limit);
        }
        [$requested, $remaining] = Valuation::page($requested, $collectionScope ? $offset : 0, $collectionScope ? $limit : 0);

        if ($requested === []) {
            Response::json([
                'albums' => [],
                'metrics' => null,
                'requested' => 0,
                'ignored' => $ignored,
                'scope' => $scope,
                'remaining' => $remaining,
                'counters' => self::counters(),
            ]);
        }

        // Une requête peut couvrir plusieurs lots d'API : le quota se compte en albums traités.
        $user = Auth::user();
        $reservation = $user === null ? null : Quota::reserve($user, Quota::VALUATION, count($requested));

        try {
            $valuation = Valuation::estimate($requested, null, $reservation);
        } catch (\Throwable $error) {
            if ($reservation !== null) {
                Quota::release($reservation);
            }
            throw $error;
        }

        // Sauvegarde immédiate : un import interrompu ne perd rien.
        $albums = $valuation['patches'] === [] ? [] : Collection::updateEach($valuation['patches']);

        $byId = array_fill_keys($valuation['priced'], true);
        foreach ($requested as $item) {
            if (!isset($byId[$item['id']])) {
                $ignored[] = $item['id'];
            }
        }

        Response::json([
            'albums' => $albums,
            'metrics' => $valuation['metrics'],
            'requested' => count($requested),
            'ignored' => $ignored,
            'scope' => $scope,
            'remaining' => $remaining,
            'counters' => self::counters(),
        ]);
    }

    public static function deleteAlbum(string $id): never

    {
        Context::assertWrite();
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
        Context::assertWrite();
        self::requireAi();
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
        Context::assertWrite();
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
        Context::assertWrite();
        self::requireAi();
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
        Context::assertWrite();
        Response::json(['import' => Import::close($id)]);
    }

    public static function exportCsv(): never
    {
        Context::assertWrite();
        Export::csv();
    }

    public static function exportJson(): never
    {
        Context::assertWrite();
        Export::json();
    }

    /** Archive ZIP de la collection, des réglages et des photographies. */
    public static function backup(): never
    {
        Context::assertWrite();
        $originals = (string) Request::query('originals', '1');
        Export::backup($originals !== '0');
    }

    /** Les fonctionnalités IA peuvent être coupées pour un compte ou une catégorie. */
    public static function requireAi(string $category = Quota::RECOGNITION): void
    {
        Context::assertWrite();
        $user = Auth::user();
        if ($user === null) {
            Response::error('Authentification requise.', 401);
        }
        Quota::assertAi($user, $category);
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
