<?php

declare(strict_types=1);

namespace Vinyle;

/**
 * Collection de vinyles (var/data/collection.json).
 *
 * La collection entière est chargée côté navigateur : le serveur ne sert donc
 * que pour les écritures (ajout, correction, suppression) et l'export.
 * Les pochettes sont référencées par leur nom de fichier dans var/media.
 */
final class Collection
{
    public const PENDING = 'pending';
    public const VALIDATED = 'validated';
    public const DEFAULT_SPEED = '33T';
    /** @var list<string> */
    public const SPEEDS = ['33T', '45T'];

    /** @return array{version: int, updated_at: ?string, albums: list<array<string, mixed>>} */
    public static function read(): array
    {
        $data = Store::collection()->read();
        $albums = is_array($data['albums'] ?? null) ? $data['albums'] : [];

        return [
            'version' => (int) ($data['version'] ?? 1),
            'updated_at' => is_string($data['updated_at'] ?? null) ? $data['updated_at'] : null,
            'albums' => array_values(array_filter($albums, 'is_array')),
        ];
    }

    /**
     * Retire les estimations de valeur : elles ne sont communiquées qu'au
     * gestionnaire de la collection, jamais à un lecteur.
     *
     * @param list<array<string, mixed>> $albums
     * @return list<array<string, mixed>>
     */
    public static function withoutMarket(array $albums): array
    {
        return array_map(static function (array $album): array {
            unset($album['market']);

            return $album;
        }, $albums);
    }

    /** @return list<array<string, mixed>> */
    public static function albums(): array
    {
        return self::read()['albums'];
    }

