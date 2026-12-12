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
        $model = $usage['model'] ?? 'deepseek-flash';
        $rates = self::TABLE[$model] ?? self::TABLE['deepseek-flash'];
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
            'note' => 'USD par million de tokens ; heures pleines 01–04 et 06–10 UTC, du lundi au vendredi.',
        ];
    }
}
