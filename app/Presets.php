<?php

declare(strict_types=1);

namespace Vinyle;

/**
 * Résolutions de travail proposées.
 *
 * DeepSeek redimensionne de toute façon l'image pour viser ~1300x1300 px et
 * plafonne à 1024 tokens par image : envoyer plus de 1400 px n'apporte aucune
 * précision supplémentaire. Les paliers servent à mesurer le compromis
 * fiabilité / poids d'envoi (le coût API reste quasi constant).
 */
final class Presets
{
    public const ALL = [
        'p512' => ['label' => '512 px · économique', 'maxEdge' => 512, 'quality' => 78, 'detail' => 'low'],
        'p768' => ['label' => '768 px · équilibré', 'maxEdge' => 768, 'quality' => 82, 'detail' => 'high'],
        'p1024' => ['label' => '1024 px · précis', 'maxEdge' => 1024, 'quality' => 85, 'detail' => 'high'],
        'p1400' => ['label' => '1400 px · maximum utile', 'maxEdge' => 1400, 'quality' => 88, 'detail' => 'original'],
    ];

    public const DEFAULT = 'p1024';

    /** @return array{label: string, maxEdge: int, quality: int, detail: string} */
    public static function get(?string $name): array
    {
        return self::ALL[$name ?? ''] ?? self::ALL[self::DEFAULT];
    }

    public static function resolve(?string $name): string
    {
        return isset(self::ALL[$name ?? '']) ? (string) $name : (string) Config::get('recognition.default_resolution', self::DEFAULT);
    }

    /** @return list<array{name: string, label: string}> */
    public static function list(): array
    {
        $out = [];
        foreach (self::ALL as $name => $preset) {
            $out[] = ['name' => $name, 'label' => $preset['label']];
        }

        return $out;
    }
}
