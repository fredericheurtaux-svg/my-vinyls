<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;

/**
 * Fournisseur de discographie : MusicBrainz.
 *
 * Choisi comme source principale parce qu'il est gratuit, sans clé, exhaustif
 * et qu'il gère l'homonymie via un score de pertinence. Limites assumées :
 * une requête par seconde, réponses parfois lentes (503) et genres souvent
 * absents. Aucune clé n'est donc nécessaire ni exposée.
 */
final class MusicBrainz implements DiscographySource
{
    /** Formats vinyle reconnus par l'index de recherche de MusicBrainz. */
    private const VINYL_FORMATS = '(format:"12\\" Vinyl" OR format:"10\\" Vinyl" OR format:"7\\" Vinyl" OR format:Vinyl)';

    private const PAGE = 100;

    /** Plafond volontaire : 3 pages suffisent pour une collection personnelle. */
    private const MAX_PAGES = 3;

    private static float $lastCall = 0.0;

    public function __construct(
        private string $baseUrl,
        private string $userAgent,
        private int $timeoutMs,
        private int $minIntervalMs,
        private Cache $cache,
    ) {
    }

    public static function create(?Cache $cache = null): self
    {
        return new self(
            rtrim((string) Config::get('musicbrainz.base_url', 'https://musicbrainz.org/ws/2'), '/'),
            (string) Config::get('musicbrainz.user_agent', 'MesVinyles/1.0 ( https://example.org )'),
            (int) Config::get('musicbrainz.timeout_ms', 15_000),
            (int) Config::get('musicbrainz.min_interval_ms', 1_100),
            $cache ?? Cache::discography(),
        );
    }

