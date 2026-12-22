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
use Vinyle\Cache;
use Vinyle\Collection;
use Vinyle\Collections;
use Vinyle\Store;
use Vinyle\Users;
use Vinyle\Config;
use Vinyle\Context;
use Vinyle\Discography;
use Vinyle\DiscographySource;
use Vinyle\MusicBrainz;
use Vinyle\Pricing;
use Vinyle\Presets;
use Vinyle\Recognition;
use Vinyle\Text;
use Vinyle\Usage;
use Vinyle\Valuation;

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

/** Suppression récursive d'un répertoire de test. */
function removeTree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        is_dir($path) ? removeTree($path) : @unlink($path);
    }
    @rmdir($dir);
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

// --- Propriétaire et valorisation ----------------------------------------

section('Collection::build (propriétaire)');

$built = Collection::build(['artist' => 'Air', 'album' => 'Moon Safari']);
check('propriétaire absent · null', $built['owner'], null);
check('valeur absente · marché neutre', $built['market']['value_eur'], null);
check('devise par défaut', $built['market']['currency'], 'EUR');
$owned = Collection::build(['artist' => 'Air', 'album' => 'Moon Safari', 'owner' => '  Fred  ']);
check('propriétaire nettoyé', $owned['owner'], 'Fred');
check('propriétaire trop long tronqué', mb_strlen(Collection::build(['owner' => str_repeat('a', 90)])['owner']), 60);
check('propriétaire vide · null', Collection::build(['owner' => '   '])['owner'], null);

section('Collection::build (valorisation)');

$priced = Collection::build(['artist' => 'Air', 'album' => 'Moon Safari', 'market' => [
    'low_eur' => 8,
    'high_eur' => 15,
    'value_eur' => 999,
    'checked_at' => '2026-01-06T10:00:00+00:00',
    'source' => 'ia',
]]);
check('moyenne recalculée', $priced['market']['value_eur'], 11.5);
check('borne basse conservée', $priced['market']['low_eur'], 8.0);
check('borne haute conservée', $priced['market']['high_eur'], 15.0);
check('source conservée', $priced['market']['source'], 'ia');
check('bornes inversées corrigées', Collection::build(['market' => ['low_eur' => 20, 'high_eur' => 5]])['market']['value_eur'], 12.5);
check('borne négative rejetée', Collection::build(['market' => ['low_eur' => -3, 'high_eur' => 10]])['market']['value_eur'], null);
check('valeur seule sans bornes ignorée', Collection::build(['market' => ['value_eur' => 12]])['market']['value_eur'], 12.0);
check('valeur nulle · non valorisé', Collection::build(['market' => ['value_eur' => 0]])['market']['value_eur'], null);

section('Valuation');

$requested = [
    ['id' => 'a1', 'artist' => 'Air', 'album' => 'Moon Safari'],
    ['id' => 'a2', 'artist' => 'Air', 'album' => 'Talkie Walkie'],
    ['id' => 'a3', 'artist' => 'Air', 'album' => 'Virgin Suicides'],
];
$normalized = Valuation::normalize(['estimates' => [
    ['id' => 'a1', 'low' => 8, 'high' => 15],
    ['id' => 'a2', 'low_eur' => '12,50', 'high_eur' => '20,00'],
    ['id' => 'zz', 'low' => 1, 'high' => 2],
]], $requested, '2026-01-06T10:00:00+00:00');
check('moyenne calculée pour a1', $normalized['a1']['value_eur'], 11.5);
check('virgule décimale acceptée', $normalized['a2']['low_eur'], 12.5);
check('identifiant inconnu ignoré', isset($normalized['zz']), false);
check('estimation manquante · null', $normalized['a3'], null);
check('date de valorisation posée', $normalized['a1']['checked_at'], '2026-01-06T10:00:00+00:00');
check('clé « items » acceptée', array_keys(Valuation::normalize(['items' => [['id' => 'a1', 'low' => 5, 'high' => 5]]], [$requested[0]]))[0], 'a1');
check('réponse vide · null partout', Valuation::normalize([], [$requested[0]])['a1'], null);
check('b = a · moyenne stable', Valuation::market(10.0, 10.0)['value_eur'], 10.0);
check('moyenne arrondie au centime', Valuation::market(8.33, 12.34)['value_eur'], 10.34);

