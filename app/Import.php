<?php

declare(strict_types=1);

namespace Vinyle;

/**
 * Import en plusieurs requêtes.
 *
 * Chaque import possède son fichier de suivi (var/data/imports/<id>.json) :
 * une requête n'envoie qu'une photo et n'analyse qu'un album, ce qui reste
 * compatible avec les limites d'exécution d'un hébergement mutualisé.
 * Un import interrompu reprend là où il s'est arrêté, sans refaire les
 * reconnaissances déjà réussies.
 */
final class Import
{
    private const MAX_ATTEMPTS = 2;

    public static function create(): array
    {
        $state = [
            'id' => Text::uuid(),
            'created_at' => Text::nowIso(),
            'updated_at' => Text::nowIso(),
            'closed' => false,
            'items' => [],
        ];

        Store::import($state['id'])->write($state);

        return $state;
    }

    /**
     * Enregistre une photo et crée l'album correspondant à l'état « à valider ».
     *
     * @param array{tmp_name?: string, error?: int, size?: int, name?: string} $file
     * @return array{album: array<string, mixed>, duplicate: ?array<string, mixed>, item: array<string, mixed>}
     */
    public static function add(string $importId, array $file): array
    {
        $state = self::require($importId);

        $user = Auth::user();
        if ($user !== null) {
            // Photo d'origine, pochette et miniature : environ deux fois le fichier reçu.
            Quota::assertStorage($user, (int) ($file['size'] ?? 0) * 2);
        }

        $media = Media::save($file);
        $album = Collection::insert([
            'media' => ['original' => $media['original'], 'cover' => $media['cover'], 'thumb' => $media['thumb']],
            'status' => Collection::PENDING,
        ]);

        $item = [
            'album_id' => $album['id'],
            'status' => 'pending',
            'attempts' => 0,
            'error' => null,
            'duplicate_of' => null,
            'added_at' => Text::nowIso(),
        ];

        $state['items'][] = $item;
        $state['updated_at'] = Text::nowIso();
        Store::import($importId)->write($state);

        return ['album' => $album, 'duplicate' => null, 'item' => $item];
    }

    /** @return array<string, mixed> */
    public static function state(string $importId): array
    {
        return self::summary(self::require($importId));
    }

    /** @return list<array<string, mixed>> */
    public static function open(): array
    {
        $directory = Context::path('imports');
        $out = [];
        foreach (glob($directory . '/*.json') ?: [] as $path) {
            $data = Store::import(basename($path, '.json'))->read();
            if (!is_array($data) || !isset($data['id'])) {
                continue;
            }
            $summary = self::summary($data);
            if (($summary['progress']['remaining'] ?? 0) > 0) {
                $out[] = $summary;
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) $b['updated_at'], (string) $a['updated_at']));

