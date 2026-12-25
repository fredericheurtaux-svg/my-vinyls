<?php

declare(strict_types=1);

namespace Vinyle;

use Vinyle\Ai\Provider;

/**
 * Moteur de reconnaissance : compression → appel fournisseur → normalisation
 * → métriques (durées, tokens, coût).
 */
final class Recognition
{
    /**
     * @return array<string, mixed> enregistrement d'analyse prêt à être stocké
     */
    public static function analyze(
        string $originalPath,
        ?string $resolution,
        ?Provider $provider = null,
        ?string $reservation = null,
    ): array {
        $provider ??= \Vinyle\Ai\Factory::create();
        $presetName = Presets::resolve($resolution);
        $preset = Presets::get($presetName);

        try {
            $startedAt = hrtime(true);
            $image = Images::process($originalPath, $presetName);
            $preparedAt = hrtime(true);
        } catch (\Throwable $error) {
            self::recordFailure($provider, $reservation, 'preparation');
            throw $error;
        }

        try {
            $result = $provider->identifyCover([
                'base64' => base64_encode($image['main']),
                'mime' => $image['mime'],
                'detail' => $preset['detail'],
                'system' => Prompts::SYSTEM,
                'user' => Prompts::USER,
            ]);
        } catch (\Throwable $error) {
            self::recordFailure($provider, $reservation, 'provider');
            throw $error;
        }

        $finishedAt = hrtime(true);
        $prediction = self::normalizePrediction($result['json']);
        $cost = Pricing::estimateCost([
            'model' => $provider->model(),
            'promptTokens' => $result['usage']['promptTokens'],
            'completionTokens' => $result['usage']['completionTokens'],
            'cacheHitTokens' => $result['usage']['cacheHitTokens'],
        ]);

        $record = [
            'resolution' => $presetName,
            'detail' => $preset['detail'],
            'artist' => $prediction['artist'],
            'album' => $prediction['album'],
            'year' => $prediction['year'],
            'confidence' => $prediction['confidence'],
            'notes' => $prediction['notes'],
            'is_cover' => $prediction['isCover'],
            'latency_ms' => self::ms($preparedAt, $finishedAt),
            'total_ms' => self::ms($startedAt, $finishedAt),
            'sent_bytes' => $image['bytes'],
            'sent_width' => $image['width'],
            'sent_height' => $image['height'],
            'prompt_tokens' => $result['usage']['promptTokens'],
            'completion_tokens' => $result['usage']['completionTokens'],
            'cache_hit_tokens' => $result['usage']['cacheHitTokens'],
            'image_tokens_est' => Pricing::estimateImageTokens($image['width'], $image['height']),
            'cost_usd' => round($cost['usd'], 8),
            'rate' => $cost['rate'],
            'provider' => $provider->name(),
            'model' => $provider->model(),
            'raw_json' => $result['json'],
            'created_at' => Text::nowIso(),
            'albums' => 1,
            'requests' => 1,
            'success' => true,
        ];

        Usage::record(Usage::RECOGNITION, $record, $reservation);

        return $record;
    }

    /**
     * Trace un échec (modèle compris) et libère la réservation de quota.
     * Une panne fournisseur reste comptée comme un appel, sans album traité.
     */
    private static function recordFailure(Provider $provider, ?string $reservation, string $stage): void
    {
        Usage::record(Usage::RECOGNITION, [
            'provider' => $provider->name(),
            'model' => $provider->model(),
            'requests' => $stage === 'provider' ? 1 : 0,
            'albums' => 0,
            'success' => false,
            'cost_usd' => 0.0,
        ], $reservation);
    }

    /**
     * Isole la logique métier des aléas de format renvoyés par un modèle.
     *
     * @param array<string, mixed> $json
     * @return array{artist: ?string, album: ?string, year: ?int, confidence: ?float, isCover: ?bool, notes: ?string}
     */
    public static function normalizePrediction(array $json): array
    {
        return [
            'artist' => Text::clean($json['artist'] ?? $json['artist_name'] ?? null),
            'album' => Text::clean($json['album'] ?? $json['album_title'] ?? $json['title'] ?? null),
            'year' => self::cleanYear($json['year'] ?? null),
            'confidence' => self::cleanConfidence($json['confidence'] ?? null),
            'isCover' => is_bool($json['is_cover'] ?? null) ? $json['is_cover'] : null,
            'notes' => Text::clean($json['notes'] ?? null, 300),
        ];
    }

    private static function cleanYear(mixed $value): ?int
    {
        if (!is_numeric($value)) {
            return null;
        }
        $year = (int) $value;
        $max = (int) date('Y') + 1;

        return $year < 1900 || $year > $max ? null : $year;
    }

    private static function cleanConfidence(mixed $value): ?float
    {
        if (!is_numeric($value)) {
            return null;
        }
        $number = (float) $value;
        $ratio = $number > 1 ? $number / 100 : $number;

        return round(min(1.0, max(0.0, $ratio)), 3);
    }

    private static function ms(int $from, int $to): int
    {
        return (int) round(($to - $from) / 1_000_000);
    }
}
