<?php

declare(strict_types=1);

namespace Vinyle;

/**
 * Logique métier de la discographie : choix de l'artiste, dédoublonnage des
 * rééditions, fusion des genres et styles, tri chronologique.
 *
 * Aucune dépendance à un fournisseur précis : la source est injectée, ce qui
 * permet de passer de MusicBrainz à Discogs sans toucher à ce code.
 */
final class Discography
{
    /** Types de sorties ignorés : un 45 tours n'aide pas à corriger un album. */
    private const SKIP_PRIMARY = ['single' => true, 'broadcast' => true, 'other' => true];

    /** Types secondaires conservés même si le type principal est inattendu. */
    private const KEEP_SECONDARY = ['album', 'live', 'compilation', 'remix', 'mixtape', 'soundtrack', 'demo'];

    /**
     * Priorité des types principaux lors du dédoublonnage : à titre identique,
     * un album prime sur un EP ou une compilation, ce qui évite de retenir la
     * date d'un dérivé (ex. « The Bends » EP avant l'album).
     */
    private const TYPE_RANK = [
        'album' => 0,
        'compilation' => 1,
        'live' => 2,
        'ep' => 3,
        'single' => 4,
        'mixtape' => 5,
        'remix' => 6,
        'soundtrack' => 7,
        'demo' => 8,
    ];

    private const MIN_SCORE = 60;

    private const MAX_ARTISTS = 8;

    private const MAX_ALBUMS = 300;

    /**
     * Artistes candidats, du plus probable au moins probable.
     *
     * @return array{query: string, artists: list<array<string, mixed>>, best: string|null}
     */
    public static function search(DiscographySource $source, string $name): array
    {
        $query = Text::clean($name, 120) ?? '';
        if ($query === '') {
            return ['query' => '', 'artists' => [], 'best' => null];
        }

        $artists = [];
        foreach ($source->searchArtists($query) as $artist) {
            if ((int) ($artist['score'] ?? 0) < self::MIN_SCORE) {
                continue;
            }
            $artists[] = $artist;
        }

        usort($artists, static fn (array $a, array $b): int => (int) $b['score'] <=> (int) $a['score']);
        $artists = array_slice($artists, 0, self::MAX_ARTISTS);

        // Un seul candidat crédible : on enchaîne sans faire choisir l'utilisateur.
        $best = null;
        if (count($artists) === 1) {
            $best = (string) $artists[0]['id'];
        } elseif (count($artists) > 1
            && (int) $artists[0]['score'] >= 95
            && (int) $artists[1]['score'] < 90
        ) {
            $best = (string) $artists[0]['id'];
        }

        return ['query' => $query, 'artists' => $artists, 'best' => $best];
    }