$items = [];
for ($i = 1; $i <= 5; $i++) {
    $items[] = ['id' => 'p' . $i, 'artist' => 'Air', 'album' => 'Album ' . $i];
}
[$firstPage, $rest] = Valuation::page($items, 0, 2);
check('tranche · deux éléments', array_column($firstPage, 'id'), ['p1', 'p2']);
check('tranche · restants', $rest, 3);
[$secondPage, $rest] = Valuation::page($items, 2, 2);
check('tranche suivante', array_column($secondPage, 'id'), ['p3', 'p4']);
check('restants après deux tranches', $rest, 1);
[$lastPage, $rest] = Valuation::page($items, 4, 2);
check('dernière tranche partielle', array_column($lastPage, 'id'), ['p5']);
check('plus rien à traiter', $rest, 0);
check('sans limite · tout reste', count(Valuation::page($items, 0, 0)[0]), 5);
check('décalage hors bornes · vide', Valuation::page($items, 9, 2)[0], []);
check('décalage négatif corrigé', array_column(Valuation::page($items, -3, 2)[0], 'id'), ['p1', 'p2']);

section('Usage (journal de consommation)');

$originalConfig = require __DIR__ . '/../config/config.php';
$sandbox = sys_get_temp_dir() . '/vinyle-usage-' . bin2hex(random_bytes(4));
mkdir($sandbox . '/backups', 0o775, true);
Config::load(array_merge($originalConfig, ['paths' => array_merge(
    (array) ($originalConfig['paths'] ?? []),
    [
        'var' => $sandbox,
        'data' => $sandbox,
        'backups' => $sandbox . '/backups',
        'collections' => $sandbox . '/collections',
        'security' => $sandbox . '/security',
    ],
)]));
$sandboxCollection = '11111111-1111-4111-8111-111111111111';
Context::set($sandboxCollection);

check('journal vide au départ', Usage::summary()['total']['requests'], 0);
Usage::record(Usage::RECOGNITION, [
    'provider' => 'deepseek', 'model' => 'deepseek-flash',
    'prompt_tokens' => 1200, 'completion_tokens' => 80, 'cost_usd' => 0.0005,
]);
Usage::record(Usage::RECOGNITION, [
    'provider' => 'deepseek', 'model' => 'deepseek-flash',
    'prompt_tokens' => 1000, 'completion_tokens' => 60, 'cost_usd' => 0.0003,
]);
Usage::record(Usage::VALUATION, [
    'provider' => 'deepseek', 'model' => 'deepseek-flash',
    'prompt_tokens' => 900, 'completion_tokens' => 300, 'cost_usd' => 0.0002,
]);

$usage = Usage::summary();
check('reconnaissance · 2 requêtes', $usage['categories']['recognition']['requests'], 2);
check('valorisation · 1 requête', $usage['categories']['valuation']['requests'], 1);
check('tokens entrants cumulés', $usage['categories']['recognition']['prompt_tokens'], 2200);
check('tokens sortants cumulés', $usage['categories']['valuation']['completion_tokens'], 300);
checkClose('coût cumulé reconnaissance', $usage['categories']['recognition']['cost_usd'], 0.0008);
checkClose('coût cumulé valorisation', $usage['categories']['valuation']['cost_usd'], 0.0002);
checkClose('total général · coût', $usage['total']['cost_usd'], 0.001);
check('total général · requêtes', $usage['total']['requests'], 3);
check('deux catégories exposées', array_keys($usage['categories']), ['recognition', 'valuation']);

