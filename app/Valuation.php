<?php

declare(strict_types=1);

namespace Vinyle;

use Vinyle\Ai\Estimator;

/**
 * Valorisation : estimation textuelle par lots, sans jamais renvoyer d'image.
 *
 * L'IA ne fournit que les bornes basse et haute ; la moyenne est toujours
 * calculée ici puis recalculée par Collection lors de l'écriture.
 */
final class Valuation
{
    /** Nombre de vinyles par appel : compromis coût / fiabilité. */
    public const BATCH_SIZE = 12;

    public const SOURCE = 'ia';

    /**
     * @param list<array{id: string, artist: string, album: string}> $items
     * @return array{
     *     patches: array<string, array<string, mixed>>,
     *     priced: list<string>,
     *     skipped: list<string>,
     *     metrics: array<string, mixed>
     * }
     */
    public static function estimate(array $items, ?Estimator $estimator = null, ?string $reservation = null): array
    {
        $estimator ??= \Vinyle\Ai\Factory::estimator();
        $now = Text::nowIso();
        $patches = [];
        $priced = [];
        $skipped = [];
        $promptTokens = 0;
        $completionTokens = 0;
        $cacheHitTokens = 0;
        $startedAt = hrtime(true);

        try {
            foreach (array_chunk($items, self::BATCH_SIZE) as $batch) {
                $prepared = [];
                foreach ($batch as $item) {
                    $prepared[] = [
                        'id' => $item['id'],
                        'artist' => $item['artist'],
                        'album' => $item['album'],
                    ];
                }

                $result = $estimator->estimateValues([
                    'system' => Prompts::VALUATION_SYSTEM,
                    'user' => Prompts::valuationUser($prepared),
                ]);

                $promptTokens += $result['usage']['promptTokens'];
                $completionTokens += $result['usage']['completionTokens'];
                $cacheHitTokens += $result['usage']['cacheHitTokens'];

                foreach (self::normalize($result['json'], $prepared, $now) as $id => $market) {
                    if ($market === null) {
                        $skipped[] = $id;
                        continue;
                    }
                    $patches[$id] = ['market' => $market];
                    $priced[] = $id;
                }
            }
        } catch (\Throwable $error) {
            Usage::record(Usage::VALUATION, [
                'provider' => $estimator->name(),
                'model' => $estimator->model(),
                'albums' => 0,
                'priced' => count($priced),
                'skipped' => count($skipped),
                'total_ms' => (int) round((hrtime(true) - $startedAt) / 1_000_000),
                'success' => false,
                'cost_usd' => 0.0,
            ], $reservation);
            throw $error;
        }

        $finishedAt = hrtime(true);
        $cost = Pricing::estimateCost([
            'model' => $estimator->model(),
            'promptTokens' => $promptTokens,
            'completionTokens' => $completionTokens,
            'cacheHitTokens' => $cacheHitTokens,
        ]);

        $metrics = [
            'provider' => $estimator->name(),
            'model' => $estimator->model(),
            'albums' => count($items),
            'batches' => (int) ceil(count($items) / self::BATCH_SIZE),
            'priced' => count($priced),
            'skipped' => count($skipped),
            'total_ms' => (int) round(($finishedAt - $startedAt) / 1_000_000),
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'cache_hit_tokens' => $cacheHitTokens,
            'cost_usd' => round($cost['usd'], 8),
            'rate' => $cost['rate'],
            'requests' => (int) ceil(count($items) / self::BATCH_SIZE),
            'success' => true,
        ];

        if ($items !== []) {
            Usage::record(Usage::VALUATION, $metrics, $reservation);
        } elseif ($reservation !== null) {
            Quota::release($reservation);
        }

        return [
            'patches' => $patches,
            'priced' => $priced,
            'skipped' => $skipped,
            'metrics' => $metrics,
        ];
    }

    /**
     * Tolère les variantes de format ; ne devine jamais un prix.
     *
     * @param array<string, mixed> $json
     * @param list<array{id: string, artist: string, album: string}> $requested
     * @return array<string, array<string, mixed>|null>
     */
    public static function normalize(array $json, array $requested, ?string $now = null): array
    {
        $now ??= Text::nowIso();
        $rows = self::rows($json);
        $byId = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = Text::clean($row['id'] ?? null, 64);
            if ($id !== null) {
                $byId[$id] = $row;
            }
        }

        $out = [];
        foreach ($requested as $item) {
            $row = $byId[$item['id']] ?? null;
            $low = self::money($row['low'] ?? $row['low_eur'] ?? $row['min'] ?? null);
            $high = self::money($row['high'] ?? $row['high_eur'] ?? $row['max'] ?? null);
            $out[$item['id']] = ($low === null || $high === null) ? null : self::market($low, $high, $now);
        }

        return $out;
    }

    /**
     * Applique les bornes fournies et calcule la moyenne.
     *
     * @return array<string, mixed>
     */
    public static function market(float $low, float $high, ?string $now = null): array
    {
        [$low, $high] = $low <= $high ? [$low, $high] : [$high, $low];
        $low = round($low, 2);
        $high = round($high, 2);

        return [
            'low_eur' => $low,
            'high_eur' => $high,
            'value_eur' => round(($low + $high) / 2, 2),
            'currency' => 'EUR',
            'checked_at' => $now ?? Text::nowIso(),
            'source' => self::SOURCE,
        ];
    }

    /**
     * Découpe une liste en une tranche et indique combien d'éléments restent.
     *
     * @param list<array<string, string>> $items
     * @return array{0: list<array<string, string>>, 1: int}
     */
    public static function page(array $items, int $offset, int $limit): array
    {
        $offset = max(0, $offset);
        $slice = $limit > 0 ? array_slice($items, $offset, $limit) : array_slice($items, $offset);

        return [$slice, max(0, count($items) - $offset - count($slice))];
    }

    /** @param array<string, mixed> $json @return list<mixed> */
    private static function rows(array $json): array
    {
        foreach (['estimates', 'items', 'results', 'albums'] as $key) {
            if (isset($json[$key]) && is_array($json[$key])) {
                return array_values($json[$key]);
            }
        }

        return array_is_list($json) ? $json : [];
    }

    private static function money(mixed $value): ?float
    {
        if (is_string($value)) {
            $value = str_replace(['€', ' ', ','], ['', '', '.'], $value);
        }
        if (!is_numeric($value)) {
            return null;
        }
        $number = (float) $value;

        return $number > 0 && $number <= 100000 ? $number : null;
    }
}