    public function searchArtists(string $name): array
    {
        $name = Text::clean($name, 120);
        if ($name === null) {
            return [];
        }

        $key = 'artists:' . Text::normalize($name);
        $cached = $this->cache->get($key);
        if (is_array($cached) && is_array($cached['artists'] ?? null)) {
            /** @var list<array{id: string, name: string, sort_name: string, type: string, country: string, disambiguation: string, score: int}> */
            return $cached['artists'];
        }

        $data = $this->fetch('/artist', [
            'query' => $name,
            'limit' => 10,
            'fmt' => 'json',
        ]);

        $artists = [];
        foreach ((array) ($data['artists'] ?? []) as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null)) {
                continue;
            }
            $artists[] = [
                'id' => (string) $row['id'],
                'name' => (string) ($row['name'] ?? ''),
                'sort_name' => (string) ($row['sort-name'] ?? ''),
                'type' => (string) ($row['type'] ?? ''),
                'country' => (string) ($row['country'] ?? ''),
                'disambiguation' => (string) ($row['disambiguation'] ?? ''),
                'score' => (int) ($row['score'] ?? 0),
            ];
        }

        $this->cache->put($key, ['artists' => $artists]);

        return $artists;
    }

    public function discography(string $artistId): array
    {
        $artistId = trim($artistId);
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $artistId) !== 1) {
            throw new RuntimeException('Identifiant MusicBrainz invalide.');
        }

        $key = 'discography:' . $artistId;
        $cached = $this->cache->get($key);
        if (is_array($cached) && is_array($cached['groups'] ?? null)) {
            /** @var array{groups: list<array<string, mixed>>, vinyl: list<string>, vinyl_complete: bool, partial: bool} */
            return [
                'groups' => $cached['groups'],
                'vinyl' => array_values((array) ($cached['vinyl'] ?? [])),
                'vinyl_complete' => (bool) ($cached['vinyl_complete'] ?? false),
                'partial' => (bool) ($cached['partial'] ?? false),
            ];
        }

        $listing = $this->releaseGroups($artistId);
        $groups = $listing['groups'];

        // La détection vinyle est un bonus : un échec ne doit pas priver
        // l'utilisateur de toute la discographie.
        try {
            $vinyl = $this->vinylGroups($artistId);
        } catch (DiscographyError) {
            $vinyl = ['ids' => [], 'complete' => false];
        }

        $result = [
            'groups' => $groups,
            'vinyl' => $vinyl['ids'],
            'vinyl_complete' => $vinyl['complete'],
            'partial' => !$listing['complete'],
        ];
        $this->cache->put($key, $result);

        return $result;
    }

    /**
     * Groupes de sorties (albums, EP, singles…) avec genres, tags et artistes.
     *
     * @return array{groups: list<array<string, mixed>>, complete: bool}
     */
    private function releaseGroups(string $artistId): array
    {
        $groups = [];
        $offset = 0;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            try {
                $data = $this->fetch('/release-group', [
                    'artist' => $artistId,
                    'inc' => 'genres+tags+artist-credits',
                    'limit' => self::PAGE,
                    'offset' => $offset,
                    'fmt' => 'json',
                ]);
            } catch (DiscographyError $error) {
                // Une page suivante en échec ne doit pas annuler les pages
                // déjà obtenues : on renvoie une discographie partielle.
                if ($groups !== [] && $error->reason() === 'busy') {
                    return ['groups' => $groups, 'complete' => false];
                }

                throw $error;
            }

            $rows = (array) ($data['release-groups'] ?? []);
            foreach ($rows as $row) {
                if (is_array($row) && is_string($row['id'] ?? null)) {
                    $groups[] = $row;
                }
            }
            $offset += self::PAGE;
            if ($rows === [] || $offset >= (int) ($data['release-group-count'] ?? 0)) {
                return ['groups' => $groups, 'complete' => true];
            }
        }

        return ['groups' => $groups, 'complete' => false];
    }

    /**
     * Groupes de sorties ayant au moins une édition vinyle.
     *
     * Le filtre `format:Vinyl` de MusicBrainz est incomplet ; on demande donc
     * explicitement les trois diamètres, puis on lit les formats renvoyés.
     *
     * @return array{ids: list<string>, complete: bool}
     */
    private function vinylGroups(string $artistId): array
    {
        $ids = [];
        $offset = 0;
        $total = 0;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $data = $this->fetch('/release', [
                'query' => 'arid:' . $artistId . ' AND ' . self::VINYL_FORMATS,
                'limit' => self::PAGE,
                'offset' => $offset,
                'fmt' => 'json',
            ]);
            if ($page === 0) {
                $total = (int) ($data['count'] ?? 0);
            }
            $rows = (array) ($data['releases'] ?? []);
            foreach ($rows as $row) {
                $group = is_array($row) ? ($row['release-group']['id'] ?? null) : null;
                if (is_string($group) && $group !== '') {
                    $ids[$group] = true;
                }
            }
            $offset += self::PAGE;
            if ($rows === [] || $offset >= $total) {
                break;
            }
        }

        return ['ids' => array_keys($ids), 'complete' => $total <= self::MAX_PAGES * self::PAGE];
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function fetch(string $path, array $query): array
    {
        $url = $this->baseUrl . $path . '?' . http_build_query($query);
        $response = $this->send($url);

        // MusicBrainz renvoie fréquemment 503 « currently busy » de façon
        // erratique : trois reprises espacées avant d'abandonner.
        for ($attempt = 1; $attempt <= 3 && $response['status'] === 503; $attempt++) {
            usleep($attempt * 1_500_000);
            $response = $this->send($url);
        }

        if ($response['status'] === 404) {
            throw new DiscographyError('Artiste introuvable dans MusicBrainz.', 404, 'not_found');
        }
        if ($response['status'] !== 200) {
            throw new DiscographyError(
                sprintf('MusicBrainz a répondu %d. Réessayez dans quelques instants.', $response['status']),
                $response['status'],
                $response['status'] === 503 ? 'busy' : 'musicbrainz_error',
            );
        }

        $data = json_decode($response['body'], true);
        if (!is_array($data)) {
            throw new DiscographyError('Réponse MusicBrainz illisible.', null, 'bad_response');
        }

        return $data;
    }

    /** @return array{status: int, body: string} */
    private function send(string $url): array
    {
        $this->throttle();

        return Http::get($url, ['User-Agent' => $this->userAgent], $this->timeoutMs);
    }

    /** Respecte le quota public : une requête par seconde. */
    private function throttle(): void
    {
        $minimum = $this->minIntervalMs / 1000;
        if (self::$lastCall > 0.0) {
            $elapsed = microtime(true) - self::$lastCall;
            if ($elapsed < $minimum) {
                usleep((int) round(($minimum - $elapsed) * 1_000_000));
            }
        }
        self::$lastCall = microtime(true);
    }
}