    /** @return array<string, mixed>|null */
    public static function find(string $id): ?array
    {
        foreach (self::albums() as $album) {
            if (($album['id'] ?? null) === $id) {
                return $album;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $input */
    public static function insert(array $input): array
    {
        $album = self::build($input);

        Store::collection()->mutate(static function (array $data) use ($album): array {
            $albums = is_array($data['albums'] ?? null) ? $data['albums'] : [];
            $albums[] = $album;
            $data['albums'] = array_values($albums);
            $data['version'] = (int) ($data['version'] ?? 1);
            $data['updated_at'] = Text::nowIso();

            return $data;
        });

        return $album;
    }

    /**
     * Applique une correction manuelle. Les champs absents sont conservés.
     *
     * @param array<string, mixed> $patch
     * @return array<string, mixed>|null
     */
    public static function update(string $id, array $patch): ?array
    {
        $updated = null;

        Store::collection()->mutate(static function (array $data) use ($id, $patch, &$updated): array {
            foreach ((array) ($data['albums'] ?? []) as $index => $album) {
                if (!is_array($album) || ($album['id'] ?? null) !== $id) {
                    continue;
                }
                $updated = self::applyPatch($album, $patch);
                $data['albums'][$index] = $updated;
            }
            if ($updated !== null) {
                $data['updated_at'] = Text::nowIso();
            }

            return $data;
        });

        return $updated;
    }

    /**
     * Applique le même correctif à plusieurs albums en une seule écriture.
     *
     * @param list<string> $ids
     * @param array<string, mixed> $patch
     * @return list<array<string, mixed>> albums effectivement modifiés
     */
    public static function updateMany(array $ids, array $patch): array
    {
        $targets = array_fill_keys(array_map('strval', $ids), true);
        $updated = [];

        if ($targets === []) {
            return [];
        }

        Store::collection()->mutate(static function (array $data) use ($targets, $patch, &$updated): array {
            foreach ((array) ($data['albums'] ?? []) as $index => $album) {
                if (!is_array($album) || !isset($targets[(string) ($album['id'] ?? '')])) {
                    continue;
                }
                $next = self::applyPatch($album, $patch);
                $data['albums'][$index] = $next;
                $updated[] = $next;
            }
            if ($updated !== []) {
                $data['updated_at'] = Text::nowIso();
            }

            return $data;
        });

        return $updated;
    }

    /**
     * Applique un correctif distinct par album en une seule écriture.
     *
     * @param array<string, array<string, mixed>> $patches identifiant => correctif
     * @return list<array<string, mixed>> albums effectivement modifiés
     */
    public static function updateEach(array $patches): array
    {
        $updated = [];

        if ($patches === []) {
            return [];
        }

        Store::collection()->mutate(static function (array $data) use ($patches, &$updated): array {
            foreach ((array) ($data['albums'] ?? []) as $index => $album) {
                if (!is_array($album)) {
                    continue;
                }
                $id = (string) ($album['id'] ?? '');
                if ($id === '' || !isset($patches[$id])) {
                    continue;
                }
                $next = self::applyPatch($album, $patches[$id]);
                $data['albums'][$index] = $next;
                $updated[] = $next;
            }
            if ($updated !== []) {
                $data['updated_at'] = Text::nowIso();
            }

            return $data;
        });

        return $updated;
    }

    /** @return array<string, mixed>|null album supprimé */
    public static function remove(string $id): ?array
    {

        $removed = null;

        Store::collection()->mutate(static function (array $data) use ($id, &$removed): array {
            $kept = [];
            foreach ((array) ($data['albums'] ?? []) as $album) {
                if (is_array($album) && ($album['id'] ?? null) === $id) {
                    $removed = $album;
                    continue;
                }
                $kept[] = $album;
            }
            if ($removed !== null) {
                $data['albums'] = array_values($kept);
                $data['updated_at'] = Text::nowIso();
            }

            return $data;
        });

        return $removed;
    }

    /**
     * Construit un enregistrement complet à partir d'un résultat de
     * reconnaissance ou d'une saisie manuelle.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function build(array $input): array
    {
        $artist = Text::clean($input['artist'] ?? null);
        $title = Text::clean($input['album'] ?? $input['title'] ?? null);

        return [
            'id' => is_string($input['id'] ?? null) ? $input['id'] : Text::uuid(),
            'artist' => $artist,
            'album' => $title,
            'year' => self::cleanYear($input['year'] ?? null),
            'speed' => self::normalizeSpeed($input['speed'] ?? null) ?? self::DEFAULT_SPEED,
            'genres' => self::cleanList($input['genres'] ?? []),
            'styles' => self::cleanList($input['styles'] ?? []),
            'media' => [
                'original' => self::fileName($input['media']['original'] ?? null),
                'cover' => self::fileName($input['media']['cover'] ?? null),
                'thumb' => self::fileName($input['media']['thumb'] ?? null),
            ],
            'musicbrainz_id' => Text::clean($input['musicbrainz_id'] ?? null, 64),
            'discogs_id' => Text::clean($input['discogs_id'] ?? null, 64),
            'added_at' => is_string($input['added_at'] ?? null) ? $input['added_at'] : Text::nowIso(),
            'updated_at' => Text::nowIso(),
            'status' => in_array($input['status'] ?? null, [self::PENDING, self::VALIDATED], true)
                ? $input['status']
                : self::PENDING,
            'category' => Text::clean($input['category'] ?? null, 60),
            'owner' => Text::clean($input['owner'] ?? null, 60),
            'comment' => Text::clean($input['comment'] ?? null, 1000),
            'search' => Text::normalize((string) $artist) . ' ' . Text::normalize((string) $title),
            'fingerprint' => Text::fingerprint($artist, $title),
            // Valorisation indicative : la moyenne est toujours recalculée ici.
            'market' => self::cleanMarket($input['market'] ?? null),
            'analysis' => self::cleanAnalysis($input['analysis'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $album
     * @param array<string, mixed> $patch
     * @return array<string, mixed>
     */
    private static function applyPatch(array $album, array $patch): array
    {
        foreach (['artist', 'album', 'category', 'owner', 'comment', 'musicbrainz_id', 'discogs_id'] as $key) {
            if (array_key_exists($key, $patch)) {
                $limit = match ($key) {
                    'comment' => 1000,
                    'category', 'owner' => 60,
                    default => 200,
                };
                $album[$key] = Text::clean($patch[$key], $limit);
            }
        }

        if (array_key_exists('year', $patch)) {
            $album['year'] = self::cleanYear($patch['year']);
        }
        if (array_key_exists('speed', $patch)) {
            $album['speed'] = self::normalizeSpeed($patch['speed'])
                ?? self::normalizeSpeed($album['speed'] ?? null)
                ?? self::DEFAULT_SPEED;
        }
        if (array_key_exists('genres', $patch)) {
            $album['genres'] = self::cleanList($patch['genres']);
        }
        if (array_key_exists('styles', $patch)) {
            $album['styles'] = self::cleanList($patch['styles']);
        }
        if (array_key_exists('status', $patch) && in_array($patch['status'], [self::PENDING, self::VALIDATED], true)) {
            $album['status'] = $patch['status'];
        }
        if (array_key_exists('analysis', $patch)) {
            $album['analysis'] = self::cleanAnalysis($patch['analysis']);
        }
        if (array_key_exists('market', $patch)) {
            $album['market'] = self::cleanMarket($patch['market']);
        }

        $album['search'] = Text::normalize((string) ($album['artist'] ?? '')) . ' ' . Text::normalize((string) ($album['album'] ?? ''));
        $album['fingerprint'] = Text::fingerprint($album['artist'] ?? null, $album['album'] ?? null);
        $album['updated_at'] = Text::nowIso();

        return $album;
    }

    /**
     * Valorisation indicative : basse, haute, moyenne recalculée côté serveur.
     *
     * @return array{low_eur: ?float, high_eur: ?float, value_eur: ?float, currency: string, checked_at: ?string, source: ?string}
     */
    private static function cleanMarket(mixed $market): array
    {
        $data = is_array($market) ? $market : [];

        $low = self::money($data['low_eur'] ?? null);
        $high = self::money($data['high_eur'] ?? null);

        if ($low !== null && $high !== null && $low > $high) {
            [$low, $high] = [$high, $low];
        }

        // La moyenne n'est jamais acceptée telle quelle : elle est recalculée.
        $average = $low !== null && $high !== null
            ? round(($low + $high) / 2, 2)
            : self::money($data['value_eur'] ?? null);

        return [
            'low_eur' => $low,
            'high_eur' => $high,
            'value_eur' => $average,
            'currency' => 'EUR',
            'checked_at' => Text::clean($data['checked_at'] ?? null, 32),
            'source' => Text::clean($data['source'] ?? null, 80),
        ];
    }

    private static function money(mixed $value): ?float
    {
        if (!is_numeric($value)) {
            return null;
        }
        $amount = round((float) $value, 2);

        return $amount > 0.0 && $amount <= 100_000.0 ? $amount : null;
    }

    /** @return list<string> */
    private static function cleanList(mixed $value): array
    {
        if (is_string($value)) {
            $value = preg_split('/[,;]/', $value) ?: [];
        }
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            $clean = Text::clean(is_string($item) ? $item : null, 60);
            if ($clean !== null) {
                $out[$clean] = true;
            }
        }

        return array_keys($out);
    }

    public static function normalizeSpeed(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        if (preg_match('/^\s*(33|45)\s*t?\s*$/i', (string) $value, $match) !== 1) {
            return null;
        }

        return $match[1] . 'T';
    }

    private static function cleanYear(mixed $value): ?int
    {
        if (!is_numeric($value)) {
            return null;
        }
        $year = (int) $value;

        return $year < 1900 || $year > (int) date('Y') + 1 ? null : $year;
    }

    private static function fileName(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $name = basename($value);

        return preg_match('/^[A-Za-z0-9._-]+$/', $name) === 1 ? $name : null;
    }

    /**
     * Métriques de reconnaissance conservées pour le diagnostic.
     *
     * @return array<string, mixed>|null
     */
    private static function cleanAnalysis(mixed $analysis): ?array
    {
        if (!is_array($analysis)) {
            return null;
        }

        return [
            'provider' => $analysis['provider'] ?? null,
            'model' => $analysis['model'] ?? null,
            'resolution' => $analysis['resolution'] ?? null,
            'detail' => $analysis['detail'] ?? null,
            'latency_ms' => (int) ($analysis['latency_ms'] ?? 0),
            'total_ms' => (int) ($analysis['total_ms'] ?? 0),
            'sent_bytes' => (int) ($analysis['sent_bytes'] ?? 0),
            'sent_width' => (int) ($analysis['sent_width'] ?? 0),
            'sent_height' => (int) ($analysis['sent_height'] ?? 0),
            'prompt_tokens' => (int) ($analysis['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($analysis['completion_tokens'] ?? 0),
            'cache_hit_tokens' => (int) ($analysis['cache_hit_tokens'] ?? 0),
            'image_tokens_est' => (int) ($analysis['image_tokens_est'] ?? 0),
            'cost_usd' => (float) ($analysis['cost_usd'] ?? 0),
            'rate' => $analysis['rate'] ?? null,
            'confidence' => is_numeric($analysis['confidence'] ?? null) ? (float) $analysis['confidence'] : null,
            'notes' => $analysis['notes'] ?? null,
            'is_cover' => is_bool($analysis['is_cover'] ?? null) ? $analysis['is_cover'] : null,
            'raw_json' => $analysis['raw_json'] ?? null,
            'created_at' => $analysis['created_at'] ?? null,
        ];
    }
}