check('journal rangé dans la collection courante', is_file($sandbox . '/collections/' . $sandboxCollection . '/usage.json'), true);
check('aucun journal global résiduel', is_file($sandbox . '/usage.json'), false);

Context::set(null);
Config::load($originalConfig);
removeTree($sandbox);

$crafted = Usage::summarize([
    ['category' => 'valuation', 'at' => '2026-01-01T10:00:00+00:00', 'requests' => 1, 'cost_usd' => 0.5],
    ['category' => 'valuation', 'at' => '2026-01-02T10:00:00+00:00', 'requests' => 1, 'cost_usd' => 0.25],
    ['category' => 'recognition', 'at' => '2026-01-03T10:00:00+00:00', 'requests' => 1, 'cost_usd' => 0.1],
    ['category' => 'inconnue', 'requests' => 5, 'cost_usd' => 10],
]);
checkClose('dernier coût de la catégorie', $crafted['categories']['valuation']['last_cost_usd'], 0.25);
check('dernière date de la catégorie', $crafted['categories']['recognition']['last_at'], '2026-01-03T10:00:00+00:00');
check('catégorie inconnue ignorée', $crafted['total']['requests'], 3);
checkClose('catégorie inconnue · coût ignoré', $crafted['total']['cost_usd'], 0.85);
check('journal vide · zéros', Usage::summarize([])['total']['cost_usd'], 0.0);

// --- Discographie --------------------------------------------------------

section('Discographie (MusicBrainz)');

/**
 * Source de discographie factice : aucun appel réseau, données choisies
 * pour exercer chaque règle de filtrage de Vinyle\Discography.
 */
final class FakeDiscography implements DiscographySource
{
    public int $calls = 0;

    /** @param list<array<string, mixed>> $artists */
    public function __construct(
        private array $artists,
        private array $payload,
    ) {
    }

    public function searchArtists(string $name): array
    {
        $this->calls++;

        return $this->artists;
    }

    public function discography(string $artistId): array
    {
        $this->calls++;

        return $this->payload;
    }
}

$groups = [
    [
        'id' => 'g-ok',
        'title' => 'OK Computer',
        'primary-type' => 'Album',
        'first-release-date' => '1997-05-21',
        'genres' => [['name' => 'rock', 'count' => 5]],
        'tags' => [['name' => 'Alternative Rock', 'count' => 3]],
    ],
    // Même titre, autre édition : doit fusionner sans écraser l'album.
    [
        'id' => 'g-ok-ep',
        'title' => 'ok  computer',
        'primary-type' => 'EP',
        'first-release-date' => '1998-01-01',
        'genres' => [['name' => 'Electronic', 'count' => 1]],
        'tags' => [['name' => 'alternative rock', 'count' => 1]],
    ],
    [
        'id' => 'g-amnesiac',
        'title' => 'Amnesiac',
        'primary-type' => 'Album',
        'first-release-date' => '2001-06-05',
        'genres' => [],
        'tags' => [],
    ],
    [
        'id' => 'g-kida',
        'title' => 'Kid A',
        'primary-type' => 'Album',
        'first-release-date' => '2000-10-02',
        'genres' => [],
        'tags' => [],
    ],
    [
        'id' => 'g-live',
        'title' => 'I Might Be Wrong',
        'primary-type' => 'EP',
        'secondary-types' => ['Live'],
        'first-release-date' => '2001-11-12',
        'genres' => [],
        'tags' => [],
    ],
    // Captation de concert : exclue.
    [
        'id' => 'g-bootleg',
        'title' => "1994-05-23: The Astoria London Live",
        'primary-type' => 'Album',
        'first-release-date' => '1994-05-23',
    ],
    // Émission radiophonique : exclue.
    [
        'id' => 'g-broadcast',
        'title' => 'Live at the BBC',
        'primary-type' => 'Broadcast',
        'first-release-date' => '1995-01-01',
    ],
    // Single sans type secondaire retenu : exclu.
    [
        'id' => 'g-single',
        'title' => 'Creep',
        'primary-type' => 'Single',
        'first-release-date' => '1992-09-21',
    ],
];

