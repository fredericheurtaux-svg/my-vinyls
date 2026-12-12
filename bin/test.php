<?php

declare(strict_types=1);

/**
 * Tests unitaires du moteur.
 *
 * Aucun framework : exécuter `php bin/test.php`. Chaque assertion vérifie le
 * comportement du moteur : tarifs, presets, normalisation, prompts.
 */

require __DIR__ . '/../app/bootstrap.php';

use Vinyle\Ai\DeepSeek;
use Vinyle\Ai\ProviderError;
use Vinyle\Pricing;
use Vinyle\Presets;
use Vinyle\Recognition;
use Vinyle\Text;

$passed = 0;
$failed = 0;

function check(string $label, mixed $actual, mixed $expected): void
{
    global $passed, $failed;
    if ($actual === $expected) {
        $passed++;

        return;
    }
    $failed++;
    printf("  ✗ %s\n    attendu : %s\n    obtenu  : %s\n", $label, dump($expected), dump($actual));
}

function checkClose(string $label, float $actual, float $expected): void
{
    check($label, abs($actual - $expected) < 1e-12, true);
}

function checkTrue(string $label, bool $actual): void
{
    check($label, $actual, true);
}

function dump(mixed $value): string
{
    return is_scalar($value) || $value === null
        ? var_export($value, true)
        : json_encode($value, JSON_UNESCAPED_UNICODE);
}

function section(string $title): void
{
    echo "\n$title\n";
}

/** Mardi 2026-01-06 02:00 UTC (heure pleine) et 15:00 UTC (heures creuses). */
$tuesdayPeak = gmmktime(2, 0, 0, 1, 6, 2026);
$tuesdayOffPeak = gmmktime(15, 0, 0, 1, 6, 2026);
$saturdayPeakHours = gmmktime(2, 0, 0, 1, 10, 2026);

// --- Tarification ---------------------------------------------------------

section('Pricing');

check('isPeak 02:00 mardi', Pricing::isPeak($tuesdayPeak), true);
check('isPeak 07:00 mardi', Pricing::isPeak(gmmktime(7, 0, 0, 1, 6, 2026)), true);
check('isPeak 04:00 mardi', Pricing::isPeak(gmmktime(4, 0, 0, 1, 6, 2026)), false);
check('isPeak 05:00 mardi', Pricing::isPeak(gmmktime(5, 0, 0, 1, 6, 2026)), false);
check('isPeak 11:00 mardi', Pricing::isPeak(gmmktime(11, 0, 0, 1, 6, 2026)), false);
check('isPeak 00:00 mardi', Pricing::isPeak(gmmktime(0, 0, 0, 1, 6, 2026)), false);
check('isPeak samedi 02:00 ignoré', Pricing::isPeak($saturdayPeakHours), false);
check('isPeak samedi 07:00 ignoré', Pricing::isPeak(gmmktime(7, 0, 0, 1, 10, 2026)), false);

$offPeak = Pricing::estimateCost(['model' => 'deepseek-flash', 'promptTokens' => 1000, 'completionTokens' => 100], $tuesdayOffPeak);
check('tarif heures creuses', $offPeak['rate'], 'offPeak');
checkClose('coût heures creuses', $offPeak['usd'], (1000 * 0.15 + 100 * 0.6) / 1e6);

$peak = Pricing::estimateCost(['model' => 'deepseek-flash', 'promptTokens' => 1000, 'completionTokens' => 100], $tuesdayPeak);
check('tarif heures pleines', $peak['rate'], 'peak');
checkClose('coût heures pleines', $peak['usd'], (1000 * 0.3 + 100 * 1.2) / 1e6);

$cached = Pricing::estimateCost(['model' => 'deepseek-flash', 'promptTokens' => 1000, 'cacheHitTokens' => 800, 'completionTokens' => 0], $tuesdayOffPeak);
checkClose('tokens en cache facturés au tarif réduit', $cached['usd'], (200 * 0.15 + 800 * 0.003) / 1e6);

$known = Pricing::estimateCost(['model' => 'deepseek-flash', 'promptTokens' => 500], $tuesdayOffPeak);
$unknown = Pricing::estimateCost(['model' => 'autre-modele', 'promptTokens' => 500], $tuesdayOffPeak);
checkClose('modèle inconnu → tarif connu', $unknown['usd'], $known['usd']);

