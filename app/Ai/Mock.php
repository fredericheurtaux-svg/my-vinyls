<?php

declare(strict_types=1);

namespace Vinyle\Ai;

/**
 * Fournisseur factice : permet de développer et tester l'interface sans clé API,
 * sans réseau et sans dépense. Résultat plausible, usage simulé cohérent avec la
 * résolution demandée.
 */
final class Mock implements Provider
{
    private const SAMPLE = [
        ['artist' => 'Daft Punk', 'album' => 'Discovery', 'year' => 2001],
        ['artist' => 'Nina Simone', 'album' => 'I Put A Spell On You', 'year' => 1965],
        ['artist' => 'Radiohead', 'album' => 'In Rainbows', 'year' => 2007],
        ['artist' => 'Khruangbin', 'album' => 'Con Todo El Mundo', 'year' => 2018],
        ['artist' => 'Serge Gainsbourg', 'album' => 'Melody Nelson', 'year' => 1971],
    ];

    private static int $cursor = 0;

    public function __construct(private string $model = 'mock-vision') {}

    public function name(): string
    {
        return 'mock';
    }

    public function model(): string
    {
        return $this->model;
    }

    public function available(): bool
    {
        return true;
    }

    public function identifyCover(array $input): array
    {
        usleep(random_int(350_000, 800_000));

        $pick = self::SAMPLE[self::$cursor++ % count(self::SAMPLE)];
        $imageTokens = min(1024, max(180, (int) round(strlen($input['base64']) / 900)));

        return [
            'json' => [
                'artist' => $pick['artist'],
                'album' => $pick['album'],
                'year' => $pick['year'],
                'confidence' => 0.6 + (mt_rand(0, 350) / 1000),
                'is_cover' => true,
                'notes' => 'Résultat simulé (fournisseur mock).',
            ],
            'usage' => [
                'promptTokens' => $imageTokens + 120,
                'completionTokens' => 60,
                'cacheHitTokens' => 0,
            ],
        ];
    }
}