$source = new FakeDiscography([], [
    'groups' => $groups,
    'vinyl' => ['g-kida'],
    'vinyl_complete' => true,
    'partial' => true,
]);
$catalog = Discography::catalog($source, 'a74b1b7f-71a5-4011-9441-d0b5e4122711', 'Radiohead');

$titles = array_column($catalog['albums'], 'title');
check('discographie · albums retenus', $titles, ['OK Computer', 'Kid A', 'Amnesiac', 'I Might Be Wrong']);
check('discographie · captation exclue', in_array("1994-05-23: The Astoria London Live", $titles, true), false);
check('discographie · diffusion exclue', in_array('Live at the BBC', $titles, true), false);
check('discographie · single exclu', in_array('Creep', $titles, true), false);
check('discographie · année de l\'album d\'origine', $catalog['albums'][0]['year'], 1997);
check('discographie · identifiant de l\'album d\'origine', $catalog['albums'][0]['id'], 'g-ok');
check('discographie · type représentatif', $catalog['albums'][0]['type'], 'Album');
check('discographie · genres fusionnés', $catalog['albums'][0]['genres'], ['rock', 'Electronic']);
check('discographie · styles dédoublonnés', $catalog['albums'][0]['styles'], ['Alternative Rock']);
check('discographie · rang interne retiré', array_key_exists('rank', $catalog['albums'][0]), false);
check('discographie · pochette Cover Art Archive', $catalog['albums'][0]['cover'], 'https://coverartarchive.org/release-group/g-ok/front-250');
check('discographie · drapeau vinyle', array_column($catalog['albums'], 'vinyl', 'title')['Kid A'], true);
check('discographie · absence de vinyle', array_column($catalog['albums'], 'vinyl', 'title')['Amnesiac'], false);
check('discographie · vinyle complet', $catalog['vinyl_complete'], true);
check('discographie · réponse partielle', $catalog['partial'], true);
check('discographie · artiste de repli', $catalog['artist']['name'], 'Radiohead');
check('discographie · type secondaire conservé', $catalog['albums'][3]['secondary'], ['live']);

// Homonymie : un candidat nettement devant les autres est retenu d'office.
$crowded = new FakeDiscography([
    ['id' => 'a1', 'name' => 'Nirvana', 'score' => 100],
    ['id' => 'a2', 'name' => 'Nirvana', 'score' => 84],
    ['id' => 'a3', 'name' => 'Nirvana Tribute', 'score' => 40],
], []);
$found = Discography::search($crowded, '  Nirvana  ');
check('recherche · candidats sous le seuil écartés', count($found['artists']), 2);
check('recherche · meilleur candidat automatique', $found['best'], 'a1');
check('recherche · requête nettoyée', $found['query'], 'Nirvana');

$ambiguous = new FakeDiscography([
    ['id' => 'b1', 'name' => 'Nirvana', 'score' => 100],
    ['id' => 'b2', 'name' => 'Nirvana', 'score' => 96],
], []);
check('recherche · homonymie laissée au choix', Discography::search($ambiguous, 'Nirvana')['best'], null);

$single = new FakeDiscography([['id' => 'c1', 'name' => 'Katerine', 'score' => 78]], []);
check('recherche · candidat unique retenu', Discography::search($single, 'Katerine')['best'], 'c1');
check('recherche · nom vide', Discography::search($crowded, '   '), ['query' => '', 'artists' => [], 'best' => null]);

check('fusion · accents et casse', Discography::union(['Électro', 'Rock'], ['electro', 'rock', 'Jazz']), ['Électro', 'Rock', 'Jazz']);
check('fusion · valeurs vides ignorées', Discography::union([], ['', '   ']), []);