check('tokens image plafonnés', Pricing::estimateImageTokens(4000, 4000), 1024);
$floored = Pricing::estimateImageTokens(100, 100);
checkTrue('tokens image plancher', $floored > 0 && $floored < 200);
check('1300 px → plafond', Pricing::estimateImageTokens(1300, 1300), 1024);
$small = Pricing::estimateImageTokens(512, 512);
$medium = Pricing::estimateImageTokens(768, 768);
$large = Pricing::estimateImageTokens(1024, 1024);
checkTrue('tokens image croissants', $small < $medium && $medium < $large);
check('dimensions absentes → plafond', Pricing::estimateImageTokens(null, null), 1024);
checkTrue('table de tarifs couvre le modèle par défaut', isset(Pricing::TABLE['deepseek-flash']));

// --- Résolutions ----------------------------------------------------------

section('Presets');

check('preset inconnu → défaut', Presets::resolve('inexistant'), Presets::DEFAULT);
check('preset valide conservé', Presets::resolve('p512'), 'p512');
check('preset p512 → 512 px', Presets::get('p512')['maxEdge'], 512);
check('preset p1400 → detail original', Presets::get('p1400')['detail'], 'original');
check('liste des presets complète', count(Presets::list()), count(Presets::ALL));

// --- Analyse des réponses du modèle --------------------------------------

section('DeepSeek::parseJsonObject');

check('JSON nu', DeepSeek::parseJsonObject('{"artist":"A","album":"B"}'), ['artist' => 'A', 'album' => 'B']);
check('balises Markdown ignorées', DeepSeek::parseJsonObject("```json\n{\"artist\":\"Nina Simone\"}\n```"), ['artist' => 'Nina Simone']);
check('JSON entouré de texte', DeepSeek::parseJsonObject('Voici le résultat : {"artist":"Air","year":1998} — bonne journée.'), ['artist' => 'Air', 'year' => 1998]);

$rejected = false;
try {
    DeepSeek::parseJsonObject('je ne sais pas');
} catch (ProviderError) {
    $rejected = true;
}
checkTrue('réponse sans JSON rejetée', $rejected);

// --- Normalisation des prédictions ---------------------------------------

section('Recognition::normalizePrediction');

$cleaned = Recognition::normalizePrediction([
    'artist' => '  Daft   Punk ',
    'album' => '',
    'year' => '1800',
    'confidence' => 85,
    'is_cover' => true,
    'notes' => 'logo visible',
]);
check('artiste nettoyé', $cleaned['artist'], 'Daft Punk');
check('album vide → null', $cleaned['album'], null);
check('année hors bornes → null', $cleaned['year'], null);
check('confiance 85 → 0.85', $cleaned['confidence'], 0.85);
check('isCover conservé', $cleaned['isCover'], true);
check('notes conservées', $cleaned['notes'], 'logo visible');

$variants = Recognition::normalizePrediction(['artist_name' => 'Björk', 'title' => 'Homogenic', 'year' => 1997]);
check('variante artist_name', $variants['artist'], 'Björk');
check('variante title', $variants['album'], 'Homogenic');
check('année valide', $variants['year'], 1997);

check('champs manquants neutralisés', Recognition::normalizePrediction([]), [
    'artist' => null,
    'album' => null,
    'year' => null,
    'confidence' => null,
    'isCover' => null,
    'notes' => null,
]);

check('confiance négative bornée', Recognition::normalizePrediction(['confidence' => -3])['confidence'], 0.0);
check('confiance excessive bornée', Recognition::normalizePrediction(['confidence' => 400])['confidence'], 1.0);
check('confiance textuelle', Recognition::normalizePrediction(['confidence' => '0.42'])['confidence'], 0.42);

// --- Recherche et doublons -----------------------------------------------

section('Text');

check('accents et casse ignorés', Text::normalize('Éclairs ÉLECTRIQUES'), 'eclairs electriques');
check('ponctuation supprimée', Text::normalize('Rock & Roll!'), 'rock roll');
check('article « the » ignoré', Text::normalize('The Cure'), 'cure');
check('parenthèses ignorées', Text::normalize('Album (Deluxe Edition)'), 'album');
check('espaces compactés', Text::normalize('  Daft   Punk  '), 'daft punk');
check('empreintes identiques malgré les accents', Text::fingerprint('Björk', 'Homogenic'), Text::fingerprint('BJORK', 'homogenic'));
check('empreintes distinctes', Text::fingerprint('Air', 'Moon Safari') !== Text::fingerprint('Air', 'Talkie Walkie'), true);
check('uuid au bon format', preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', Text::uuid()), 1);
check('clean tronque', Text::limit(str_repeat('a', 50), 10), str_repeat('a', 10));

// --- Bilan ----------------------------------------------------------------

echo "\n", str_repeat('-', 40), "\n";
printf("%d assertion(s) réussie(s), %d échec(s)\n", $passed, $failed);

exit($failed === 0 ? 0 : 1);