        return $out;
    }

    public static function close(string $importId): array
    {
        $state = self::require($importId);
        $state['closed'] = true;
        $state['updated_at'] = Text::nowIso();
        Store::import($importId)->write($state);

        return self::summary($state);
    }

    /**
     * Traite la photo suivante non encore identifiée.
     *
     * @return array{idle: bool, album: ?array<string, mixed>, item: ?array<string, mixed>, progress: array<string, int>}
     */
    public static function next(string $importId, ?string $resolution = null): array
    {
        $state = self::require($importId);
        $index = self::nextIndex($state);

        if ($index === null) {
            return ['idle' => true, 'album' => null, 'item' => null, 'progress' => self::counters($state)];
        }

        $item = $state['items'][$index];
        $album = Collection::find((string) $item['album_id']);
        if ($album === null) {
            $state['items'][$index]['status'] = 'error';
            $state['items'][$index]['error'] = 'Album introuvable.';
            Store::import($importId)->write($state);

            return ['idle' => false, 'album' => null, 'item' => $state['items'][$index], 'progress' => self::counters($state)];
        }

        $state['items'][$index]['status'] = 'analyzing';
        $state['items'][$index]['attempts'] = (int) $state['items'][$index]['attempts'] + 1;
        Store::import($importId)->write($state);

        $reservation = null;
        try {
            $original = Media::path('originals', (string) ($album['media']['original'] ?? ''));
            if ($original === null) {
                throw new \RuntimeException('Photo d\'origine manquante.');
            }

            $user = Auth::user();
            if ($user !== null) {
                $reservation = Quota::reserve($user, Quota::RECOGNITION);
            }

            $analysis = Recognition::analyze($original, $resolution, null, $reservation);
            $patch = [
                'artist' => $analysis['artist'],
                'album' => $analysis['album'],
                'year' => $analysis['year'],
                'analysis' => $analysis,
            ];
            $updated = Collection::update((string) $album['id'], $patch);

            $state = self::require($importId);
            $state['items'][$index]['status'] = 'done';
            $state['items'][$index]['error'] = null;
            $state['items'][$index]['duplicate_of'] = self::findDuplicate($updated ?? $album);
            $state['updated_at'] = Text::nowIso();
            Store::import($importId)->write($state);

            return [
                'idle' => false,
                'album' => $updated ?? $album,
                'item' => $state['items'][$index],
                'progress' => self::counters($state),
            ];
        } catch (QuotaExceeded $error) {
            $state = self::require($importId);
            $state['items'][$index]['attempts'] = max(0, (int) $state['items'][$index]['attempts'] - 1);
            $state['items'][$index]['status'] = 'pending';
            $state['items'][$index]['error'] = null;
            $state['updated_at'] = Text::nowIso();
            Store::import($importId)->write($state);

            throw $error;
        } catch (\Throwable $error) {
            if ($reservation !== null) {
                Quota::release($reservation);
            }
            Log::warn('Reconnaissance impossible', ['album' => $album['id'], 'error' => $error->getMessage()]);

            $state = self::require($importId);
            $attempts = (int) $state['items'][$index]['attempts'];
            $state['items'][$index]['status'] = $attempts >= self::MAX_ATTEMPTS ? 'error' : 'pending';
            $state['items'][$index]['error'] = $error->getMessage();
            $state['updated_at'] = Text::nowIso();
            Store::import($importId)->write($state);

            return ['idle' => false, 'album' => $album, 'item' => $state['items'][$index], 'progress' => self::counters($state)];
        }
    }

    /** Renseigne a posteriori les doublons détectés (après correction manuelle). */
    public static function refreshDuplicates(string $importId): array
    {
        $state = self::require($importId);
        foreach ($state['items'] as $index => $item) {
            $album = Collection::find((string) $item['album_id']);
            if ($album === null) {
                continue;
            }
            $state['items'][$index]['duplicate_of'] = self::findDuplicate($album);
        }
        $state['updated_at'] = Text::nowIso();
        Store::import($importId)->write($state);

        return self::summary($state);
    }

    /**
     * Recherche un album déjà présent avec le même artiste et le même titre
     * (comparaison insensible aux accents, à la casse et aux suffixes).
     *
     * @param array<string, mixed> $album
     * @return array{id: string, artist: string, album: string}|null
     */
    public static function findDuplicate(array $album): ?array
    {
        $fingerprint = (string) ($album['fingerprint'] ?? '');
        if ($fingerprint === '|' || trim($fingerprint, '|') === '') {
            return null;
        }

        $matches = [];
        foreach (Collection::albums() as $other) {
            if (($other['id'] ?? '') === ($album['id'] ?? '')) {
                continue;
            }
            if (($other['fingerprint'] ?? '') !== $fingerprint) {
                continue;
            }
            $matches[] = [
                'id' => (string) $other['id'],
                'artist' => (string) ($other['artist'] ?? ''),
                'album' => (string) ($other['album'] ?? ''),
            ];
        }

        return $matches[0] ?? null;
    }

    /** @return array<string, mixed> */
    private static function require(string $importId): array
    {
        if (!preg_match('/^[a-f0-9-]{36}$/', $importId)) {
            throw new NotFoundException('Import inconnu.');
        }
        $data = Store::import($importId)->read();
        if (!is_array($data) || !isset($data['id']) || !is_array($data['items'] ?? null)) {
            throw new NotFoundException('Import inconnu.');
        }

        return $data;
    }

    /** @param array<string, mixed> $state */
    private static function nextIndex(array $state): ?int
    {
        foreach ($state['items'] as $index => $item) {
            $status = $item['status'] ?? 'pending';
            if ($status === 'pending' || $status === 'analyzing') {
                return (int) $index;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $state
     * @return array<string, int>
     */
    private static function counters(array $state): array
    {
        $counters = ['total' => 0, 'done' => 0, 'pending' => 0, 'error' => 0, 'remaining' => 0];
        foreach ((array) $state['items'] as $item) {
            $counters['total']++;
            $status = $item['status'] ?? 'pending';
            if ($status === 'done') {
                $counters['done']++;
            } elseif ($status === 'error') {
                $counters['error']++;
            } else {
                $counters['pending']++;
                $counters['remaining']++;
            }
        }

        return $counters;
    }

    /**
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function summary(array $state): array
    {
        $items = [];
        foreach ((array) $state['items'] as $item) {
            $album = Collection::find((string) ($item['album_id'] ?? ''));
            $items[] = [
                'album_id' => (string) ($item['album_id'] ?? ''),
                'status' => (string) ($item['status'] ?? 'pending'),
                'error' => $item['error'] ?? null,
                'duplicate_of' => $item['duplicate_of'] ?? null,
                'album' => $album,
            ];
        }

        return [
            'id' => (string) $state['id'],
            'created_at' => $state['created_at'] ?? null,
            'updated_at' => $state['updated_at'] ?? null,
            'closed' => (bool) ($state['closed'] ?? false),
            'progress' => self::counters($state),
            'items' => $items,
        ];
    }
}