// Identifiant MusicBrainz : rejeté avant tout appel réseau.
$validated = new FakeDiscography([], []);
$rejected = '';
try {
    MusicBrainz::create(new Cache(sys_get_temp_dir() . '/vinyle-never-written.json'))->discography('pas-un-uuid');
} catch (RuntimeException $error) {
    $rejected = $error->getMessage();
}
check('musicbrainz · identifiant invalide rejeté', $rejected, 'Identifiant MusicBrainz invalide.');

// Cache : lecture, absence, expiration.
$cacheFile = sys_get_temp_dir() . '/vinyle-cache-test-' . bin2hex(random_bytes(3)) . '.json';
$cache = new Cache($cacheFile, 60);
$cache->put('artists:radiohead', ['artists' => [['id' => 'x']]]);
check('cache · valeur relue', $cache->get('artists:radiohead')['artists'][0]['id'], 'x');
check('cache · clé absente', $cache->get('inconnue'), null);
file_put_contents($cacheFile, json_encode([
    'version' => 1,
    'entries' => ['vieille' => ['at' => time() - 3600, 'value' => ['groups' => []]]],
]));
check('cache · entrée expirée', (new Cache($cacheFile, 60))->get('vieille'), null);
check('cache · entrée encore valide', (new Cache($cacheFile, 7200))->get('vieille'), ['groups' => []]);
@unlink($cacheFile);


// --- Comptes, collections et isolation -----------------------------------

section('Comptes et collections (V1 multi-collections)');

$sandbox2 = sys_get_temp_dir() . '/vinyle-v1-' . bin2hex(random_bytes(4));
mkdir($sandbox2, 0o775, true);
Config::load(array_merge($originalConfig, ['paths' => array_merge(
    (array) ($originalConfig['paths'] ?? []),
    [
        'var' => $sandbox2,
        'backups' => $sandbox2 . '/backups',
        'collections' => $sandbox2 . '/collections',
        'security' => $sandbox2 . '/security',
        'data' => $sandbox2 . '/data',
    ],
)]));

check('identifiant normalisé', Users::normalizeLogin('  Fred  '), 'fred');
check('identifiant valide', Users::validLogin('fred'), true);
check('identifiant trop court refusé', Users::validLogin('ab'), false);
check('identifiant avec espace refusé', Users::validLogin('fred eric'), false);
check('identifiant avec chemin refusé', Users::validLogin('../fred'), false);
check('rôles exposés', Users::ROLES, ['admin', 'manager']);

$collA = Text::uuid();
$collB = Text::uuid();
$createdA = Users::create('Fred', 'Frédéric', Users::ADMIN, $collA);
$createdB = Users::create('ami', 'Ami', Users::MANAGER, $collB);
$userA = $createdA['user'];
$userB = $createdB['user'];

check('compte créé actif', $userA['active'], true);
check('compte créé avec IA autorisée', $userA['ai_enabled'], true);
check('mot de passe temporaire à changer', $userA['must_change_password'], true);
check('mot de passe temporaire non stocké en clair', $userA['password_hash'] === $createdA['password'], false);
check('mot de passe temporaire vérifiable', password_verify($createdA['password'], $userA['password_hash']), true);
check('format du mot de passe temporaire', preg_match('/^[A-HJ-NP-Za-km-z2-9]{4}(-[A-HJ-NP-Za-km-z2-9]{4}){2}$/', $createdA['password']) === 1, true);
check('identifiants de comptes distincts', $userA['id'] !== $userB['id'], true);
check('rôle administrateur', $userA['role'], 'admin');
check('rôle gestionnaire', $userB['role'], 'manager');
check('compte relu par identifiant', Users::find($userA['id'])['login'] ?? null, 'fred');
check('compte relu par login (casse ignorée)', Users::byLogin('FRED')['id'] ?? null, $userA['id']);
check('login inconnu', Users::byLogin('inconnu'), null);

