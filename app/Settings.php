<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;

/**
 * Préférences de la collection courante (`settings.json`) : propriétaires,
 * catégories d'intercalaires, styles musicaux et paramètres d'affichage.
 *
 * Les listes sont propres à chaque collection : aucune n'est héritée de la
 * collection de l'administrateur. Les catégories par défaut ne servent qu'à
 * la création d'une nouvelle collection.
 */
final class Settings
{
    public const DEFAULT_OWNERS = ['Moi'];

    public const DEFAULT_CATEGORIES = [
        'Classiques',
        'Rock / Pop',
        'Jazz / Soul',
        'Funk / Électro',
        'Rap / Hip-hop',
        'Variétés françaises',
        'Classique / Instrumental',
        'À trier',
    ];

    public const DISPLAY_RANGES = [
        'cover_size' => [80, 400],
    ];

    public const VIEWS = ['grid', 'list'];
    public const SORTS = ['artist', 'album', 'year', 'added', 'value'];

    /** Affichage par défaut d'une nouvelle collection. */
    public static function defaultDisplay(): array
    {
        return [
            'cover_size' => 150,
            'view' => 'grid',
            'sort' => 'artist',
            'sort_dir' => null,
            'resolution' => null,
        ];
    }

    /**
     * Contenu effectif des réglages, valeurs par défaut appliquées à l'affichage.
     *
     * @param array<string, mixed> $raw
     * @return array{version: int, owners: list<string>, categories: list<string>, styles: list<string>, display: array<string, mixed>}
     */
    public static function normalize(array $raw): array
    {
        return [
            'version' => 1,
            'owners' => self::names($raw['owners'] ?? []),
            'categories' => self::names($raw['categories'] ?? []),
            'styles' => self::names($raw['styles'] ?? []),
            'display' => self::display($raw['display'] ?? []),
        ];
    }

    /** @return array{version: int, owners: list<string>, categories: list<string>, styles: list<string>, display: array<string, mixed>} */
    public static function read(?string $collectionId = null): array
    {
        $store = $collectionId === null ? Store::settings() : Store::inCollection($collectionId, 'settings');

        return self::normalize($store->read());
    }

    /** @return array{version: int, owners: list<string>, categories: list<string>, styles: list<string>, display: array<string, mixed>} */
    public static function defaults(): array
    {
        return [
            'version' => 1,
            'owners' => self::DEFAULT_OWNERS,
            'categories' => self::DEFAULT_CATEGORIES,
            'styles' => [],
            'display' => self::defaultDisplay(),
        ];
    }

    /**
     * Modifie une partie des réglages ; les clés absentes restent inchangées.
     *
     * @param array<string, mixed> $patch
     * @return array{version: int, owners: list<string>, categories: list<string>, styles: list<string>, display: array<string, mixed>}
     */
    public static function update(array $patch): array
    {
        $saved = Store::settings()->mutate(static function (array $data) use ($patch): array {
            $current = self::normalize($data);
            foreach (['owners', 'categories', 'styles'] as $key) {
                if (array_key_exists($key, $patch)) {
                    $current[$key] = self::names($patch[$key]);
                }
            }
            if (array_key_exists('display', $patch) && is_array($patch['display'])) {
                $current['display'] = self::display(array_merge($current['display'], $patch['display']));
            }
            $current['version'] = 1;
            $current['updated_at'] = Text::nowIso();

            return $current;
        });

        return self::normalize($saved);
    }

    /**
     * Retire un propriétaire ou une catégorie et réaffecte les albums concernés.
     *
     * @return array{settings: array<string, mixed>, reassigned: int}
     */
    public static function remove(string $kind, string $name, ?string $reassign = null): array
    {
        $key = $kind === 'owner' ? 'owners' : 'categories';
        $field = $kind === 'owner' ? 'owner' : 'category';
        $name = Text::clean($name, 60);
        if ($name === null) {
            throw new RuntimeException('Valeur obligatoire.');
        }
        $reassign = Text::clean($reassign, 60);
        if ($reassign === $name) {
            throw new RuntimeException('La réaffectation doit viser un autre propriétaire ou une autre catégorie.');
        }

        $current = self::read();
        if (!in_array($name, $current[$key], true)) {
            throw new RuntimeException('Valeur introuvable dans cette collection.');
        }

        $patches = [];
        foreach (Collection::albums() as $album) {
            if (($album[$field] ?? null) !== $name) {
                continue;
            }
            $patches[(string) $album['id']] = [$field => $reassign];
        }
        if ($patches !== []) {
            if ($reassign !== null && !in_array($reassign, $current[$key], true)) {
                throw new RuntimeException("La réaffectation doit viser une valeur existante de la collection.");
            }
            Collection::updateEach($patches);
        }

        $list = array_values(array_filter($current[$key], static fn (string $item): bool => $item !== $name));
        $settings = self::update([$key => $list]);

        return ['settings' => $settings, 'reassigned' => count($patches)];
    }

    /**
     * @param mixed $value
     * @return list<string>
     */
    public static function names(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            $name = Text::clean(is_scalar($item) ? (string) $item : null, 60);
            if ($name === null) {
                continue;
            }
            $folded = mb_strtolower($name, 'UTF-8');
            if (in_array($folded, array_map(static fn (string $v): string => mb_strtolower($v, 'UTF-8'), $out), true)) {
                continue;
            }
            $out[] = $name;
        }

        return array_slice($out, 0, 100);
    }

    /**
     * @param mixed $value
     * @return array<string, mixed>
     */
    public static function display(mixed $value): array
    {
        $data = is_array($value) ? $value : [];
        $display = self::defaultDisplay();

        if (isset($data['cover_size']) && is_numeric($data['cover_size'])) {
            [$min, $max] = self::DISPLAY_RANGES['cover_size'];
            $display['cover_size'] = max($min, min($max, (int) round((float) $data['cover_size'])));
        }
        if (in_array($data['view'] ?? null, self::VIEWS, true)) {
            $display['view'] = $data['view'];
        }
        if (in_array($data['sort'] ?? null, self::SORTS, true)) {
            $display['sort'] = $data['sort'];
        }
        // `sort_dir` s'applique à tous les tris ; `value_dir` (ancien réglage propre au
        // tri par valeur) est encore accepté pour ne pas perdre la préférence existante.
        $sortDir = $data['sort_dir'] ?? $data['value_dir'] ?? null;
        if (in_array($sortDir, ['asc', 'desc'], true)) {
            $display['sort_dir'] = $sortDir;
        }
        if (array_key_exists('resolution', $data)) {
            $display['resolution'] = Presets::resolve(is_string($data['resolution']) ? $data['resolution'] : null);
        }

        return $display;
    }
}