    /**
     * Discographie normalisée d'un artiste.
     *
     * @return array{
     *     source: string,
     *     artist: array{id: string, name: string},
     *     albums: list<array<string, mixed>>,
     *     vinyl_complete: bool,
     *     partial: bool
     * }
     */
    public static function catalog(DiscographySource $source, string $artistId, string $fallbackName = ''): array
    {
        $raw = $source->discography($artistId);
        $vinylIds = [];
        foreach ((array) ($raw['vinyl'] ?? []) as $id) {
            if (is_string($id)) {
                $vinylIds[$id] = true;
            }
        }

        // Le filtre vinyle n'est pas appliqué ici : l'index de MusicBrainz
        // décrit mal les éditions multi-disques (« 2×12\" Vinyl »), donc une
        // liste filtrée masquerait de vrais albums vinyle. Chaque album porte
        // un drapeau `vinyl` et l'interface laisse l'utilisateur filtrer.
        $artistName = Text::clean($fallbackName, 120) ?? '';

        /** @var array<string, array<string, mixed>> $albums */
        $albums = [];

        foreach ((array) ($raw['groups'] ?? []) as $group) {
            if (!is_array($group) || !is_string($group['id'] ?? null)) {
                continue;
            }
            $id = (string) $group['id'];
            $title = Text::clean($group['title'] ?? null, 200);
            if ($title === null) {
                continue;
            }

            // Les captations de concerts s'appellent « 1994‐05‐23: lieu » :
            // ce ne sont pas des titres d'albums exploitables ici.
            if (preg_match('/^\d{4}[-\x{2010}-\x{2015}]\d{2}[-\x{2010}-\x{2015}]\d{2}/u', $title) === 1) {
                continue;
            }

            $primary = mb_strtolower((string) ($group['primary-type'] ?? ''), 'UTF-8');
            $secondary = self::labels($group['secondary-types'] ?? []);
            if (isset(self::SKIP_PRIMARY[$primary]) && array_intersect($secondary, self::KEEP_SECONDARY) === []) {
                continue;
            }

            // Les diffusions radiophoniques sont des enregistrements de
            // concerts amateurs : elles polluent la liste sans aider à
            // identifier un vinyle.
            if ($primary === 'broadcast') {
                continue;
            }

            $rank = self::TYPE_RANK[$primary] ?? 9;

            $isVinyl = isset($vinylIds[$id]);

            $date = (string) ($group['first-release-date'] ?? '');
            $year = preg_match('/^(\d{4})/', $date, $match) === 1 ? (int) $match[1] : 0;
            $key = Text::normalize($title);
            if ($key === '') {
                continue;
            }

            $genres = self::names($group['genres'] ?? null, 4);
            $styles = self::names($group['tags'] ?? null, 5);

            if ($artistName === '') {
                $artistName = Text::clean($group['artist-credit'][0]['name'] ?? null, 120) ?? '';
            }

            if (isset($albums[$key])) {
                $current = $albums[$key];
                $current['genres'] = self::union((array) $current['genres'], $genres);
                $current['styles'] = self::union((array) $current['styles'], $styles);
                $current['secondary'] = self::union((array) $current['secondary'], $secondary);
                $current['vinyl'] = $current['vinyl'] || $isVinyl;

                // À titre identique, l'entrée la plus représentative (album
                // plutôt qu'EP) donne la date de sortie originale fiable.
                $betterType = $rank < (int) $current['rank'];
                if ($betterType || ($rank === (int) $current['rank'] && $year > 0
                    && ($current['year'] === 0 || $year < $current['year']))
                ) {
                    if ($year > 0) {
                        $current['year'] = $year;
                        $current['date'] = $date;
                    }
                    $current['id'] = $id;
                    $current['title'] = $title;
                    $current['type'] = self::typeLabel($primary, $secondary);
                    $current['rank'] = $rank;
                }
                $albums[$key] = $current;
                continue;
            }

            $albums[$key] = [
                'id' => $id,
                'title' => $title,
                'year' => $year,
                'date' => $date,
                'type' => self::typeLabel($primary, $secondary),
                'genres' => $genres,
                'styles' => $styles,
                'secondary' => $secondary,
                'vinyl' => $isVinyl,
                'rank' => $rank,
                'cover' => '',
            ];
        }

        $list = array_values($albums);
        usort($list, static function (array $a, array $b): int {
            $left = (int) $a['year'] > 0 ? (int) $a['year'] : 9999;
            $right = (int) $b['year'] > 0 ? (int) $b['year'] : 9999;
            if ($left !== $right) {
                return $left <=> $right;
            }

            return strcasecmp((string) $a['title'], (string) $b['title']);
        });
        $list = array_slice($list, 0, self::MAX_ALBUMS);

        foreach ($list as $index => $album) {
            unset($list[$index]['rank']);
        }

        foreach ($list as $index => $album) {
            $list[$index]['cover'] = 'https://coverartarchive.org/release-group/' . $album['id'] . '/front-250';
        }

        return [
            'source' => 'musicbrainz',
            'artist' => ['id' => $artistId, 'name' => $artistName],
            'albums' => $list,
            'vinyl_complete' => (bool) ($raw['vinyl_complete'] ?? false),
            'partial' => (bool) ($raw['partial'] ?? false),
        ];
    }

    /**
     * Genres ou tags MusicBrainz : liste {name, count} triée par fréquence.
     *
     * @return list<string>
     */
    private static function names(mixed $list, int $limit): array
    {
        if (!is_array($list)) {
            return [];
        }

        $rows = [];
        foreach ($list as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = Text::clean($item['name'] ?? null, 60);
            if ($name === null) {
                continue;
            }
            $rows[] = ['name' => $name, 'count' => (int) ($item['count'] ?? 0)];
        }
        usort($rows, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        $names = [];
        foreach ($rows as $row) {
            $key = Text::normalize($row['name']);
            if ($key === '' || isset($names[$key])) {
                continue;
            }
            $names[$key] = $row['name'];
            if (count($names) >= $limit) {
                break;
            }
        }

        return array_values($names);
    }

    /**
     * Union insensible à la casse et aux accents, ordre de départ conservé.
     *
     * @param array<int, mixed> $current
     * @param array<int, mixed> $added
     * @return list<string>
     */
    public static function union(array $current, array $added): array
    {
        $merged = [];
        foreach ([...$current, ...$added] as $value) {
            if (!is_string($value)) {
                continue;
            }
            $name = Text::clean($value, 60);
            if ($name === null) {
                continue;
            }
            $key = Text::normalize($name);
            if ($key === '' || isset($merged[$key])) {
                continue;
            }
            $merged[$key] = $name;
        }

        return array_values($merged);
    }

    /**
     * @param mixed $list
     * @return list<string>
     */
    private static function labels(mixed $list): array
    {
        if (!is_array($list)) {
            return [];
        }
        $labels = [];
        foreach ($list as $value) {
            if (is_string($value) && trim($value) !== '') {
                $labels[] = mb_strtolower(trim($value), 'UTF-8');
            }
        }

        return array_values(array_unique($labels));
    }

    /**
     * Libellé lisible : « Album », « Album · Live », « Compilation »…
     *
     * @param list<string> $secondary
     */
    private static function typeLabel(string $primary, array $secondary): string
    {
        $parts = [];
        if ($primary !== '') {
            $parts[] = ucfirst($primary);
        }
        foreach ($secondary as $value) {
            if ($value !== $primary) {
                $parts[] = ucfirst($value);
            }
        }

        return implode(' · ', array_slice($parts, 0, 2));
    }
}