$duplicate = '';
try {
    Users::create('fred', 'Autre', Users::MANAGER, Text::uuid());
} catch (RuntimeException $error) {
    $duplicate = $error->getMessage();
}
check('identifiant déjà pris refusé', $duplicate, 'Cet identifiant est déjà utilisé.');

$badLogin = '';
try {
    Users::create('x', 'Court', Users::MANAGER, Text::uuid());
} catch (RuntimeException $error) {
    $badLogin = $error->getMessage();
}
checkTrue('identifiant invalide refusé', str_contains($badLogin, 'Identifiant invalide'));

$badRole = '';
try {
    Users::create('valide', 'Rôle', 'proprietaire', Text::uuid());
} catch (RuntimeException $error) {
    $badRole = $error->getMessage();
}
check('rôle inconnu refusé', $badRole, 'Rôle invalide.');

$badCollection = '';
try {
    Users::create('valide', 'Collection', Users::MANAGER, 'pas-un-uuid');
} catch (RuntimeException $error) {
    $badCollection = $error->getMessage();
}
check('collection invalide refusée', $badCollection, 'Collection invalide.');

$chosenId = Text::uuid();
$chosen = Users::create('migre', 'Migré', Users::ADMIN, Text::uuid(), $chosenId);
check('identifiant imposé conservé', $chosen['user']['id'], $chosenId);
$badId = '';
try {
    Users::create('migre2', 'Migré', Users::ADMIN, Text::uuid(), 'bad');
} catch (RuntimeException $error) {
    $badId = $error->getMessage();
}
check('identifiant imposé invalide refusé', $badId, 'Identifiant de compte invalide.');

$view = Users::publicView($userA);
check('vue publique sans hash', array_key_exists('password_hash', $view), false);
check('vue publique sans époque de session', array_key_exists('session_epoch', $view), false);
check('vue publique cohérente', $view['login'], 'fred');

$collectionA = Collections::create('Collection de Fred', $userA['id'], $collA);
check('collection enregistrée', Collections::find($collA)['name'] ?? null, 'Collection de Fred');
check('collection liée à son propriétaire', $collectionA['owner_user_id'], $userA['id']);
check('collection de B absente avant création', Collections::find($collB), null);
check('identifiant de collection invalide ignoré', Collections::find('../users'), null);
$collectionB = Collections::create('Collection de l\'ami', $userB['id'], $collB);
check('collection B enregistrée', Collections::find($collB)['name'] ?? null, 'Collection de l\'ami');
checkTrue('répertoire privé créé', is_dir($sandbox2 . '/collections/' . $collB . '/media/thumbs'));
checkTrue('préférences de collection créées', is_file($sandbox2 . '/collections/' . $collB . '/settings.json'));
check('deux collections enregistrées', count(Collections::all()), 2);

// Isolation : chaque collection écrit dans son propre répertoire.
Context::set($collA);
Store::collection()->write(['albums' => [['id' => 'album-a', 'title' => 'Chez A']]]);
check('collection A · album écrit', Store::collection()->read()['albums'][0]['id'], 'album-a');
Context::set($collB);
check('collection B · ne voit pas les albums de A', Store::collection()->read()['albums'] ?? [], []);
Store::collection()->write(['albums' => [['id' => 'album-b', 'title' => 'Chez B']]]);
check('collection B · album écrit', Store::collection()->read()['albums'][0]['id'], 'album-b');
Context::set($collA);
check('collection A · intacte après écriture chez B', Store::collection()->read()['albums'][0]['id'], 'album-a');
check('fichier de A distinct de celui de B', Store::collection()->path() !== $sandbox2 . '/collections/' . $collB . '/albums.json', true);
check('journal de consommation isolé par collection',
    Store::inData('usage')->path() === $sandbox2 . '/collections/' . $collA . '/usage.json', true);

