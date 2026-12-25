<?php

declare(strict_types=1);

namespace Vinyle;

/**
 * Tarification DeepSeek, en USD par million de tokens.
 * Source : https://api-docs.deepseek.com/quick_start/pricing
 * Heures pleines : 01:00–04:00 et 06:00–10:00 UTC, du lundi au vendredi.
 */
final class Pricing
{
    public const TABLE = [
        'deepseek-flash' => [
            'inputCacheMiss' => ['peak' => 0.3, 'offPeak' => 0.15],
            'inputCacheHit' => ['peak' => 0.006, 'offPeak' => 0.003],
            'output' => ['peak' => 1.2, 'offPeak' => 0.6],
        ],
    ];

    /** Taux de conversion indicatif, configurable via `ai.pricing.usd_to_eur`. */
    private const DEFAULT_USD_TO_EUR = 0.92;

    private const MIN_PX = 544 * 544;
    private const MAX_PX = 1300 * 1300;
    private const MAX_TOKENS = 1024;

    public static function isPeak(?int $timestamp = null): bool
    {
        $timestamp ??= time();
        $day = (int) gmdate('N', $timestamp);   // 1 = lundi … 7 = dimanche
        if ($day >= 6) {
            return false;
        }
        $hour = (int) gmdate('G', $timestamp);

        return ($hour >= 1 && $hour < 4) || ($hour >= 6 && $hour < 10);
    }

    /**
     * @param array{model?: string, promptTokens?: int, completionTokens?: int, cacheHitTokens?: int} $usage
     * @return array{usd: float, rate: string}
     */
    public static function estimateCost(array $usage, ?int $timestamp = null): array
    {
        $model = (string) ($usage['model'] ?? 'deepseek-flash');
        $table = self::models();
        $rates = $table[$model] ?? $table['deepseek-flash'];
        $key = self::isPeak($timestamp) ? 'peak' : 'offPeak';

        $prompt = (int) ($usage['promptTokens'] ?? 0);
        $completion = (int) ($usage['completionTokens'] ?? 0);
        $cacheHit = (int) ($usage['cacheHitTokens'] ?? 0);
        $cacheMiss = max(0, $prompt - $cacheHit);

        $usd = (
            $cacheMiss * $rates['inputCacheMiss'][$key]
            + $cacheHit * $rates['inputCacheHit'][$key]
            + $completion * $rates['output'][$key]
        ) / 1e6;

        return ['usd' => $usd, 'rate' => $key];
    }

    /**
     * Table de tarifs effective : valeurs intégrées, surchargées par la configuration.
     *
     * @return array<string, array<string, array{peak: float, offPeak: float}>>
     */
    public static function models(): array
    {
        $configured = Config::get('ai.pricing.models', []);
        if (!is_array($configured)) {
            return self::TABLE;
        }
        $table = self::TABLE;
        foreach ($configured as $name => $rates) {
            if (!is_string($name) || !is_array($rates)) {
                continue;
            }
            $clean = [];
            foreach (['inputCacheMiss', 'inputCacheHit', 'output'] as $kind) {
                $values = $rates[$kind] ?? null;
                if (!is_array($values) || !isset($values['peak'], $values['offPeak'])) {
                    continue 2;
                }
                $clean[$kind] = ['peak' => (float) $values['peak'], 'offPeak' => (float) $values['offPeak']];
            }
            $table[$name] = $clean;
        }

        return $table;
    }

    /** Taux indicatif USD → EUR (estimation de budget, pas un cours de change). */
    public static function usdToEur(): float
    {
        $rate = (float) Config::get('ai.pricing.usd_to_eur', self::DEFAULT_USD_TO_EUR);

        return $rate > 0 ? $rate : self::DEFAULT_USD_TO_EUR;
    }

    public static function toEur(float $usd): float
    {
        return round($usd * self::usdToEur(), 6);
    }

    /** Estimation des tokens image facturés, selon la taille réellement envoyée. */
    public static function estimateImageTokens(?int $width, ?int $height): int
    {
        if (!$width || !$height) {
            return self::MAX_TOKENS;
        }
        $px = min(max($width * $height, self::MIN_PX), self::MAX_PX);

        return max(1, min(self::MAX_TOKENS, (int) round($px / (self::MAX_PX / self::MAX_TOKENS))));
    }

    /** @return array<string, mixed> */
    public static function snapshot(): array
    {
        return [
            'table' => self::TABLE,
            'peakNow' => self::isPeak(),
            'usdToEur' => self::usdToEur(),
            'note' => 'USD par million de tokens ; heures pleines 01–04 et 06–10 UTC, du lundi au vendredi. Montants estimés, pas facturés.',
        ];
    }
}
