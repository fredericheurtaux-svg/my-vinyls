<?php

declare(strict_types=1);

namespace Vinyle;

/**
 * Journal de consommation des API d'IA.
 *
 * Deux catégories distinctes, car elles n'ont ni la même fréquence ni le même
 * ordre de grandeur : la reconnaissance (une requête par photo, avec image)
 * et la valorisation (une requête pour plusieurs vinyles, texte seul).
 *
 * Chaque appel facturé ajoute une ligne horodatée ; les totaux sont recalculés
 * à la lecture. Un échec d'écriture ne doit jamais interrompre un import.
 */
final class Usage
{
    public const RECOGNITION = 'recognition';

    public const VALUATION = 'valuation';

    /** Libellés affichés dans le diagnostic. */
    public const LABELS = [
        self::RECOGNITION => 'Reconnaissance',
        self::VALUATION => 'Valorisation',
    ];

    /** Au-delà, les plus anciennes lignes sont oubliées : les totaux ne sont plus exacts, le fichier reste petit. */
    private const MAX_ENTRIES = 500;

    /** @param array<string, mixed> $metrics métriques renvoyées par le fournisseur */
    public static function record(string $category, array $metrics): void
    {
        if (!isset(self::LABELS[$category])) {
            return;
        }

        $entry = [
            'category' => $category,
            'at' => Text::nowIso(),
            'provider' => (string) ($metrics['provider'] ?? ''),
            'model' => (string) ($metrics['model'] ?? ''),
            'requests' => max(1, (int) ($metrics['requests'] ?? 1)),
            'prompt_tokens' => (int) ($metrics['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($metrics['completion_tokens'] ?? 0),
            'cache_hit_tokens' => (int) ($metrics['cache_hit_tokens'] ?? 0),
            'cost_usd' => round((float) ($metrics['cost_usd'] ?? 0), 8),
        ];

        try {
            Store::inData('usage')->mutate(static function (array $data) use ($entry): array {
                $entries = is_array($data['entries'] ?? null) ? array_values($data['entries']) : [];
                $entries[] = $entry;

                return ['entries' => array_slice($entries, -self::MAX_ENTRIES)];
            });
        } catch (\Throwable $error) {
            Log::warn('Consommation non enregistrée', ['category' => $category, 'reason' => $error->getMessage()]);
        }
    }

    /** @return list<array<string, mixed>> */
    public static function entries(): array
    {
        try {
            $data = Store::inData('usage')->read();
        } catch (\Throwable) {
            return [];
        }

        return is_array($data['entries'] ?? null) ? array_values($data['entries']) : [];
    }

    /**
     * @return array{categories: array<string, array<string, mixed>>, total: array<string, mixed>}
     */
    public static function summary(): array
    {
        return self::summarize(self::entries());
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return array{categories: array<string, array<string, mixed>>, total: array<string, mixed>}
     */
    public static function summarize(array $entries): array
    {
        $categories = [];
        foreach (self::LABELS as $key => $label) {
            $categories[$key] = self::blank($key, $label);
        }
        $total = self::blank('total', 'Total');

        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $category = (string) ($entry['category'] ?? '');
            if (!isset($categories[$category])) {
                continue;
            }

            $line = [
                'requests' => (int) ($entry['requests'] ?? 0),
                'prompt_tokens' => (int) ($entry['prompt_tokens'] ?? 0),
                'completion_tokens' => (int) ($entry['completion_tokens'] ?? 0),
                'cache_hit_tokens' => (int) ($entry['cache_hit_tokens'] ?? 0),
                'cost_usd' => (float) ($entry['cost_usd'] ?? 0),
                'at' => (string) ($entry['at'] ?? ''),
            ];

            self::accumulate($categories[$category], $line);
            self::accumulate($total, $line);
        }

        foreach ($categories as $key => $category) {
            $categories[$key]['cost_usd'] = round($category['cost_usd'], 8);
        }
        $total['cost_usd'] = round($total['cost_usd'], 8);

        return ['categories' => $categories, 'total' => $total];
    }

    /** @param array<string, mixed> $target @param array<string, mixed> $line */
    private static function accumulate(array &$target, array $line): void
    {
        $target['requests'] += $line['requests'];
        $target['prompt_tokens'] += $line['prompt_tokens'];
        $target['completion_tokens'] += $line['completion_tokens'];
        $target['cache_hit_tokens'] += $line['cache_hit_tokens'];
        $target['cost_usd'] += $line['cost_usd'];

        if ($line['at'] !== '' && ($target['last_at'] === null || $line['at'] > $target['last_at'])) {
            $target['last_at'] = $line['at'];
            $target['last_cost_usd'] = round($line['cost_usd'], 8);
        }
    }

    /** @return array<string, mixed> */
    private static function blank(string $key, string $label): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'requests' => 0,
            'prompt_tokens' => 0,
            'completion_tokens' => 0,
            'cache_hit_tokens' => 0,
            'cost_usd' => 0.0,
            'last_cost_usd' => 0.0,
            'last_at' => null,
        ];
    }
}
