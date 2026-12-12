<?php

declare(strict_types=1);

/**
 * Vérification réelle du moteur de reconnaissance sur une photo.
 * Usage : php bin/verify.php [chemin/photo.jpg] [p512|p768|p1024|p1400]
 */

require __DIR__ . '/../app/bootstrap.php';

use Vinyle\Ai\Factory;
use Vinyle\Config;
use Vinyle\Images;
use Vinyle\Presets;
use Vinyle\Pricing;
use Vinyle\Recognition;

$args = array_slice($argv, 1);
$path = $args[0] ?? null;
$resolution = $args[1] ?? (string) Config::get('recognition.default_resolution', 'p1024');

if ($path === null) {
    $candidates = glob(Config::path('originals') . '/*.{jpg,jpeg,png,webp}', GLOB_BRACE) ?: [];
    sort($candidates);
    $path = $candidates[0] ?? null;
}

if ($path === null || !is_file($path)) {
    fwrite(STDERR, "Aucune photo à analyser. Indiquez un chemin : php bin/verify.php photo.jpg\n");
    exit(1);
}

printf("Fournisseur : %s\n", Config::get('ai.provider'));
printf("Modèle      : %s\n", Config::get('ai.deepseek.model', '—'));
printf("Photo       : %s (%s octets)\n", $path, number_format((int) filesize($path), 0, ',', ' '));

$inspection = Images::inspect($path);
printf("Source      : %d×%d %s\n", $inspection['width'], $inspection['height'], $inspection['mime']);

$presetName = Presets::resolve($resolution);
$compressed = Images::process($path, $presetName);
$ratio = $compressed['bytes'] > 0 ? (int) filesize($path) / $compressed['bytes'] : 0;

printf(
    "Compression : %s → %d×%d en %s (%s octets, ÷%s)\n",
    $presetName,
    $compressed['width'],
    $compressed['height'],
    $compressed['mime'],
    number_format($compressed['bytes'], 0, ',', ' '),
    number_format($ratio, 1, ',', ' '),
);

$startedAt = microtime(true);
$analysis = Recognition::analyze($path, $presetName, Factory::create());
$elapsed = (microtime(true) - $startedAt) * 1000;

printf("\nArtiste     : %s\n", $analysis['artist'] ?? '—');
printf("Album       : %s\n", $analysis['album'] ?? '—');
printf("Année       : %s\n", $analysis['year'] ?? '—');
printf("Confiance   : %s\n", $analysis['confidence'] ?? '—');
printf("Pochette    : %s\n", $analysis['is_cover'] === null ? '—' : ($analysis['is_cover'] ? 'oui' : 'non'));
printf("Note        : %s\n", $analysis['notes'] ?? '—');

printf(
    "\nTemps       : %d ms API / %d ms total (mesuré %d ms)\n",
    $analysis['latency_ms'],
    $analysis['total_ms'],
    (int) round($elapsed),
);
printf(
    "Tokens      : %s entrée (dont %s en cache) + %s sortie\n",
    number_format($analysis['prompt_tokens'], 0, ',', ' '),
    number_format($analysis['cache_hit_tokens'], 0, ',', ' '),
    number_format($analysis['completion_tokens'], 0, ',', ' '),
);
printf(
    "Coût        : %.6f USD (%s)\n",
    $analysis['cost_usd'],
    $analysis['rate'] === 'peak' ? 'heures pleines' : 'heures creuses',
);

if ($analysis['provider'] !== 'deepseek') {
    fwrite(STDERR, "\n⚠ Fournisseur simulé : aucune clé API active, le résultat n'est pas réel.\n");
    exit(2);
}

printf("\nEstimation collection : %.4f USD pour 100 pochettes.\n", $analysis['cost_usd'] * 100);
echo "Reconnaissance réelle vérifiée.\n";