$traversal = '';
try {
    Context::path('..');
} catch (RuntimeException $error) {
    $traversal = $error->getMessage();
}
check('segment de chemin dangereux refusé', $traversal, 'Chemin de collection invalide.');
$traversal = '';
try {
    Context::path('media', '../../users.json');
} catch (RuntimeException $error) {
    $traversal = $error->getMessage();
}
check('traversée de répertoire refusée', $traversal, 'Chemin de collection invalide.');

// Gestion des comptes : désactivation, IA, mot de passe.
$epochBefore = (int) $userB['session_epoch'];
$deactivated = Users::setActive($userB['id'], false);
check('compte désactivé', $deactivated['active'], false);
checkTrue('désactivation · époque de session incrémentée', (int) $deactivated['session_epoch'] > $epochBefore);
$reactivated = Users::setActive($userB['id'], true);
check('compte réactivé', $reactivated['active'], true);
check('réactivation · époque inchangée', $reactivated['session_epoch'], $deactivated['session_epoch']);

$noAi = Users::setAi($userB['id'], false);
check('IA désactivée pour le compte', $noAi['ai_enabled'], false);
check('IA réactivée pour le compte', Users::setAi($userB['id'], true)['ai_enabled'], true);

$newHash = password_hash('Nouveau-Mot-De-Passe-1', PASSWORD_DEFAULT);
$reset = Users::setPassword($userB['id'], $newHash, true);
check('mot de passe réinitialisé', password_verify('Nouveau-Mot-De-Passe-1', $reset['password_hash']), true);
check('réinitialisation · changement imposé', $reset['must_change_password'], true);
checkTrue('réinitialisation · époque de session incrémentée', (int) $reset['session_epoch'] > (int) $reactivated['session_epoch']);
check('changement volontaire · pas de changement imposé', Users::setPassword($userB['id'], $newHash, false)['must_change_password'], false);

Users::recordLogin($userB['id']);
checkTrue('date de connexion enregistrée', is_string(Users::find($userB['id'])['last_login_at'] ?? null));

Users::delete($chosenId);
check('compte supprimé', Users::find($chosenId), null);
check('autres comptes conservés', count(Users::all()), 2);

// Écritures concurrentes : 8 processus × 20 incréments dans le même fichier.
$concurrentFile = $sandbox2 . '/concurrent.json';
$script = VINYLE_ROOT . '/app/bootstrap.php';
$worker = <<<'PHP'
require $argv[1];
$store = new Vinyle\Store($argv[2], $argv[3]);
for ($i = 0; $i < 20; $i++) {
    $store->mutate(static function (array $data): array {
        $data['n'] = (int) ($data['n'] ?? 0) + 1;
        return $data;
    });
}
PHP;
$workerFile = $sandbox2 . '/worker.php';
file_put_contents($workerFile, "<?php\n" . $worker);
$processes = [];
for ($i = 0; $i < 8; $i++) {
    $command = sprintf(
        '%s %s %s %s',
        escapeshellarg(PHP_BINARY),
        escapeshellarg($workerFile),
        escapeshellarg($script),
        escapeshellarg($concurrentFile) . ' ' . escapeshellarg($sandbox2 . '/backups')
    );
    $pipes = [];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (is_resource($process)) {
        $processes[] = [$process, $pipes];
    }
}
foreach ($processes as [$process, $pipes]) {
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
}
$concurrent = json_decode((string) @file_get_contents($concurrentFile), true);
check('écritures concurrentes · aucune perte', $concurrent['n'] ?? null, 160);
check('fichier concurrent · JSON valide', is_array($concurrent), true);

Context::set(null);
Config::load($originalConfig);
removeTree($sandbox2);

// --- Bilan ----------------------------------------------------------------

echo "\n", str_repeat('-', 40), "\n";
printf("%d assertion(s) réussie(s), %d échec(s)\n", $passed, $failed);

exit($failed === 0 ? 0 : 1);
