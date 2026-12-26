<?php

declare(strict_types=1);

/**
 * Tests unitaires du moteur.
 *
 * Aucun framework : exécuter `php bin/test.php`. Chaque assertion vérifie le
 * comportement du moteur : tarifs, presets, normalisation, prompts.
 */

require __DIR__ . '/../app/bootstrap.php';

// `Auth::login()` régénère l'identifiant de session après le démarrage de la
// session : la sortie des tests est mise en tampon pour rester exécutable en CLI.
ob_start();

use Vinyle\Account;
use Vinyle\Ai\DeepSeek;
use Vinyle\Ai\ProviderError;
use Vinyle\Auth;
use Vinyle\Cache;
use Vinyle\Collection;
use Vinyle\Collections;
use Vinyle\Store;
use Vinyle\Users;
use Vinyle\Config;
use Vinyle\Context;
use Vinyle\Discography;
use Vinyle\DiscographySource;
use Vinyle\Export;
use Vinyle\Invitations;
use Vinyle\Mail;
use Vinyle\Media;
use Vinyle\Permissions;
use Vinyle\ReadOnlyException;
use Vinyle\Tokens;
use Vinyle\MusicBrainz;
use Vinyle\Pricing;
use Vinyle\Presets;
use Vinyle\Quota;
use Vinyle\QuotaExceeded;
use Vinyle\Recognition;
use Vinyle\Restore;
use Vinyle\Settings;
use Vinyle\Text;
use Vinyle\Unzip;
use Vinyle\Usage;
use Vinyle\Valuation;
use Vinyle\Zip;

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

/** Message de l'exception levée par $fn, ou null si aucune. */
function expectError(callable $fn, ?string $class = null): ?string
{
    try {
        $fn();
    } catch (Throwable $error) {
        if ($class !== null && !($error instanceof $class)) {
            return get_class($error) . ' : ' . $error->getMessage();
        }

        return $error->getMessage();
    }

    return null;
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

section('Collection · type de disque');

check('type absent · 33T par défaut', $built['speed'], '33T');
check('type 45T conservé', Collection::build(['speed' => '45T'])['speed'], '45T');
check('type 45t normalisé', Collection::build(['speed' => ' 45t '])['speed'], '45T');
check('type 33 normalisé', Collection::build(['speed' => '33'])['speed'], '33T');
check('type entier 45 normalisé', Collection::build(['speed' => 45])['speed'], '45T');
check('type entier 33 normalisé', Collection::build(['speed' => 33])['speed'], '33T');
check('type espacé normalisé', Collection::normalizeSpeed(' 33 T '), '33T');
check('type inconnu ignoré', Collection::normalizeSpeed('78T'), null);
check('type invalide · 33T par défaut', Collection::build(['speed' => 'abc'])['speed'], '33T');
check('type nul · 33T par défaut', Collection::build(['speed' => null])['speed'], '33T');
check('liste des types', Collection::SPEEDS, ['33T', '45T']);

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
        'tmp' => $sandbox2 . '/tmp',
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


// --- V2 : réglages, ZIP, quotas, consommation, exports, restauration ------

section('V2 · préparation des fixtures');

$sandbox3 = sys_get_temp_dir() . '/vinyle-v2-' . bin2hex(random_bytes(4));
mkdir($sandbox3, 0o775, true);
Config::load(array_merge($originalConfig, ['paths' => array_merge(
    (array) ($originalConfig['paths'] ?? []),
    [
        'var' => $sandbox3,
        'backups' => $sandbox3 . '/backups',
        'collections' => $sandbox3 . '/collections',
        'security' => $sandbox3 . '/security',
        'data' => $sandbox3 . '/data',
        'tmp' => $sandbox3 . '/tmp',
    ],
)]));

$collA = Text::uuid();
$collB = Text::uuid();
$userA = Users::create('admin2', 'Admin V2', Users::ADMIN, $collA)['user'];
$userB = Users::create('ami2', 'Ami V2', Users::MANAGER, $collB)['user'];
Collections::create('Collection A', (string) $userA['id'], $collA);
Collections::create('Collection B', (string) $userB['id'], $collB);
Users::setPassword((string) $userA['id'], password_hash('MotDePasseAdmin1', PASSWORD_DEFAULT), false);
Users::setPassword((string) $userB['id'], password_hash('MotDePasseAmi1', PASSWORD_DEFAULT), false);
$userA = (array) Users::find((string) $userA['id']);
$userB = (array) Users::find((string) $userB['id']);
Context::set($collA);

$jpg = "\xFF\xD8\xFF\xE0" . str_repeat('A', 300);
$png = "\x89PNG\r\n\x1A\n" . str_repeat('B', 300);
$webp = "RIFF\x00\x00\x00\x00WEBP" . str_repeat('C', 300);
file_put_contents(Context::path('media', 'originals') . '/orig-a.jpg', $jpg);
file_put_contents(Context::path('media', 'covers') . '/cover-a.jpg', $jpg);
file_put_contents(Context::path('media', 'thumbs') . '/thumb-a.jpg', $jpg);
file_put_contents(Context::path('media', 'covers') . '/cover-b.png', $png);
file_put_contents(Context::path('media', 'thumbs') . '/thumb-b.webp', $webp);

$albumA1 = Collection::build([
    'id' => 'album-a1',
    'artist' => 'Artiste A',
    'album' => 'Album A Un',
    'year' => 1999,
    'owner' => 'Moi',
    'category' => 'Classiques',
    'media' => ['original' => 'orig-a.jpg', 'cover' => 'cover-a.jpg', 'thumb' => 'thumb-a.jpg'],
    'status' => Collection::VALIDATED,
]);
$albumA2 = Collection::build([
    'id' => 'album-a2',
    'artist' => 'Artiste A2',
    'album' => 'Album A Deux',
    'owner' => 'Moi',
    'category' => 'Classiques',
    'media' => ['cover' => 'cover-b.png', 'thumb' => 'thumb-b.webp'],
]);
$albumA3 = Collection::build([
    'id' => 'album-a3',
    'artist' => 'Artiste A3',
    'album' => 'Album A Trois',
    'owner' => 'Autre',
    'category' => 'Rock / Pop',
]);
Store::collection()->write(['version' => 1, 'updated_at' => Text::nowIso(), 'albums' => [$albumA1, $albumA2, $albumA3]]);
Context::set($collB);
$albumB1 = Collection::build([
    'id' => 'album-b1',
    'artist' => 'Artiste B',
    'album' => 'Album B',
    'owner' => 'Ami',
    'category' => 'Jazz / Soul',
]);
Store::collection()->write(['version' => 1, 'updated_at' => Text::nowIso(), 'albums' => [$albumB1]]);
Context::set($collA);

check('fixture · albums A', count(Collection::albums()), 3);
check('fixture · album A construit', $albumA1['media']['cover'], 'cover-a.jpg');
check('fixture · album A sans original', $albumA2['media']['original'], null);

section('Collection · type de disque en stockage');

check('fixture · type par défaut', $albumA3['speed'], '33T');
$csvRows = Export::csvRows();
check('csv · colonne type', [$csvRows[0][3], count($csvRows[0])], ['type', 18]);
check('csv · type par défaut', $csvRows[1][3], '33T');
$typed = Collection::update('album-a3', ['speed' => '45T']);
check('type modifié en 45T', $typed['speed'] ?? null, '45T');
$invalidSpeed = Collection::update('album-a3', ['speed' => 'bogus']);
check('type invalide conservé', $invalidSpeed['speed'] ?? null, '45T');
$csvRows = Export::csvRows();
check('csv · type exporté', $csvRows[3][3], '45T');
$typedMany = Collection::updateMany(['album-a3'], ['speed' => '33T']);
check('type réaffecté par lot', [$typedMany[0]['speed'] ?? null, count($typedMany)], ['33T', 1]);

// --- Zip -------------------------------------------------------------------

section('V2 · archive ZIP');

$zipPath = $sandbox3 . '/test.zip';
Zip::write($zipPath, [
    'hello.txt' => ['data' => 'Bonjour le monde'],
    'dossier/image.bin' => ['data' => str_repeat('X', 1000)],
]);
checkTrue('zip · fichier créé', is_file($zipPath));
$unzip = new Unzip($zipPath);
$entries = $unzip->entries();
check('zip · deux entrées', count($entries), 2);
check('zip · taille hello', $entries['hello.txt'] ?? null, 16);
check('zip · lecture hello', $unzip->read('hello.txt'), 'Bonjour le monde');
check('zip · lecture binaire', $unzip->read('dossier/image.bin'), str_repeat('X', 1000));
$absentError = '';
try {
    $unzip->read('absent.txt');
} catch (Throwable $error) {
    $absentError = $error->getMessage();
}
check('zip · lecture absente', $absentError, 'Fichier absent de l’archive.');
$unzip->close();

$zipError = '';
try {
    Zip::write($sandbox3 . '/introuvable/sous/test.zip', ['a.txt' => ['data' => 'a']]);
} catch (Throwable $error) {
    $zipError = $error->getMessage();
}
check('zip · dossier manquant', $zipError, 'Création de l\'archive impossible.');

$zipError = '';
try {
    Zip::write($sandbox3 . '/test-source.zip', ['a.txt' => ['path' => $sandbox3 . '/absent.txt']]);
} catch (Throwable $error) {
    $zipError = $error->getMessage();
}
check('zip · source absente', $zipError, 'Lecture impossible : a.txt');
@unlink($sandbox3 . '/test-source.zip');

// --- Réglages et personnalisation ------------------------------------------

section('V2 · réglages et personnalisation');

$defaults = Settings::defaults();
check('settings · propriétaire par défaut', $defaults['owners'], ['Moi']);
check('settings · catégories par défaut', count($defaults['categories']), 8);
check('settings · affichage par défaut', $defaults['display'], ['cover_size' => 150, 'view' => 'grid', 'sort' => 'artist', 'sort_dir' => null, 'resolution' => null]);
check('settings · noms dédoublonnés', Settings::names(['Rock', 'rock', ' Rock ', '', null]), ['Rock']);
check('settings · liste non tableau', Settings::names('Rock'), []);
check('settings · taille minimale', Settings::display(['cover_size' => 10])['cover_size'], 80);
check('settings · taille maximale', Settings::display(['cover_size' => 999])['cover_size'], 400);
check('settings · taille non numérique', Settings::display(['cover_size' => 'abc'])['cover_size'], 150);
check('settings · vue inconnue', Settings::display(['view' => 'mosaic'])['view'], 'grid');
check('settings · tri inconnu', Settings::display(['sort' => 'price'])['sort'], 'artist');
check('settings · sens inconnu', Settings::display(['sort_dir' => 'up'])['sort_dir'], null);
check('settings · sens décroissant', Settings::display(['sort_dir' => 'desc'])['sort_dir'], 'desc');
check('settings · ancien réglage de sens repris', Settings::display(['value_dir' => 'asc'])['sort_dir'], 'asc');
check('settings · résolution inconnue', Settings::display(['resolution' => 'inconnu'])['resolution'], 'p1024');

$settingsA = Settings::update([
    'owners' => ['Moi', 'Autre'],
    'categories' => ['Classiques', 'Rock / Pop', 'Jazz / Soul'],
    'display' => ['cover_size' => 999, 'view' => 'list', 'sort' => 'value', 'sort_dir' => 'asc'],
]);
check('settings · propriétaires mis à jour', $settingsA['owners'], ['Moi', 'Autre']);
check('settings · catégories mises à jour', count($settingsA['categories']), 3);
check('settings · affichage borné', $settingsA['display']['cover_size'], 400);
check('settings · vue liste', $settingsA['display']['view'], 'list');
check('settings · tri valeur', $settingsA['display']['sort'], 'value');
check('settings · sens croissant', $settingsA['display']['sort_dir'], 'asc');
check('settings · version', Settings::read($collA)['version'], 1);
check('settings · autres collections intactes', Settings::read($collB), Settings::normalize(Settings::defaults()));

$error = '';
try {
    Settings::remove('owner', '', null);
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}
check('settings · suppression vide', $error, 'Valeur obligatoire.');
$error = '';
try {
    Settings::remove('owner', 'Moi', 'Moi');
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}
check('settings · réaffectation identique', $error, 'La réaffectation doit viser un autre propriétaire ou une autre catégorie.');
$error = '';
try {
    Settings::remove('owner', 'Fantôme', 'Autre');
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}
check('settings · valeur absente', $error, 'Valeur introuvable dans cette collection.');
$error = '';
try {
    Settings::remove('category', 'Classiques', 'Inexistante');
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}
check('settings · réaffectation absente', $error, 'La réaffectation doit viser une valeur existante de la collection.');

$moved = Settings::remove('owner', 'Moi', 'Autre');
check('settings · propriétaire réaffecté', $moved['reassigned'], 2);
check('settings · propriétaire retiré', $moved['settings']['owners'], ['Autre']);
check('settings · album A1 propriétaire changé', Collection::find('album-a1')['owner'], 'Autre');
check('settings · album A3 inchangé', Collection::find('album-a3')['owner'], 'Autre');

$movedCategory = Settings::remove('category', 'Classiques', 'Rock / Pop');
check('settings · catégorie réaffectée', $movedCategory['reassigned'], 2);
check('settings · catégorie retirée', $movedCategory['settings']['categories'], ['Rock / Pop', 'Jazz / Soul']);
check('settings · album A2 catégorie changée', Collection::find('album-a2')['category'], 'Rock / Pop');

$cleared = Settings::remove('category', 'Rock / Pop', null);
check('settings · catégorie sans réaffectation', $cleared['reassigned'], 3);
check('settings · album sans catégorie', Collection::find('album-a1')['category'], null);
check('settings · album A3 sans catégorie', Collection::find('album-a3')['category'], null);

// Remettre des albums propres pour les tests suivants.
Store::collection()->write(['version' => 1, 'updated_at' => Text::nowIso(), 'albums' => [
    Collection::build([
        'id' => 'album-a1',
        'artist' => 'Artiste A',
        'album' => 'Album A Un',
        'year' => 1999,
        'owner' => 'Moi',
        'category' => 'Classiques',
        'media' => ['original' => 'orig-a.jpg', 'cover' => 'cover-a.jpg', 'thumb' => 'thumb-a.jpg'],
        'status' => Collection::VALIDATED,
    ]),
    Collection::build([
        'id' => 'album-a2',
        'artist' => 'Artiste A2',
        'album' => 'Album A Deux',
        'owner' => 'Moi',
        'category' => 'Rock / Pop',
        'media' => ['cover' => 'cover-b.png', 'thumb' => 'thumb-b.webp'],
    ]),
]]);
Settings::update(['owners' => ['Moi'], 'categories' => ['Classiques', 'Rock / Pop']]);

section('V2 · authentification');

Auth::refresh();
check('auth · aucune session au départ', Auth::user(), null);
check('auth · check sans session', Auth::check(), false);
check('auth · attempt mot de passe incorrect', Auth::attempt('admin2', 'MauvaisMotDePasse'), null);
check('auth · attempt compte inconnu', Auth::attempt('inconnu', 'MauvaisMotDePasse'), null);
$attemptA = Auth::attempt('admin2', 'MotDePasseAdmin1');
check('auth · attempt réussi', is_array($attemptA) ? ($attemptA['login'] ?? null) : null, 'admin2');
check('auth · compte actif par défaut', (bool) ($attemptA['active'] ?? false), true);
check('auth · verrouillage avant échecs', Auth::locked('admin2'), false);

Auth::login((array) $attemptA);
check('auth · session ouverte', Auth::check(), true);
check('auth · identifiant utilisateur', Auth::id(), (string) $userA['id']);
check('auth · collection de session', Auth::collectionId(), $collA);
check('auth · rôle administrateur', Auth::isAdmin(), true);
check('auth · changement de mot de passe non requis', Auth::mustChangePassword(), false);
check('auth · IA autorisée', Auth::aiEnabled(), true);
$afterLogin = (array) Users::find((string) $userA['id']);
checkTrue('auth · dernière connexion enregistrée', is_string($afterLogin['last_login_at'] ?? null) && $afterLogin['last_login_at'] !== '');

Auth::logout();
check('auth · déconnexion', Auth::user(), null);
check('auth · check après déconnexion', Auth::check(), false);

for ($i = 0; $i < 8; $i++) {
    Auth::recordFailure('verrouille');
}
check('auth · verrouillage après 8 échecs', Auth::locked('verrouille'), true);
check('auth · autre identifiant non verrouillé', Auth::locked('verrouille2'), false);
Auth::recordSuccess('verrouille');
check('auth · verrouillage levé après succès', Auth::locked('verrouille'), false);

check('auth · mot de passe trop court', expectError(static fn () => Auth::assertPassword('Court1', 'admin2')), 'Le mot de passe doit contenir au moins 10 caractères.');
check('auth · mot de passe identique au login', expectError(static fn () => Auth::assertPassword('Attention10', 'attention10')), 'Le mot de passe ne doit pas être identique à l\'identifiant.');
check('auth · mot de passe valide', expectError(static fn () => Auth::assertPassword('MotDePasseValide1', 'admin2')), null);

Auth::login((array) $attemptA);
check('auth · changement mot de passe actuel incorrect', expectError(static fn () => Auth::changePassword('MauvaisActuel1', 'NouveauMotDePasseA1')), 'Mot de passe actuel incorrect.');
check('auth · changement mot de passe nouveau trop court', expectError(static fn () => Auth::changePassword('MotDePasseAdmin1', 'Court1')), 'Le mot de passe doit contenir au moins 10 caractères.');
check('auth · changement mot de passe', expectError(static fn () => Auth::changePassword('MotDePasseAdmin1', 'NouveauMotDePasseA1')), null);
check('auth · session conservée après changement', Auth::check(), true);
check('auth · ancien mot de passe refusé', Auth::attempt('admin2', 'MotDePasseAdmin1'), null);
check('auth · nouveau mot de passe accepté', is_array(Auth::attempt('admin2', 'NouveauMotDePasseA1')), true);

Users::setPassword((string) $userA['id'], password_hash('MotDePasseAdmin1', PASSWORD_DEFAULT), false);
Auth::refresh();
check('auth · session invalidée après réinitialisation', Auth::user(), null);

Users::setPassword((string) $userB['id'], password_hash('MotDePasseAmi1', PASSWORD_DEFAULT), true);
$attemptB = (array) Auth::attempt('ami2', 'MotDePasseAmi1');
Auth::login($attemptB);
check('auth · mot de passe temporaire à changer', Auth::mustChangePassword(), true);
check('auth · rôle gestionnaire non admin', Auth::isAdmin(), false);
check('auth · changement temporaire sans mot de passe actuel', expectError(static fn () => Auth::changePassword(null, 'NouveauMotDePasseB1')), null);
check('auth · changement obligatoire levé', Auth::mustChangePassword(), false);
check('auth · session toujours ouverte', Auth::collectionId(), $collB);
Auth::logout();

Users::setPassword((string) $userB['id'], password_hash('MotDePasseAmi1', PASSWORD_DEFAULT), false);
$userA = (array) Users::find((string) $userA['id']);
$userB = (array) Users::find((string) $userB['id']);

Users::setActive((string) $userB['id'], false);
check('auth · compte désactivé refusé', Auth::attempt('ami2', 'MotDePasseAmi1'), null);
Users::setActive((string) $userB['id'], true);
$userB = (array) Users::find((string) $userB['id']);
check('auth · compte réactivé accepté', is_array(Auth::attempt('ami2', 'MotDePasseAmi1')), true);
check('auth · aucune session ouverte par attempt', Auth::user(), null);

section('V2 · quotas');

$defaults = Quota::defaults();
check('quota · reconnaissance illimitée par défaut', $defaults['recognition_per_month'], null);
check('quota · valorisation illimitée par défaut', $defaults['valuation_albums_per_month'], null);
check('quota · budget illimité par défaut', $defaults['budget_eur_per_month'], null);
check('quota · stockage illimité par défaut', $defaults['storage_mb'], null);
check('quota · IA reconnaissance active par défaut', $defaults['ai_recognition'], true);
check('quota · IA valorisation active par défaut', $defaults['ai_valuation'], true);
check('quota · pas de mode illimité par défaut', $defaults['unlimited'], false);

$clean = Quota::clean([
    'recognition_per_month' => ' 12 ',
    'valuation_albums_per_month' => '1,9',
    'budget_eur_per_month' => '0,5',
    'storage_mb' => 'illimité',
    'ai_recognition' => '0',
    'ai_valuation' => 'oui',
    'unlimited' => 'non',
    'inconnu' => 'ignoré',
]);
check('quota · reconnaissance entière nettoyée', $clean['recognition_per_month'], 12);
check('quota · valorisation entière tronquée', $clean['valuation_albums_per_month'], 1);
check('quota · budget décimal à virgule', $clean['budget_eur_per_month'], 0.5);
check('quota · stockage illimité', $clean['storage_mb'], null);
check('quota · IA reconnaissance désactivée', $clean['ai_recognition'], false);
check('quota · IA valorisation activée', $clean['ai_valuation'], true);
check('quota · mode illimité désactivé', $clean['unlimited'], false);
check('quota · clé inconnue ignorée', array_key_exists('inconnu', $clean), false);
check('quota · nombre négatif ramené à zéro', Quota::clean(['recognition_per_month' => -5])['recognition_per_month'], 0);
check('quota · texte non numérique = illimité', Quota::clean(['budget_eur_per_month' => 'abc'])['budget_eur_per_month'], null);
check('quota · budget arrondi à 4 décimales', Quota::clean(['budget_eur_per_month' => '1.234567'])['budget_eur_per_month'], 1.2346);
$kept = Quota::clean(['storage_mb' => 200], $clean);
check('quota · base existante conservée', [$kept['recognition_per_month'], $kept['ai_recognition'], $kept['storage_mb']], [12, false, 200]);

$unlimitedUser = ['ai_enabled' => true, 'quotas' => ['recognition_per_month' => 5, 'storage_mb' => 10, 'ai_recognition' => false, 'ai_valuation' => false, 'unlimited' => true]];
$unlimitedQuotas = Quota::forUser($unlimitedUser);
check('quota · compte illimité sans plafonds', [$unlimitedQuotas['recognition_per_month'], $unlimitedQuotas['valuation_albums_per_month'], $unlimitedQuotas['budget_eur_per_month'], $unlimitedQuotas['storage_mb']], [null, null, null, null]);
check('quota · compte illimité : IA rétablie', [$unlimitedQuotas['ai_recognition'], $unlimitedQuotas['ai_valuation']], [true, true]);
check('quota · compte illimité : IA autorisée', [Quota::aiAllowed($unlimitedUser, Quota::RECOGNITION), Quota::aiAllowed($unlimitedUser, Quota::VALUATION)], [true, true]);
check('quota · IA globale désactivée', Quota::aiAllowed(['ai_enabled' => false, 'quotas' => ['unlimited' => true]], Quota::RECOGNITION), false);

$limitedUser = ['ai_enabled' => true, 'quotas' => ['recognition_per_month' => 2, 'ai_valuation' => false]];
check('quota · IA reconnaissance autorisée', Quota::aiAllowed($limitedUser, Quota::RECOGNITION), true);
check('quota · IA valorisation interdite', Quota::aiAllowed($limitedUser, Quota::VALUATION), false);
check('quota · IA du compte coupée', expectError(static fn () => Quota::assertAi(['ai_enabled' => false], Quota::RECOGNITION), QuotaExceeded::class), "La fonctionnalité IA « reconnaissance des pochettes » n'est pas autorisée pour ce compte.");

$blockedValuation = null;
try {
    Quota::assertAi($limitedUser, Quota::VALUATION);
} catch (QuotaExceeded $error) {
    $blockedValuation = [$error->reason(), $error->getMessage(), $error->details()];
}
check('quota · refus détaillé de la valorisation', $blockedValuation, [
    'disabled',
    "La fonctionnalité IA « valorisation » n'est pas autorisée pour ce compte.",
    ['category' => 'valuation', 'resets_at' => null],
]);
check('quota · assertAi accepte une fonctionnalité autorisée', expectError(static fn () => Quota::assertAi($limitedUser, Quota::RECOGNITION)), null);

$collC = Text::uuid();
$userC = (array) Users::create('quota3', 'Quota V2', Users::MANAGER, $collC)['user'];
Collections::create('Collection C', (string) $userC['id'], $collC);
$userC = (array) Users::find((string) $userC['id']);
$now = gmmktime(12, 0, 0, 12, 25, 2026);

$reservation = Quota::reserve($userC, Quota::RECOGNITION, 1, $now);
check('quota · réservation préfixée par la collection', str_starts_with($reservation, $collC . ':'), true);
check('quota · collection de la réservation', Quota::collectionOf($reservation), $collC);
check('quota · réservation illisible sans collection', Quota::collectionOf('pas-de-collection'), null);

$statusC = Quota::status($userC, $now);
check('quota · mois du statut', $statusC['month'], '2026-12');
check('quota · remise à zéro du statut', $statusC['resets_at'], '2027-01-01T00:00:00+00:00');
check('quota · reconnaissance réservée comptée', $statusC['used']['recognitions'], 1);
check('quota · budget réservé compté', $statusC['used']['budget'], 0.02);
check('quota · statut sans limite', [$statusC['dimensions']['recognition']['limit'], $statusC['dimensions']['recognition']['percent'], $statusC['dimensions']['recognition']['reached']], [null, null, false]);
check('quota · dimension reconnaissance', [$statusC['dimensions']['recognition']['key'], $statusC['dimensions']['recognition']['label'], $statusC['dimensions']['recognition']['unit']], ['recognitions', 'Reconnaissances', 'reconnaissances']);
check('quota · remise à zéro de la dimension', $statusC['dimensions']['recognition']['resets_at'], '2027-01-01T00:00:00+00:00');
check('quota · stockage sans remise à zéro', $statusC['dimensions']['storage']['resets_at'], null);
check('quota · stockage en mégaoctets', [$statusC['dimensions']['storage']['currency'], $statusC['dimensions']['storage']['unit']], [false, 'Mo']);
check('quota · budget en devise', $statusC['dimensions']['budget']['currency'], true);
check('quota · note d\'estimation du budget', $statusC['estimate_note'], "Le budget comparé est une estimation calculée d'après les tarifs configurés et les tokens renvoyés par l'API.");
check('quota · IA du statut', $statusC['ai'], ['recognition' => true, 'valuation' => true]);

Quota::release($reservation);
$released = Quota::status($userC, $now);
check('quota · réservation libérée', [$released['used']['recognitions'], $released['used']['budget']], [0, 0.0]);
check('quota · dimension reconnaissance revenue à zéro', [$released['dimensions']['recognition']['used'], $released['dimensions']['budget']['used']], [0.0, 0.0]);

Users::setQuotas((string) $userC['id'], ['recognition_per_month' => 1, 'valuation_albums_per_month' => 2, 'budget_eur_per_month' => 1, 'storage_mb' => 1]);
$userC = (array) Users::find((string) $userC['id']);
$resRecognition = Quota::reserve($userC, Quota::RECOGNITION, 1, $now);
$dimRecognition = Quota::status($userC, $now)['dimensions']['recognition'];
check('quota · dimension à saturation', [$dimRecognition['used'], $dimRecognition['limit'], $dimRecognition['remaining'], $dimRecognition['percent'], $dimRecognition['reached'], $dimRecognition['near']], [1.0, 1.0, 0.0, 100, true, true]);
$overRecognition = null;
try {
    Quota::reserve($userC, Quota::RECOGNITION, 1, $now);
} catch (QuotaExceeded $error) {
    $overRecognition = [$error->reason(), $error->getMessage(), $error->details()];
}
check('quota · reconnaissance dépassée', $overRecognition, [
    'recognition',
    'Quota mensuel atteint (reconnaissances) : 1 sur 1. Nouvelle remise à zéro le 1 janvier 2027 à 00:00 UTC.',
    ['category' => 'recognition', 'limit' => 1.0, 'requested' => 1.0, 'resets_at' => '2027-01-01T00:00:00+00:00'],
]);
Quota::release($resRecognition);

$resValuation = Quota::reserve($userC, Quota::VALUATION, 2, $now);
check('quota · lot de valorisation réservé', Quota::collectionOf($resValuation), $collC);
$overValuation = null;
try {
    Quota::reserve($userC, Quota::VALUATION, 1, $now);
} catch (QuotaExceeded $error) {
    $overValuation = [$error->reason(), $error->getMessage()];
}
check('quota · valorisation dépassée', $overValuation, ['valuation', 'Quota mensuel atteint (albums valorisés) : 2 sur 2. Nouvelle remise à zéro le 1 janvier 2027 à 00:00 UTC.']);
$dimValuation = Quota::status($userC, $now)['dimensions']['valuation'];
check('quota · dimension valorisation', [$dimValuation['used'], $dimValuation['remaining'], $dimValuation['percent'], $dimValuation['near']], [2.0, 0.0, 100, true]);
Quota::release($resValuation);

Users::setQuotas((string) $userC['id'], ['recognition_per_month' => null, 'budget_eur_per_month' => 0.02]);
$userC = (array) Users::find((string) $userC['id']);
$resBudget = Quota::reserve($userC, Quota::RECOGNITION, 1, $now);
$dimBudget = Quota::status($userC, $now)['dimensions']['budget'];
check('quota · budget à saturation', [$dimBudget['used'], $dimBudget['limit'], $dimBudget['percent'], $dimBudget['reached'], $dimBudget['near'], $dimBudget['currency']], [0.02, 0.02, 100, true, true, true]);
$overBudget = null;
try {
    Quota::reserve($userC, Quota::RECOGNITION, 1, $now);
} catch (QuotaExceeded $error) {
    $overBudget = [$error->reason(), $error->getMessage(), $error->details()];
}
check('quota · budget dépassé', $overBudget, [
    'budget',
    'Quota mensuel atteint (budget mensuel estimé) : 0,02 € sur 0,02 €. Nouvelle remise à zéro le 1 janvier 2027 à 00:00 UTC.',
    ['category' => 'budget', 'limit' => 0.02, 'requested' => 0.02, 'resets_at' => '2027-01-01T00:00:00+00:00'],
]);
Quota::release($resBudget);

Users::setQuotas((string) $userC['id'], ['budget_eur_per_month' => 0.024]);
$userC = (array) Users::find((string) $userC['id']);
$resNear = Quota::reserve($userC, Quota::RECOGNITION, 1, $now);
$dimNear = Quota::status($userC, $now)['dimensions']['budget'];
check('quota · budget proche de la limite', [$dimNear['used'], $dimNear['percent'], $dimNear['reached'], $dimNear['near']], [0.02, 83, false, true]);
Quota::release($resNear);

$usedMb = Quota::storageUsedMb($collC);
checkTrue('quota · stockage de la collection mesuré', $usedMb > 0);
check('quota · stockage illisible', Quota::storageUsedMb('invalide'), 0.0);
check('quota · stockage sous la limite', expectError(static fn () => Quota::assertStorage($userC)), null);
$storageError = null;
try {
    Quota::assertStorage($userC, 3 * 1048576);
} catch (QuotaExceeded $error) {
    $storageError = [$error->reason(), $error->getMessage(), $error->details()];
}
check('quota · stockage dépassé', $storageError, [
    'storage',
    sprintf('Espace de stockage insuffisant : %.1f Mo utilisés sur %s Mo autorisés.', $usedMb, '1'),
    ['category' => 'storage', 'limit' => 1.0, 'used' => round($usedMb + 3, 3), 'resets_at' => null],
]);

check('quota · nombre formaté zéro', Quota::number(0.0), '0');
check('quota · nombre formaté décimal', Quota::number(1.5), '1,5');
check('quota · nombre formaté milliers', Quota::number(1234.56), '1 234,56');

$nextMonth = gmmktime(12, 0, 0, 1, 15, 2027);
$statusNext = Quota::status($userC, $nextMonth);
check('quota · compteurs remis à zéro au nouveau mois', [$statusNext['month'], $statusNext['used']['recognitions'], $statusNext['used']['valuations'], $statusNext['used']['budget']], ['2027-01', 0, 0, 0.0]);
check('quota · remise à zéro suivante', $statusNext['resets_at'], '2027-02-01T00:00:00+00:00');
check('quota · dimension remise à zéro suivante', $statusNext['dimensions']['budget']['resets_at'], '2027-02-01T00:00:00+00:00');

// --- V2 · consommation réelle et quotas -----------------------------------

section('V2 · consommation');

$resRec = Quota::reserve($userC, Quota::RECOGNITION, 1, $now);
check('usage · réservation de reconnaissance accordée', str_starts_with($resRec, $collC . ':'), true);

Usage::record(Usage::RECOGNITION, [
    'provider' => 'deepseek',
    'model' => 'deepseek-flash',
    'requests' => 1,
    'albums' => 1,
    'success' => true,
    'prompt_tokens' => 1000,
    'completion_tokens' => 100,
    'cache_hit_tokens' => 40,
    'cost_usd' => 0.005,
    'rate' => 'peak',
    'at' => '2026-12-05T09:00:00Z',
], $resRec);

$usageC = Usage::forCollection($collC);
$recMonth = $usageC['months']['2026-12'][Usage::RECOGNITION] ?? [];
check('usage · reconnaissance comptée', [$recMonth['requests'] ?? null, $recMonth['albums'] ?? null, $recMonth['success'] ?? null, $recMonth['failed'] ?? null], [1, 1, 1, 0]);
check('usage · tokens conservés', [$recMonth['prompt_tokens'] ?? null, $recMonth['completion_tokens'] ?? null, $recMonth['cache_hit_tokens'] ?? null], [1000, 100, 40]);
check('usage · coût estimé en dollars et en euros', [$recMonth['cost_usd'] ?? null, $recMonth['cost_eur'] ?? null], [0.005, Pricing::toEur(0.005)]);
check('usage · modèle utilisé', $recMonth['models'] ?? [], ['deepseek-flash' => 1]);
check('usage · réservation consommée', $usageC['reservations'], []);

$statusUsed = Quota::status($userC, $now);
check('usage · reconnaissance consommée dans le quota', $statusUsed['used']['recognitions'], 1);
check('usage · budget consommé dans le quota', $statusUsed['used']['budget'], Pricing::toEur(0.005));

$resVal = Quota::reserve($userC, Quota::VALUATION, 2, $now);
Usage::record(Usage::VALUATION, [
    'provider' => 'deepseek',
    'model' => 'deepseek-flash',
    'requests' => 1,
    'albums' => 2,
    'success' => true,
    'cost_usd' => 0.0394,
    'at' => '2026-12-06T09:00:00Z',
], $resVal);
$usageC = Usage::forCollection($collC);
$valMonth = $usageC['months']['2026-12'][Usage::VALUATION] ?? [];
check('usage · lot de valorisation distingué', [$valMonth['requests'] ?? null, $valMonth['albums'] ?? null, $valMonth['success'] ?? null, $valMonth['cost_usd'] ?? null], [1, 2, 1, 0.0394]);
check('usage · valorisation sans tokens d\'image', [$valMonth['prompt_tokens'] ?? null, $valMonth['completion_tokens'] ?? null], [0, 0]);

$statusSpent = Quota::status($userC, $now);
check('usage · valorisations comptées par album', $statusSpent['used']['valuations'], 2);
check('usage · budget cumulé', $statusSpent['used']['budget'], Pricing::toEur(0.0444));

$overSpent = null;
try {
    Quota::reserve($userC, Quota::RECOGNITION, 1, $now);
} catch (QuotaExceeded $error) {
    $overSpent = [$error->reason(), $error->getMessage(), $error->details()];
}
check('usage · budget dépassé par la consommation réelle', $overSpent, [
    'budget',
    'Quota mensuel atteint (budget mensuel estimé) : 0,04 € sur 0,02 €. Nouvelle remise à zéro le 1 janvier 2027 à 00:00 UTC.',
    ['category' => 'budget', 'limit' => 0.024, 'requested' => 0.02, 'resets_at' => '2027-01-01T00:00:00+00:00'],
]);

$overSpentVal = null;
try {
    Quota::reserve($userC, Quota::VALUATION, 1, $now);
} catch (QuotaExceeded $error) {
    $overSpentVal = [$error->reason(), $error->getMessage()];
}
check('usage · valorisation dépassée par la consommation réelle', $overSpentVal, ['valuation', 'Quota mensuel atteint (albums valorisés) : 2 sur 2. Nouvelle remise à zéro le 1 janvier 2027 à 00:00 UTC.']);

$statusNewMonth = Quota::status($userC, $nextMonth);
check('usage · consommation du mois précédent ignorée', [$statusNewMonth['used']['recognitions'], $statusNewMonth['used']['valuations'], $statusNewMonth['used']['budget']], [0, 0, 0.0]);

$resFail = Quota::reserve($userC, Quota::RECOGNITION, 1, $nextMonth);
Usage::record(Usage::RECOGNITION, [
    'provider' => 'deepseek',
    'model' => 'deepseek-flash',
    'requests' => 1,
    'albums' => 0,
    'success' => false,
    'cost_usd' => 0.0,
    'at' => '2027-01-10T09:00:00Z',
], $resFail);
$usageJan = Usage::forCollection($collC)['months']['2027-01'][Usage::RECOGNITION] ?? [];
check('usage · échec enregistré sans album', [$usageJan['requests'] ?? null, $usageJan['albums'] ?? null, $usageJan['success'] ?? null, $usageJan['failed'] ?? null], [1, 0, 0, 1]);
check('usage · échec sans coût', (float) ($usageJan['cost_usd'] ?? -1), 0.0);

// --- V2 · journal de consommation -----------------------------------------

section('V2 · journal');

Context::set($collB);
$blank = Usage::blank(Usage::RECOGNITION);
check('journal · compteur vierge', array_keys($blank), ['key', 'label', 'requests', 'albums', 'prompt_tokens', 'completion_tokens', 'cache_hit_tokens', 'cost_usd', 'cost_eur', 'success', 'failed', 'models', 'last_at', 'last_cost_usd']);
check('journal · valeurs du compteur vierge', [$blank['key'], $blank['label'], $blank['requests'], $blank['cost_usd'], $blank['models'], $blank['last_at']], ['recognition', 'Reconnaissance', 0, 0.0, [], null]);
check('journal · libellé inconnu', Usage::blank('autre')['label'], 'Autre');

$acc = Usage::accumulate(Usage::blank(Usage::RECOGNITION), [
    'requests' => 2,
    'albums' => 2,
    'success' => true,
    'prompt_tokens' => 500,
    'completion_tokens' => 50,
    'cache_hit_tokens' => 10,
    'cost_usd' => 0.01,
    'at' => '2026-11-02T10:00:00Z',
    'model' => 'deepseek-flash',
]);
check('journal · cumul réussi', [$acc['requests'], $acc['albums'], $acc['prompt_tokens'], $acc['completion_tokens'], $acc['cache_hit_tokens'], $acc['success'], $acc['failed'], $acc['models']], [2, 2, 500, 50, 10, 2, 0, ['deepseek-flash' => 2]]);
check('journal · dernier appel et coût', [$acc['last_at'], $acc['last_cost_usd'], $acc['cost_eur']], ['2026-11-02T10:00:00Z', 0.01, Pricing::toEur(0.01)]);
$accFail = Usage::accumulate($acc, ['requests' => 0, 'albums' => 0, 'success' => false, 'cost_usd' => 0.0, 'at' => '2026-11-01T10:00:00Z']);
check('journal · échec cumulé sans écraser le dernier appel', [$accFail['success'], $accFail['failed'], $accFail['last_at']], [2, 1, '2026-11-02T10:00:00Z']);
check('journal · compteur vide', Usage::summarize([])['total'], ['key' => 'total', 'label' => 'Total', 'requests' => 0, 'albums' => 0, 'prompt_tokens' => 0, 'completion_tokens' => 0, 'cache_hit_tokens' => 0, 'cost_usd' => 0.0, 'cost_eur' => 0.0, 'success' => 0, 'failed' => 0, 'models' => [], 'last_at' => null, 'last_cost_usd' => 0.0]);

Usage::record(Usage::RECOGNITION, ['provider' => 'deepseek', 'model' => 'deepseek-flash', 'requests' => 1, 'albums' => 1, 'prompt_tokens' => 1200, 'completion_tokens' => 120, 'cache_hit_tokens' => 200, 'cost_usd' => 0.0032, 'rate' => 'off-peak', 'at' => '2026-11-02T10:00:00Z']);
Usage::record(Usage::VALUATION, ['provider' => 'deepseek', 'model' => 'deepseek-flash', 'requests' => 2, 'albums' => 5, 'prompt_tokens' => 4000, 'completion_tokens' => 400, 'cost_usd' => 0.012, 'at' => '2026-12-03T11:00:00Z']);
Usage::record(Usage::RECOGNITION, ['success' => false, 'requests' => 0, 'albums' => 0, 'cost_usd' => 0.0, 'at' => '2026-12-04T11:00:00Z']);
Usage::record('inconnue', []);
check('journal · catégorie inconnue ignorée', count(Usage::entries()), 3);

$reportNov = Usage::report('2026-11', $now);
check('journal · mois demandé', [$reportNov['month'], $reportNov['created_at']], ['2026-11', '2026-11-02T10:00:00Z']);
check('journal · reconnaissance du mois', [$reportNov['month_summary']['categories']['recognition']['requests'], $reportNov['month_summary']['categories']['recognition']['albums'], $reportNov['month_summary']['categories']['recognition']['cost_usd']], [1, 1, 0.0032]);
check('journal · valorisation vierge sur le mois', $reportNov['month_summary']['categories']['valuation']['requests'], 0);
check('journal · total du mois', [$reportNov['month_summary']['total']['key'], $reportNov['month_summary']['total']['label'], $reportNov['month_summary']['total']['requests'], $reportNov['month_summary']['total']['cost_usd']], ['total', 'Total', 1, 0.0032]);
check('journal · cumul depuis la création', [$reportNov['all_time']['total']['requests'], $reportNov['all_time']['total']['albums'], $reportNov['all_time']['total']['cost_usd']], [3, 6, 0.0152]);
check('journal · historique décroissant', array_map(static fn (array $row): string => $row['label'], $reportNov['history']), ['2026-12', '2026-11']);
check('journal · premier mois de l\'historique', [$reportNov['history'][0]['requests'], $reportNov['history'][0]['albums'], $reportNov['history'][0]['cost_usd']], [2, 5, 0.012]);
check('journal · note d\'estimation', $reportNov['estimate_note'], "Montants estimés à partir des tarifs configurés et des tokens renvoyés par l'API : ce ne sont pas des montants facturés.");

$reportDec = Usage::report(null, $now);
check('journal · mois courant par défaut', $reportDec['month'], '2026-12');
check('journal · échec compté dans le mois courant', [$reportDec['month_summary']['categories']['recognition']['success'], $reportDec['month_summary']['categories']['recognition']['failed']], [0, 1]);
check('journal · valorisation du mois courant', [$reportDec['month_summary']['categories']['valuation']['requests'], $reportDec['month_summary']['categories']['valuation']['albums'], $reportDec['month_summary']['categories']['valuation']['success']], [2, 5, 2]);
check('journal · mois invalide ramené au mois courant', Usage::report('2026-13', $now)['month'], '2026-12');
check('journal · mois inconnu sans consommation', Usage::report('2025-01', $now)['month_summary']['total']['requests'], 0);

$summaryB = Usage::summary();
check('journal · synthèse par catégorie', [$summaryB['categories']['recognition']['requests'], $summaryB['categories']['recognition']['failed'], $summaryB['categories']['valuation']['requests'], $summaryB['categories']['valuation']['albums']], [1, 1, 2, 5]);
check('journal · synthèse totale', [$summaryB['total']['key'], $summaryB['total']['label'], $summaryB['total']['requests'], $summaryB['total']['albums'], $summaryB['total']['last_at'], $summaryB['total']['last_cost_usd']], ['total', 'Total', 3, 6, '2026-12-04T11:00:00Z', 0.012]);

check('journal · mois d\'une date ISO', Usage::monthOf('2026-11-02T10:00:00Z'), '2026-11');
check('journal · remise à zéro du mois', Usage::resetsAt($now), '2027-01-01T00:00:00+00:00');
check('journal · remise à zéro en décembre', Usage::resetsAt(gmmktime(12, 0, 0, 12, 5, 2027)), '2028-01-01T00:00:00+00:00');
check('journal · collection sans journal', Usage::forCollection(Text::uuid()), ['months' => [], 'totals' => [], 'reservations' => [], 'created_at' => '']);

$usageStore = Store::inCollection($collB, 'usage');
$dataB = $usageStore->read();
$manyEntries = [];
for ($i = 0; $i < 105; $i++) {
    $manyEntries[] = ['category' => 'recognition', 'at' => '2025-01-01T00:00:00Z', 'requests' => 1, 'albums' => 1, 'success' => true, 'cost_usd' => 0.0];
}
$dataB['entries'] = $manyEntries;
$usageStore->write($dataB);
Usage::record(Usage::RECOGNITION, ['at' => '2026-12-20T08:00:00Z', 'cost_usd' => 0.001]);
$capped = Usage::entries();
check('journal · journal détaillé plafonné', [count($capped), $capped[0]['at'], $capped[99]['at']], [100, '2025-01-01T00:00:00Z', '2026-12-20T08:00:00Z']);
check('journal · agrégats conservés après plafonnement', Usage::forCollection($collB)['months']['2026-12']['recognition']['requests'], 1);

// --- Export -----------------------------------------------------------------

section('V2 · export');

Context::set($collA);
$payloadAnon = Export::payload();
check('export · format', [$payloadAnon['format'], $payloadAnon['version']], ['vinyle-backup', 2]);
check('export · nom de l\'application', $payloadAnon['app'], Config::get('app.name', 'Mes vinyles'));
checkTrue('export · date ISO', (bool) preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $payloadAnon['exported_at']));
check('export · métadonnées sans session', $payloadAnon['collection'], ['name' => '', 'created_at' => '']);
check('export · clés des réglages', array_keys($payloadAnon['settings']), ['owners', 'categories', 'styles', 'display']);
check('export · propriétaires exportés', $payloadAnon['settings']['owners'], ['Moi']);
check('export · catégories exportées', $payloadAnon['settings']['categories'], ['Classiques', 'Rock / Pop']);
check('export · clés des statistiques', array_keys($payloadAnon['usage']), ['month', 'month_summary', 'all_time', 'history']);
check('export · albums exportés', array_map(static fn (array $a): string => (string) $a['id'], $payloadAnon['albums']), ['album-a1', 'album-a2']);
$encodedAnon = Export::encode($payloadAnon);
check('export · aucun mot de passe', str_contains($encodedAnon, 'password') || str_contains($encodedAnon, 'MotDePasse'), false);
check('export · aucune clé API', str_contains($encodedAnon, 'api_key') || str_contains($encodedAnon, 'apiKey') || str_contains($encodedAnon, 'secret'), false);
check('export · identifiant de compte absent', str_contains($encodedAnon, (string) $userA['id']) || str_contains($encodedAnon, 'admin2'), false);

Auth::login((array) Auth::attempt('admin2', 'MotDePasseAdmin1'));
Context::set($collA);
$payloadAuth = Export::payload();
$collectionA = (array) Collections::find($collA);
check('export · nom de la collection', $payloadAuth['collection'], ['name' => 'Collection A', 'created_at' => (string) $collectionA['created_at']]);

$rootA = Context::dir($collA);
check('export · médias originaux listés', array_keys(Export::listMedia($rootA, 'originals')), ['orig-a.jpg']);
$coversList = array_keys(Export::listMedia($rootA, 'covers'));
sort($coversList);
check('export · pochettes listées', $coversList, ['cover-a.jpg', 'cover-b.png']);
check('export · type de média inconnu', Export::listMedia($rootA, 'autre'), []);
check('export · répertoire de médias absent', Export::listMedia($sandbox3 . '/absent', 'covers'), []);

$outsideFile = $sandbox3 . '/outside-secret.jpg';
file_put_contents($outsideFile, 'secret');
@unlink($rootA . '/media/covers/evil.jpg');
@symlink($outsideFile, $rootA . '/media/covers/evil.jpg');
file_put_contents($rootA . '/media/covers/mauvais nom.jpg', $jpg);
$filteredCovers = array_keys(Export::listMedia($rootA, 'covers'));
sort($filteredCovers);
check('export · lien symbolique et nom invalide exclus', $filteredCovers, ['cover-a.jpg', 'cover-b.png']);
@unlink($rootA . '/media/covers/evil.jpg');
@unlink($rootA . '/media/covers/mauvais nom.jpg');
@unlink($outsideFile);
check('export · pochettes nettoyées', count(Export::listMedia($rootA, 'covers')), 2);

$filesFull = Export::files(true);
$keysFull = array_keys($filesFull);
sort($keysFull);
check('export · fichiers ZIP complets', $keysFull, [
    'collection.json',
    'manifest.json',
    'media/covers/cover-a.jpg',
    'media/covers/cover-b.png',
    'media/originals/orig-a.jpg',
    'media/thumbs/thumb-a.jpg',
    'media/thumbs/thumb-b.webp',
    'settings.json',
    'usage.json',
]);
$manifestFull = json_decode((string) $filesFull['manifest.json']['data'], true);
check('export · manifeste complet', [
    $manifestFull['format'],
    $manifestFull['version'],
    $manifestFull['collection_name'],
    $manifestFull['albums'],
    $manifestFull['includes_originals'],
], ['vinyle-backup', 2, 'Collection A', 2, true]);
check('export · chemin du média original', $filesFull['media/originals/orig-a.jpg']['path'], $rootA . '/media/originals/orig-a.jpg');
$collectionData = json_decode((string) $filesFull['collection.json']['data'], true);
check('export · albums dans collection.json', array_map(static fn (array $a): string => (string) $a['id'], (array) $collectionData['albums']), ['album-a1', 'album-a2']);
check('export · réglages dans settings.json', json_decode((string) $filesFull['settings.json']['data'], true), Settings::read());
$usageData = json_decode((string) $filesFull['usage.json']['data'], true);
check('export · statistiques dans usage.json', array_keys((array) $usageData), ['month', 'month_summary', 'all_time', 'history']);
$blobFull = $encodedAnon . $filesFull['manifest.json']['data'] . $filesFull['collection.json']['data'] . $filesFull['settings.json']['data'] . $filesFull['usage.json']['data'];
check('export · fichiers sans secret', str_contains($blobFull, 'password') || str_contains($blobFull, 'api_key') || str_contains($blobFull, 'admin2'), false);

$filesNoOriginals = Export::files(false);
$keysNoOriginals = array_keys($filesNoOriginals);
sort($keysNoOriginals);
check('export · originaux exclus', $keysNoOriginals, [
    'collection.json',
    'manifest.json',
    'media/covers/cover-a.jpg',
    'media/covers/cover-b.png',
    'media/thumbs/thumb-a.jpg',
    'media/thumbs/thumb-b.webp',
    'settings.json',
    'usage.json',
]);
$manifestLight = json_decode((string) $filesNoOriginals['manifest.json']['data'], true);
check('export · manifeste sans originaux', [$manifestLight['albums'], $manifestLight['includes_originals']], [2, false]);

$exportZip = $sandbox3 . '/export-light.zip';
Zip::write($exportZip, $filesNoOriginals);
$inspectZip = new ZipArchive();
check('export · archive ZIP générée', $inspectZip->open($exportZip), true);
$entries = [];
for ($i = 0; $i < $inspectZip->numFiles; $i++) {
    $entries[] = (string) $inspectZip->getNameIndex($i);
}
$inspectZip->close();
sort($entries);
check('export · contenu de l\'archive ZIP', $entries, $keysNoOriginals);

// --- V2 · restauration ----------------------------------------------------

section('V2 · restauration');

$restoreFullZip = $sandbox3 . '/restore-source.zip';
Zip::write($restoreFullZip, $filesFull);

$restoreFile = static function (string $zip, int $error = UPLOAD_ERR_OK, int $size = -1) use ($sandbox3): array {
    return [
        'name' => 'sauvegarde.zip',
        'tmp_name' => $zip,
        'size' => $size < 0 ? (int) filesize($zip) : $size,
        'error' => $error,
    ];
};
$restoreCheck = static function (string $zip) use ($restoreFile): array {
    return Restore::check($restoreFile($zip));
};
$restoreFailure = static function (string $zip) use ($restoreFile): ?string {
    try {
        Restore::check($restoreFile($zip));
    } catch (Throwable $error) {
        return $error instanceof RuntimeException ? $error->getMessage() : get_class($error) . ' : ' . $error->getMessage();
    }

    return null;
};

check(
    'restauration · aucun fichier',
    expectError(static fn () => Restore::check(['name' => '', 'tmp_name' => '', 'size' => 0, 'error' => UPLOAD_ERR_NO_FILE]), RuntimeException::class),
    'Aucune archive sélectionnée.'
);
check(
    'restauration · archive trop lourde (INI)',
    expectError(static fn () => Restore::check($restoreFile($exportZip, UPLOAD_ERR_INI_SIZE, 10)), RuntimeException::class),
    'Archive trop volumineuse pour le serveur.'
);
check(
    'restauration · envoi partiel',
    expectError(static fn () => Restore::check($restoreFile($exportZip, UPLOAD_ERR_PARTIAL, 10)), RuntimeException::class),
    'Envoi incomplet : réessayez.'
);
check(
    'restauration · fichier introuvable',
    expectError(static fn () => Restore::check($restoreFile('', UPLOAD_ERR_OK, 0)), RuntimeException::class),
    'Archive introuvable.'
);
check(
    'restauration · chemin inexistant',
    expectError(static fn () => Restore::check($restoreFile($sandbox3 . '/absent.zip', UPLOAD_ERR_OK, 0)), RuntimeException::class),
    'Archive introuvable.'
);

$emptyZip = $sandbox3 . '/empty.zip';
file_put_contents($emptyZip, '');
check(
    'restauration · archive vide',
    expectError(static fn () => Restore::check($restoreFile($emptyZip, UPLOAD_ERR_OK, 0)), RuntimeException::class),
    'Archive vide.'
);

$textZip = $sandbox3 . '/notes.txt';
file_put_contents($textZip, 'bonjour');
check(
    'restauration · format non reconnu',
    expectError(static fn () => Restore::check($restoreFile($textZip, UPLOAD_ERR_OK, 7)), RuntimeException::class),
    'Format non reconnu : archive ZIP attendue.'
);

$prepared = $restoreCheck($restoreFullZip);
check('restauration · jeton 32 hexadécimaux', preg_match('/^[a-f0-9]{32}$/', (string) $prepared['token']), 1);
check('restauration · format du rapport', [$prepared['format'], $prepared['version']], [Export::FORMAT, Export::VERSION]);
check('restauration · collection du rapport', [$prepared['collection_name'], $prepared['collection_id']], ['Collection A', $collA]);
check('restauration · albums du rapport', [$prepared['album_count'], $prepared['albums']], [2, 2]);
check('restauration · originaux inclus', $prepared['includes_originals'], true);
check('restauration · médias du rapport', $prepared['media'], ['originals' => 1, 'covers' => 2, 'thumbs' => 2]);
check('restauration · tailles des médias', $prepared['media_bytes'], ['originals' => 304, 'covers' => 612, 'thumbs' => 616]);
check('restauration · réglages du rapport', $prepared['settings'], ['owners' => 1, 'categories' => 2, 'styles' => 0]);
check('restauration · conséquences annoncées', $prepared['consequences'], [
    'Tous les albums, réglages et médias actuels de votre collection seront remplacés.',
    'Vos comptes, rôles, quotas et autorisations ne sont pas concernés.',
    'Vos statistiques de consommation API sont conservées telles quelles.',
    'Une sauvegarde de sécurité de la collection actuelle est créée avant remplacement.',
]);
checkTrue(
    'restauration · horodatages du rapport',
    is_string($prepared['created_at'] ?? null) && $prepared['created_at'] !== ''
    && is_string($prepared['expires_at'] ?? null) && $prepared['expires_at'] !== ''
);
$tokenArchive = Config::path('tmp') . '/restore/' . $prepared['token'] . '.zip';
$tokenReport = Config::path('tmp') . '/restore/' . $prepared['token'] . '.json';
checkTrue('restauration · archive temporaire conservée', is_file($tokenArchive));
checkTrue('restauration · rapport temporaire conservé', is_file($tokenReport));

// Archives hostiles et invalides

$goodManifest = ['data' => json_encode([
    'format' => Export::FORMAT,
    'version' => Export::VERSION,
    'collection_name' => 'Collection A',
    'albums' => 0,
    'includes_originals' => false,
], JSON_UNESCAPED_UNICODE)];
$goodCollection = ['data' => json_encode(['version' => 1, 'updated_at' => Text::nowIso(), 'albums' => []])];
$badArchive = static function (array $files) use ($sandbox3): string {
    $path = $sandbox3 . '/bad-' . bin2hex(random_bytes(4)) . '.zip';
    Zip::write($path, $files);

    return $path;
};
$hostile = [
    'chemin parent' => [
        ['../evil.txt' => ['data' => 'x'], 'manifest.json' => $goodManifest, 'collection.json' => $goodCollection],
        'Chemin non autorisé dans l’archive : ../evil.txt',
    ],
    'chemin absolu' => [
        ['/leading.txt' => ['data' => 'x'], 'manifest.json' => $goodManifest, 'collection.json' => $goodCollection],
        'Chemin non autorisé dans l’archive.',
    ],
    'antislash' => [
        ['a\\b.txt' => ['data' => 'x'], 'manifest.json' => $goodManifest, 'collection.json' => $goodCollection],
        'Chemin non autorisé dans l’archive.',
    ],
    'segment vide' => [
        ['media//x.jpg' => ['data' => 'x'], 'manifest.json' => $goodManifest, 'collection.json' => $goodCollection],
        'Chemin non autorisé dans l’archive : media//x.jpg',
    ],
    'segment point' => [
        ['media/./x.jpg' => ['data' => 'x'], 'manifest.json' => $goodManifest, 'collection.json' => $goodCollection],
        'Chemin non autorisé dans l’archive : media/./x.jpg',
    ],
    'fichier hors dossier' => [
        ['hello.txt' => ['data' => 'x'], 'manifest.json' => $goodManifest, 'collection.json' => $goodCollection],
        'Fichier non autorisé dans l’archive : hello.txt',
    ],
    'type de média inconnu' => [
        ['media/autre/x.jpg' => ['data' => 'x'], 'manifest.json' => $goodManifest, 'collection.json' => $goodCollection],
        'Média non autorisé dans l’archive : media/autre/x.jpg',
    ],
    'extension non autorisée' => [
        ['media/covers/x.svg' => ['data' => 'x'], 'manifest.json' => $goodManifest, 'collection.json' => $goodCollection],
        'Format de média non autorisé : media/covers/x.svg',
    ],
    'manifeste manquant' => [
        ['collection.json' => $goodCollection],
        'Sauvegarde incomplète : manifest.json manquant.',
    ],
    'format inconnu' => [
        ['manifest.json' => ['data' => json_encode(['format' => 'autre', 'version' => 1])], 'collection.json' => $goodCollection],
        'Format de sauvegarde non reconnu.',
    ],
    'version future' => [
        ['manifest.json' => ['data' => json_encode(['format' => Export::FORMAT, 'version' => 99])], 'collection.json' => $goodCollection],
        'Version de sauvegarde non prise en charge.',
    ],
    'collection manquante' => [
        ['manifest.json' => $goodManifest],
        'Sauvegarde incomplète : collection.json manquant.',
    ],
    'albums non listés' => [
        ['manifest.json' => $goodManifest, 'collection.json' => ['data' => json_encode(['albums' => 'oops'])]],
        'Structure des albums invalide.',
    ],
    'album non tableau' => [
        ['manifest.json' => $goodManifest, 'collection.json' => ['data' => json_encode(['albums' => ['oops']])]],
        'Album invalide à la position 1.',
    ],
    'identifiant invalide' => [
        ['manifest.json' => $goodManifest, 'collection.json' => ['data' => json_encode(['albums' => [['id' => '../x']]])]],
        'Identifiant d’album invalide à la position 1.',
    ],
    'identifiant en double' => [
        ['manifest.json' => $goodManifest, 'collection.json' => ['data' => json_encode(['albums' => [['id' => 'dup'], ['id' => 'dup']]])]],
        'Identifiant d’album en double : dup',
    ],
    'référence média invalide' => [
        ['manifest.json' => $goodManifest, 'collection.json' => ['data' => json_encode(['albums' => [['id' => 'ok1', 'media' => ['cover' => '../../x.jpg']]]])]],
        'Référence média invalide dans l’album ok1.',
    ],
    'JSON illisible' => [
        ['manifest.json' => ['data' => '{oops'], 'collection.json' => $goodCollection],
        'JSON invalide : manifest.json',
    ],
    'réglages illisibles' => [
        [
            'manifest.json' => $goodManifest,
            'collection.json' => $goodCollection,
            'settings.json' => ['data' => json_encode('texte')],
        ],
        'JSON invalide : settings.json',
    ],
];
foreach ($hostile as $label => [$files, $expected]) {
    check('restauration · archive refusée (' . $label . ')', $restoreFailure($badArchive($files)), $expected);
}

// Erreurs de validation de la restauration

check(
    'restauration · jeton invalide',
    expectError(static fn () => Restore::apply('zzz', 'RESTAURER'), RuntimeException::class),
    'Demande de restauration invalide.'
);
check(
    'restauration · confirmation absente',
    expectError(static fn () => Restore::apply((string) $prepared['token'], ''), RuntimeException::class),
    'Confirmation explicite requise pour restaurer la collection.'
);
check(
    'restauration · jeton inconnu',
    expectError(static fn () => Restore::apply(str_repeat('0', 32), 'RESTAURER'), RuntimeException::class),
    'Sauvegarde expirée ou introuvable : relancez l’analyse.'
);

// Une sauvegarde de la collection A ne peut pas écraser la collection B
Auth::logout();
Auth::login(Auth::attempt('ami2', 'MotDePasseAmi1'));
Context::set($collB);
check(
    'restauration · sauvegarde d’une autre collection refusée',
    expectError(static fn () => Restore::apply((string) $prepared['token'], 'RESTAURER'), RuntimeException::class),
    'Cette sauvegarde n’est pas destinée à votre collection.'
);
check('restauration · collection B intacte', array_column(Collection::albums(), 'id'), ['album-b1']);
checkTrue('restauration · rapport conservé après refus', is_file($tokenReport));

// Restauration sans session authentifiée
Auth::logout();
Context::set($collA);
check(
    'restauration · session requise',
    expectError(static fn () => Restore::apply((string) $prepared['token'], 'RESTAURER'), RuntimeException::class),
    'Session requise.'
);
Auth::login(Auth::attempt('admin2', 'MotDePasseAdmin1'));
Context::set($collA);

// Média dont la signature ne correspond pas à l'extension
$corruptZip = $badArchive([
    'manifest.json' => ['data' => json_encode([
        'format' => Export::FORMAT,
        'version' => Export::VERSION,
        'collection_name' => 'Collection A',
        'albums' => 1,
        'includes_originals' => false,
    ], JSON_UNESCAPED_UNICODE)],
    'collection.json' => ['data' => json_encode([
        'version' => 1,
        'updated_at' => Text::nowIso(),
        'albums' => [['id' => 'album-x', 'media' => ['cover' => 'x.jpg']]],
    ])],
    'media/covers/x.jpg' => ['data' => 'pas-une-image'],
]);
$corrupt = $restoreCheck($corruptZip);
check(
    'restauration · média falsifié refusé',
    expectError(static fn () => Restore::apply((string) $corrupt['token'], 'RESTAURER'), RuntimeException::class),
    'Fichier média invalide : x.jpg'
);
check('restauration · collection intacte après échec', array_column(Collection::albums(), 'id'), ['album-a1', 'album-a2']);
check('restauration · médias intacts après échec', array_values(array_diff((array) scandir(Context::dir($collA) . '/media/covers'), ['.', '..'])), ['cover-a.jpg', 'cover-b.png']);

// Restauration réussie
$applied = Restore::apply((string) $prepared['token'], 'RESTAURER');
check('restauration · albums restaurés', $applied['albums'], 2);
check('restauration · médias restaurés', $applied['media'], ['originals' => 1, 'covers' => 2, 'thumbs' => 2]);
check('restauration · sauvegarde de sécurité nommée', preg_match('/^pre-restore-\d{8}-\d{6}-[a-f0-9]{4}\.zip$/', (string) $applied['backup']), 1);
checkTrue('restauration · date de restauration', is_string($applied['restored_at'] ?? null) && $applied['restored_at'] !== '');
checkTrue('restauration · sauvegarde de sécurité écrite', is_file(Context::path('backups') . '/' . $applied['backup']));
$restoredAlbums = Collection::albums();
check('restauration · identifiants conservés', array_column($restoredAlbums, 'id'), ['album-a1', 'album-a2']);
check(
    'restauration · métadonnées conservées',
    [
        $restoredAlbums[0]['owner'] ?? null,
        $restoredAlbums[0]['category'] ?? null,
        $restoredAlbums[0]['status'] ?? null,
        $restoredAlbums[1]['owner'] ?? null,
        $restoredAlbums[1]['category'] ?? null,
    ],
    ['Moi', 'Classiques', Collection::VALIDATED, 'Moi', 'Rock / Pop']
);
check('restauration · original restauré', is_file(Context::dir($collA) . '/media/originals/orig-a.jpg'), true);
checkTrue('restauration · archive temporaire supprimée', !is_file($tokenArchive));
checkTrue('restauration · rapport temporaire supprimé', !is_file($tokenReport));
$adminAfterRestore = Users::find($userA['id']);
checkTrue(
    'restauration · compte administrateur inchangé',
    is_array($adminAfterRestore)
    && $adminAfterRestore['login'] === 'admin2'
    && password_verify('MotDePasseAdmin1', (string) $adminAfterRestore['password_hash'])
);
checkTrue('restauration · aucun mot de passe dans le résumé public', !array_key_exists('password_hash', Users::publicView($adminAfterRestore)));

// Restauration d'une sauvegarde sans originaux
$lightPrepared = $restoreCheck($exportZip);
check('restauration · rapport sans originaux', [$lightPrepared['includes_originals'], $lightPrepared['album_count'], $lightPrepared['media']['originals']], [false, 2, 0]);
check('restauration · tailles sans originaux', $lightPrepared['media_bytes']['originals'], 0);
$appliedLight = Restore::apply((string) $lightPrepared['token'], 'RESTAURER');
check('restauration · médias restaurés sans originaux', $appliedLight['media'], ['originals' => 0, 'covers' => 2, 'thumbs' => 2]);
$originalsLeft = is_dir(Context::dir($collA) . '/media/originals')
    ? array_values(array_diff((array) scandir(Context::dir($collA) . '/media/originals'), ['.', '..']))
    : [];
check('restauration · dossier originaux vide', [$originalsLeft, is_file(Context::dir($collA) . '/media/originals/orig-a.jpg')], [[], false]);

// Retour à une sauvegarde complète pour la suite des tests
$finalPrepared = $restoreCheck($restoreFullZip);
$appliedFinal = Restore::apply((string) $finalPrepared['token'], 'RESTAURER');
check('restauration · originaux rétablis', $appliedFinal['media']['originals'], 1);
check('restauration · original présent après rétablissement', is_file(Context::dir($collA) . '/media/originals/orig-a.jpg'), true);
$safetyBackups = array_values(array_filter((array) scandir(Context::path('backups')), static fn ($name) => str_starts_with((string) $name, 'pre-restore-')));
checkTrue('restauration · sauvegardes de sécurité conservées', count($safetyBackups) >= 1);

// --- Espace personnel ------------------------------------------------------

section('V2 · compte');

Auth::logout();
Context::set($collA);

check('compte · résumé sans session', expectError(static fn () => Account::summary(), RuntimeException::class), 'Session expirée.');
check('compte · consommation sans session', expectError(static fn () => Account::usage(), RuntimeException::class), 'Session expirée.');
check('compte · modification sans session', expectError(static fn () => Account::update(['display_name' => 'Sans session']), RuntimeException::class), 'Session expirée.');

Auth::login((array) Auth::attempt('admin2', 'MotDePasseAdmin1'));
Context::set($collA);

$summary = Account::summary();
check('compte · sections du résumé', array_keys($summary), ['user', 'collection', 'albums', 'storage', 'quota', 'usage', 'settings']);
check('compte · collection résolue par la session', $summary['collection']['id'], $collA);
check('compte · nom de la collection', $summary['collection']['name'], 'Collection A');
check('compte · albums comptés', $summary['albums'], ['total' => 2, 'validated' => 1, 'pending' => 1]);
check('compte · clés publiques', array_keys($summary['user']), ['id', 'login', 'display_name', 'role', 'active', 'ai_enabled', 'quotas', 'preferences', 'must_change_password', 'collection_id', 'created_at', 'last_login_at']);
checkTrue('compte · aucun secret exposé', !array_key_exists('password_hash', $summary['user']) && !array_key_exists('session_epoch', $summary['user']));
check('compte · login du résumé', $summary['user']['login'], 'admin2');
check('compte · médias du stockage', $summary['storage']['media'], [
    'originals' => ['files' => 1, 'bytes' => 304],
    'covers' => ['files' => 2, 'bytes' => 612],
    'thumbs' => ['files' => 2, 'bytes' => 616],
]);
check('compte · JSON du stockage', $summary['storage']['json_bytes'] > 0, true);
check('compte · total de fichiers cohérent', $summary['storage']['files'], 5 + $summary['storage']['backups']['files'] + count(glob(Context::dir($collA) . '/*.json') ?: []));
check('compte · taille en Mo', $summary['storage']['used_mb'], round($summary['storage']['bytes'] / 1048576, 2));
check('compte · quota du mois courant', $summary['quota']['month'], gmdate('Y-m'));
check('compte · consommation du mois courant', $summary['usage']['month'], gmdate('Y-m'));
checkTrue('compte · mention d’estimation', str_contains((string) $summary['usage']['estimate_note'], 'estim'));
check('compte · réglages de la collection', [$summary['settings']['owners'], $summary['settings']['categories']], [['Moi'], ['Classiques', 'Rock / Pop']]);

$usageMonth = Account::usage('2026-01');
check('compte · consommation mensuelle demandée', array_keys($usageMonth), ['usage', 'quota']);
check('compte · mois valide respecté', $usageMonth['usage']['month'], '2026-01');
check('compte · mois invalide ignoré', Account::usage('2026-13')['usage']['month'], gmdate('Y-m'));
check('compte · dimensions du quota', array_keys($usageMonth['quota']['dimensions']), ['recognition', 'valuation', 'budget', 'storage']);

$renamed = Account::update(['display_name' => 'Admin V2 bis']);
check('compte · nom affiché modifié', $renamed['user']['display_name'], 'Admin V2 bis');
check('compte · session actualisée', Auth::user()['display_name'] ?? null, 'Admin V2 bis');
check('compte · nom affiché rétabli', Account::update(['display_name' => 'Admin V2'])['user']['display_name'], 'Admin V2');
check('compte · préférence de résolution modifiée', Account::update(['preferences' => ['resolution' => 'p768']])['user']['preferences']['resolution'], 'p768');
check('compte · préférence résolue dans la session', Auth::user()['preferences']['resolution'] ?? null, 'p768');
check('compte · préférence inconnue ramenée au défaut', Account::update(['preferences' => ['resolution' => 'inconnu']])['user']['preferences']['resolution'], 'p1024');
check('compte · préférences des autres comptes intactes', Users::publicView((array) Users::find((string) $userB['id']))['preferences']['resolution'], 'p1024');
check('compte · nom vide refusé', expectError(static fn () => Account::update(['display_name' => '   ']), RuntimeException::class), 'Le nom affiché est obligatoire.');
check('compte · nom inchangé après refus', Auth::user()['display_name'] ?? null, 'Admin V2');

check('compte · stockage collection inconnue', expectError(static fn () => Account::storage('invalide'), RuntimeException::class), 'Collection inconnue.');
check('compte · stockage traversée refusée', expectError(static fn () => Account::storage('../../etc'), RuntimeException::class), 'Collection inconnue.');
check('compte · stockage de la collection sans médias', Account::storage($collB)['media'], [
    'originals' => ['files' => 0, 'bytes' => 0],
    'covers' => ['files' => 0, 'bytes' => 0],
    'thumbs' => ['files' => 0, 'bytes' => 0],
]);

// Un autre compte ne voit que sa propre collection
Auth::logout();
Auth::login((array) Auth::attempt('ami2', 'MotDePasseAmi1'));
Context::set($collB);
$summaryB = Account::summary();
check('compte B · collection résolue par la session', $summaryB['collection']['id'], $collB);
checkTrue('compte B · collection A non chargée', $summaryB['collection']['id'] !== $collA);
check('compte B · nom de la collection', $summaryB['collection']['name'], 'Collection B');
check('compte B · albums comptés', $summaryB['albums'], ['total' => 1, 'validated' => 0, 'pending' => 1]);
check('compte B · login du résumé', $summaryB['user']['login'], 'ami2');
check('compte B · aucun média de A visible', $summaryB['storage']['media'], [
    'originals' => ['files' => 0, 'bytes' => 0],
    'covers' => ['files' => 0, 'bytes' => 0],
    'thumbs' => ['files' => 0, 'bytes' => 0],
]);

// ---------------------------------------------------------------------------
section('V3 · préparation des fixtures');

Mail::clear();
Auth::logout();
Context::set(null);
$sandboxV3 = sys_get_temp_dir() . '/vinyle-v3-' . bin2hex(random_bytes(4));
mkdir($sandboxV3, 0o775, true);
$v3Config = array_merge($originalConfig, [
    'paths' => array_merge((array) ($originalConfig['paths'] ?? []), [
        'var' => $sandboxV3,
        'backups' => $sandboxV3 . '/backups',
        'collections' => $sandboxV3 . '/collections',
        'security' => $sandboxV3 . '/security',
        'data' => $sandboxV3 . '/data',
        'tmp' => $sandboxV3 . '/tmp',
    ]),
    'mail' => ['transport' => 'null', 'public_url' => 'https://vinyle.example.org'],
    'security' => ['invitation_hours' => 48, 'reset_minutes' => 30, 'verify_hours' => 48],
]);
Config::load($v3Config);

$v3Coll1 = Text::uuid();
$v3Coll2 = Text::uuid();
$v3Owner1 = Users::create('proprio1', 'Propriétaire Un', Users::MANAGER, $v3Coll1)['user'];
$v3Owner2 = Users::create('proprio2', 'Propriétaire Deux', Users::MANAGER, $v3Coll2)['user'];
$v3Owner1Id = (string) $v3Owner1['id'];
$v3Owner2Id = (string) $v3Owner2['id'];
Collections::create('Collection Un', $v3Owner1Id, $v3Coll1);
Collections::create('Collection Deux', $v3Owner2Id, $v3Coll2);
Users::setPassword($v3Owner1Id, password_hash('MotDePasseProprio1', PASSWORD_DEFAULT), false);
Users::setPassword($v3Owner2Id, password_hash('MotDePasseProprio2', PASSWORD_DEFAULT), false);
$v3Ami3 = Users::register('ami3', 'Ami Trois', Users::MANAGER, password_hash('MotDePasseAmi3', PASSWORD_DEFAULT), 'ami3@example.org', true);
$v3Ami3Id = (string) $v3Ami3['id'];
check('V3 · fixtures collections', count(Collections::all()), 2);
check('V3 · gestionnaire de la collection 1', Permissions::roleFor($v3Owner1Id, $v3Coll1), Permissions::MANAGER);

// --- Cas A : invitation d'une nouvelle personne ---------------------------
section('V3 · invitation et acceptation (nouveau compte)');

$invA = Invitations::invite($v3Coll1, 'Invite.Un@Example.org', 'Invitée Une', $v3Owner1Id);
check('invitation · cas created', $invA['case'], 'created');
check('invitation · non renouvelée', $invA['renewed'], false);
check('invitation · compte existant', $invA['existing'], false);
check('invitation · message', $invA['message'], 'Invitation enregistrée.');
check('invitation · e-mail normalisé', $invA['email'], 'invite.un@example.org');
check('invitation · jeton plausible', preg_match('/^[A-Za-z0-9_-]{43}$/', (string) $invA['token']), 1);
check('invitation · statut en attente', $invA['invitation']['status'], Invitations::PENDING);
check('invitation · destinataire enregistré', $invA['invitation']['email'], 'invite.un@example.org');
check('invitation · nom enregistré', $invA['invitation']['name'], 'Invitée Une');

$previewA = Invitations::preview((string) $invA['token']);
check('aperçu · état valide', $previewA['state'], 'valid');
check('aperçu · collection', $previewA['collection'], ['id' => $v3Coll1, 'name' => 'Collection Un']);
check('aperçu · gestionnaire', $previewA['manager'], 'Propriétaire Un');
check('aperçu · compte inexistant', $previewA['account'], ['exists' => false, 'verified' => false]);
check('aperçu · aucun jeton inconnu', Invitations::preview('jeton-inconnu-0123456789abcdef')['state'], 'unknown');
check('aperçu · jeton non plausible', Invitations::preview('court')['state'], 'unknown');

check('acceptation · nom vide refusé', Invitations::accept((string) $invA['token'], null, '   ', 'MotDePasseInvite1')['reason'], 'invalid_name');
check('acceptation · mot de passe trop court', Invitations::accept((string) $invA['token'], null, 'Invitée Une', 'court')['reason'], 'invalid_password');
check('acceptation · nom vide laisse le compte non créé', Users::byEmail('invite.un@example.org'), null);
check('acceptation · jeton toujours valide après erreurs', Invitations::preview((string) $invA['token'])['state'], 'valid');

$acceptedA = Invitations::accept((string) $invA['token'], null, 'Invitée Une', 'MotDePasseInvite1');
check('acceptation · succès', $acceptedA['ok'], true);
check('acceptation · cas created', $acceptedA['case'], 'created');
check('acceptation · raison', $acceptedA['reason'], 'accepted');
check('acceptation · déjà membre', $acceptedA['already'], false);
check('acceptation · collection ciblée', $acceptedA['collection_id'], $v3Coll1);
$invitee = (array) $acceptedA['user'];
$inviteeId = (string) $invitee['id'];
check('acceptation · identifiant égal à l\'e-mail', $invitee['login'], 'invite.un@example.org');
check('acceptation · e-mail vérifié', $invitee['email_verified_at'] !== null, true);
check('acceptation · aucun mot de passe temporaire', $invitee['must_change_password'], false);
check('acceptation · aucune collection propre', $invitee['collection_id'], null);
check('acceptation · compte actif', $invitee['active'], true);
check('acceptation · rôle lecteur accordé', Permissions::roleFor($inviteeId, $v3Coll1), Permissions::READER);
check('acceptation · aucune collection créée en plus', count(Collections::all()), 2);
check('acceptation · jeton consommé', Invitations::preview((string) $invA['token'])['state'], 'unknown');
check('acceptation · rejeu refusé', Invitations::accept((string) $invA['token'], null, 'Invitée Une', 'MotDePasseInvite1')['reason'], 'invalid');
$loginInvitee = Auth::attempt('invite.un@example.org', 'MotDePasseInvite1');
checkTrue('acceptation · connexion avec l\'e-mail', $loginInvitee !== null);
check('acceptation · mot de passe utilisable', Auth::attempt('invite.un@example.org', 'MauvaisMotDePasse1'), null);
Auth::logout();

// --- Messagerie ------------------------------------------------------------
section('V3 · messagerie et modèles');

$mailSent = Mail::send('invite.un@example.org', 'Invitée Une', Mail::INVITATION, [
    'name' => 'Invitée Une',
    'collection' => 'Collection Un',
    'manager' => 'Propriétaire Un',
    'url' => Mail::link('/invitation', ['token' => 'jeton-de-test-0123456789']),
    'hours' => 48,
]);
check('mail · envoi simulé', $mailSent, true);
$sentRecords = Mail::sent();
check('mail · un message enregistré', count($sentRecords), 1);
check('mail · transport simulé', $sentRecords[0]['transport'], 'null');
check('mail · destinataire', $sentRecords[0]['to'], 'invite.un@example.org');
check('mail · sujet d\'invitation', $sentRecords[0]['subject'], 'Invitation à consulter la collection « Collection Un »');
checkTrue('mail · lien présent dans le texte', str_contains((string) $sentRecords[0]['text'], 'https://vinyle.example.org/invitation?token=jeton-de-test-0123456789'));
check('mail · lien public', Mail::link('/invitation', ['token' => 'abc']), 'https://vinyle.example.org/invitation?token=abc');
check('mail · sujet d\'accès existant', Mail::render(Mail::INVITATION_EXISTING, ['collection' => 'Collection Un', 'url' => Mail::link('/invitation', ['token' => 'abc'])])['subject'], 'Un accès à la collection « Collection Un » vous a été accordé');
check('mail · sujet de vérification', Mail::render(Mail::VERIFY_EMAIL, ['name' => 'Ami Trois', 'url' => Mail::link('/verify-email', ['token' => 'abc']), 'hours' => 48])['subject'], 'Confirmez votre adresse e-mail');
$resetMail = Mail::render(Mail::RESET_PASSWORD, ['name' => 'Ami Trois', 'url' => Mail::link('/reset', ['token' => 'abc']), 'minutes' => 30]);
check('mail · sujet de réinitialisation', $resetMail['subject'], 'Réinitialisation de votre mot de passe');
checkTrue('mail · bouton html présent', str_contains((string) $resetMail['html'], '<a ') && str_contains((string) $resetMail['html'], 'https://vinyle.example.org/reset?token=abc'));
check('mail · modèle inconnu refusé', expectError(static fn () => Mail::render('inconnu', ['url' => 'https://vinyle.example.org/']), RuntimeException::class), 'Modèle d\'e-mail inconnu.');
$unsafeMail = Mail::render(Mail::INVITATION, ['collection' => 'X', 'url' => 'javascript:alert(1)']);
checkTrue('mail · lien javascript neutralisé', !str_contains((string) $unsafeMail['html'], 'javascript:') && !str_contains((string) $unsafeMail['text'], 'javascript:'));
check('mail · destinataire invalide refusé', Mail::send('pas-un-email', 'X', Mail::INVITATION, ['collection' => 'X', 'url' => 'https://vinyle.example.org/']), false);
check('mail · erreur de destinataire exposée', Mail::lastError(), 'destinataire invalide');
check('mail · modèle inconnu à l\'envoi', Mail::send('ami3@example.org', 'Ami Trois', 'inconnu', []), false);
check('mail · erreur de modèle exposée', Mail::lastError(), 'modèle inconnu');

// --- Cas B : invitation d'un compte existant -------------------------------
section('V3 · invitation d\'un compte existant');

$invB = Invitations::invite($v3Coll1, 'ami3@example.org', 'Ami Trois', $v3Owner1Id);
check('compte existant · cas existing', $invB['case'], 'existing');
check('compte existant · existant signalé', $invB['existing'], true);
check('compte existant · non renouvelé', $invB['renewed'], false);
$previewB = Invitations::preview((string) $invB['token']);
check('compte existant · aperçu vérifié', $previewB['account'], ['exists' => true, 'verified' => true]);

$loginRequired = Invitations::accept((string) $invB['token'], null, '', '');
check('compte existant · connexion requise', $loginRequired['ok'], false);
check('compte existant · cas existing', $loginRequired['case'], 'existing');
check('compte existant · raison login_required', $loginRequired['reason'], 'login_required');

$wrongAccount = Invitations::accept((string) $invB['token'], $v3Owner2, '', '');
check('compte existant · mauvais compte refusé', $wrongAccount['reason'], 'wrong_account');
check('compte existant · jeton non consommé après refus', Invitations::preview((string) $invB['token'])['state'], 'valid');

$acceptedB = Invitations::accept((string) $invB['token'], $v3Ami3, '', '');
check('compte existant · acceptation', $acceptedB['ok'], true);
check('compte existant · cas existing', $acceptedB['case'], 'existing');
check('compte existant · pas de doublon', $acceptedB['already'], false);
check('compte existant · accès lecteur', Permissions::roleFor($v3Ami3Id, $v3Coll1), Permissions::READER);
check('compte existant · aucun compte créé', count(Users::all()), 4);
check('compte existant · rejeu refusé', Invitations::accept((string) $invB['token'], $v3Ami3, '', '')['reason'], 'invalid');

$invAlready = Invitations::invite($v3Coll1, 'ami3@example.org', 'Ami Trois', $v3Owner1Id);
check('accès existant · cas already', $invAlready['case'], 'already');
check('accès existant · message', $invAlready['message'], 'Ce compte a déjà accès à cette collection.');
check('accès existant · aucun jeton émis', $invAlready['token'], null);

// Compte non vérifié / désactivé
$v3NonVerifie = Users::register('nonverifie', 'Non Vérifié', Users::MANAGER, password_hash('MotDePasseNonVer1', PASSWORD_DEFAULT), 'nonverifie@example.org', false);
check('invitation · e-mail non vérifié refusé', Invitations::invite($v3Coll1, 'nonverifie@example.org', 'Non Vérifié', $v3Owner1Id)['case'], 'unverified');
$v3Desactive = Users::register('desactive', 'Désactivé', Users::MANAGER, password_hash('MotDePasseDesac1', PASSWORD_DEFAULT), 'desactive@example.org', true);
Users::setActive((string) $v3Desactive['id'], false);
check('invitation · compte désactivé refusé', Invitations::invite($v3Coll1, 'desactive@example.org', 'Désactivé', $v3Owner1Id)['case'], 'inactive');
check('invitation · e-mail invalide', expectError(static fn () => Invitations::invite($v3Coll1, 'pas-un-email', 'X', $v3Owner1Id), RuntimeException::class), 'Adresse e-mail invalide.');
check('invitation · nom obligatoire', expectError(static fn () => Invitations::invite($v3Coll1, 'nouveau@example.org', '   ', $v3Owner1Id), RuntimeException::class), 'Indiquez le nom de la personne à inviter.');
check('invitation · collection inconnue', expectError(static fn () => Invitations::invite(Text::uuid(), 'nouveau@example.org', 'X', $v3Owner1Id), RuntimeException::class), 'Collection inconnue.');
check('invitation · réservée au gestionnaire', expectError(static fn () => Invitations::invite($v3Coll1, 'nouveau@example.org', 'X', $v3Ami3Id), RuntimeException::class), 'Action réservée au gestionnaire de la collection.');

// --- Cas C : renouvellement, annulation, expiration ------------------------
section('V3 · renouvellement, annulation et expiration des invitations');

$invC1 = Invitations::invite($v3Coll2, 'invite.deux@example.org', 'Invité Deux', $v3Owner2Id);
$invC2 = Invitations::invite($v3Coll2, 'invite.deux@example.org', 'Invité Deux Bis', $v3Owner2Id);
check('renouvellement · même invitation', $invC2['invitation']['id'], $invC1['invitation']['id']);
check('renouvellement · signalé', $invC2['renewed'], true);
check('renouvellement · nom mis à jour', $invC2['invitation']['name'], 'Invité Deux Bis');
check('renouvellement · nouvel identifiant enregistré', $invC2['token'] !== $invC1['token'], true);
check('renouvellement · ancien lien invalidé', Invitations::preview((string) $invC1['token'])['state'], 'unknown');
check('renouvellement · nouveau lien valide', Invitations::preview((string) $invC2['token'])['state'], 'valid');
check('renouvellement · une seule invitation en attente', count(array_filter(Invitations::forCollection($v3Coll2), static fn (array $row): bool => $row['kind'] === 'invitation')), 1);

$resendC = Invitations::resend((string) $invC2['invitation']['id'], $v3Owner2Id);
check('renvoi · même invitation', $resendC['invitation']['id'], $invC2['invitation']['id']);
check('renvoi · nouveau jeton', $resendC['token'] !== $invC2['token'], true);
check('renvoi · ancien jeton invalidé', Invitations::preview((string) $invC2['token'])['state'], 'unknown');
check('renvoi · nouveau jeton valide', Invitations::preview((string) $resendC['token'])['state'], 'valid');
check('renvoi · invitation inconnue', expectError(static fn () => Invitations::resend(Text::uuid(), $v3Owner2Id), RuntimeException::class), 'Invitation introuvable.');
check('renvoi · réservé au gestionnaire', expectError(static fn () => Invitations::resend((string) $invC2['invitation']['id'], $v3Owner1Id), RuntimeException::class), 'Action réservée au gestionnaire de la collection.');

$invExpire = Invitations::invite($v3Coll2, 'invite.expire@example.org', 'Invité Expiré', $v3Owner2Id);
$expireRaw = (string) $invExpire['token'];
Store::invitations()->mutate(static function (array $data) use ($expireRaw): array {
    $hash = hash('sha256', $expireRaw);
    foreach (($data['invitations'] ?? []) as $index => $entry) {
        if (is_array($entry) && ($entry['token_hash'] ?? null) === $hash) {
            $data['invitations'][$index]['expires_at'] = gmdate('Y-m-d\TH:i:s\Z', time() - 60);
        }
    }
    return $data;
});
check('expiration · aperçu expiré', Invitations::preview($expireRaw)['state'], 'expired');
check('expiration · acceptation refusée', Invitations::accept($expireRaw, null, 'Invité Expiré', 'MotDePasseInvite1')['reason'], 'expired');
$expireRow = null;
foreach (Invitations::forCollection($v3Coll2) as $row) {
    if (($row['invitation_id'] ?? null) === $invExpire['invitation']['id']) {
        $expireRow = $row;
    }
}
check('expiration · statut dans la liste', $expireRow['status'] ?? null, 'expired');
check('annulation · inconnue', Invitations::cancel(Text::uuid(), $v3Owner2Id), false);
check('annulation · réservée au gestionnaire', expectError(static fn () => Invitations::cancel((string) $invC2['invitation']['id'], $v3Owner1Id), RuntimeException::class), 'Action réservée au gestionnaire de la collection.');
check('annulation · effective', Invitations::cancel((string) $invC2['invitation']['id'], $v3Owner2Id), true);
check('annulation · déjà annulée', Invitations::cancel((string) $invC2['invitation']['id'], $v3Owner2Id), false);
check('annulation · jeton invalidé', Invitations::preview((string) $resendC['token'])['state'], 'unknown');
check('annulation · acceptation refusée', Invitations::accept((string) $resendC['token'], null, 'Invité Deux', 'MotDePasseInvite1')['reason'], 'invalid');
check('annulation · invitation traitée non renvoyable', expectError(static fn () => Invitations::resend((string) $invC2['invitation']['id'], $v3Owner2Id), RuntimeException::class), 'Cette invitation a déjà été traitée.');

$invUsed = Invitations::invite($v3Coll2, 'invite.utilise@example.org', 'Invité Utilisé', $v3Owner2Id);
$usedRaw = (string) $invUsed['token'];
Store::invitations()->mutate(static function (array $data) use ($usedRaw): array {
    $hash = hash('sha256', $usedRaw);
    foreach (($data['invitations'] ?? []) as $index => $entry) {
        if (is_array($entry) && ($entry['token_hash'] ?? null) === $hash) {
            $data['invitations'][$index]['status'] = Invitations::ACCEPTED;
        }
    }
    return $data;
});
check('invitation traitée · aperçu used', Invitations::preview($usedRaw)['state'], 'used');
check('invitation traitée · acceptation refusée', Invitations::accept($usedRaw, null, 'Invité Utilisé', 'MotDePasseInvite1')['reason'], 'invalid');

// --- Liste des lecteurs et révocation --------------------------------------
section('V3 · lecteurs, gestionnaire invité ailleurs et révocation');

$invE = Invitations::invite($v3Coll2, 'ami3@example.org', 'Ami Trois', $v3Owner2Id);
check('deuxième collection · invitation existing', $invE['case'], 'existing');
$acceptedE = Invitations::accept((string) $invE['token'], $v3Ami3, '', '');
check('deuxième collection · acceptée', $acceptedE['ok'], true);
check('deuxième collection · rôle lecteur', Permissions::roleFor($v3Ami3Id, $v3Coll2), Permissions::READER);
check('deuxième collection · rôle inchangé sur la première', Permissions::roleFor($v3Ami3Id, $v3Coll1), Permissions::READER);

$invF = Invitations::invite($v3Coll2, 'invite.trois@example.org', 'Invité Trois', $v3Owner2Id);
$rowsColl2 = Invitations::forCollection($v3Coll2);
$accessRows = array_values(array_filter($rowsColl2, static fn (array $row): bool => $row['kind'] === 'access'));
$invitationRows = array_values(array_filter($rowsColl2, static fn (array $row): bool => $row['kind'] === 'invitation'));
$pendingRows = array_values(array_filter($invitationRows, static fn (array $row): bool => $row['status'] === 'pending'));
check('liste · un lecteur actif', count($accessRows), 1);
check('liste · identité du lecteur', $accessRows[0]['user_id'], $v3Ami3Id);
check('liste · rôle du lecteur', $accessRows[0]['role'], Permissions::READER);
check('liste · statut actif', $accessRows[0]['status'], 'active');
check('liste · e-mail du lecteur', $accessRows[0]['email'], 'ami3@example.org');
check('liste · deux invitations listées', count($invitationRows), 2);
check('liste · une invitation en attente', count($pendingRows), 1);
check('liste · invitation affichée', $pendingRows[0]['email'], 'invite.trois@example.org');
check('liste · statut en attente', $pendingRows[0]['status'], 'pending');
check('liste · compte non encore créé', $pendingRows[0]['user_id'], null);
check('liste · gestionnaire absent de la liste des lecteurs', array_filter($rowsColl2, static fn (array $row): bool => ($row['user_id'] ?? null) === $v3Owner2Id), []);

check('révocation · gestionnaire protégé', expectError(static fn () => Invitations::revoke($v3Owner2Id, $v3Coll2, $v3Owner2Id), RuntimeException::class), 'Le gestionnaire de la collection ne peut pas être retiré.');
check('révocation · réservée au gestionnaire', expectError(static fn () => Invitations::revoke($v3Ami3Id, $v3Coll2, $v3Ami3Id), RuntimeException::class), 'Action réservée au gestionnaire de la collection.');
check('révocation · effective', Invitations::revoke($v3Ami3Id, $v3Coll2, $v3Owner2Id), true);
check('révocation · déjà révoqué', Invitations::revoke($v3Ami3Id, $v3Coll2, $v3Owner2Id), false);
check('révocation · accès retiré', Permissions::roleFor($v3Ami3Id, $v3Coll2), null);
check('révocation · autre accès conservé', Permissions::roleFor($v3Ami3Id, $v3Coll1), Permissions::READER);
check('révocation · compte conservé', Users::find($v3Ami3Id) !== null, true);
check('révocation · liste mise à jour', count(array_filter(Invitations::forCollection($v3Coll2), static fn (array $row): bool => $row['kind'] === 'access')), 0);

// --- Jetons (mot de passe oublié, vérification d'e-mail) -------------------
section('V3 · jetons de réinitialisation et de vérification');

$resetRaw = Tokens::issue(Tokens::RESET_PASSWORD, $v3Ami3Id, 1800, 'ami3@example.org');
check('jeton · plausible', preg_match('/^[A-Za-z0-9_-]{43}$/', $resetRaw), 1);
$resetPeek = Tokens::peek(Tokens::RESET_PASSWORD, $resetRaw);
check('jeton · type conservé', $resetPeek['purpose'], Tokens::RESET_PASSWORD);
check('jeton · compte associé', $resetPeek['user_id'], $v3Ami3Id);
check('jeton · e-mail associé', $resetPeek['email'], 'ami3@example.org');
check('jeton · mauvais type ignoré', Tokens::peek(Tokens::VERIFY_EMAIL, $resetRaw), null);
check('jeton · non plausible ignoré', Tokens::peek(Tokens::RESET_PASSWORD, 'court'), null);
check('jeton · type invalide refusé', expectError(static fn () => Tokens::issue('inconnu', $v3Ami3Id, 600), RuntimeException::class), 'Type de jeton invalide.');
check('jeton · compte inconnu refusé', expectError(static fn () => Tokens::issue(Tokens::RESET_PASSWORD, Text::uuid(), 600), RuntimeException::class), 'Compte introuvable.');
$resetSecond = Tokens::issue(Tokens::RESET_PASSWORD, $v3Ami3Id, 1800, 'ami3@example.org');
check('jeton · ancien jetons du même compte invalidé', Tokens::peek(Tokens::RESET_PASSWORD, $resetRaw), null);
$consumed = Tokens::consume(Tokens::RESET_PASSWORD, $resetSecond);
check('jeton · consommé une fois', $consumed['user_id'] ?? null, $v3Ami3Id);
check('jeton · rejeu impossible', Tokens::consume(Tokens::RESET_PASSWORD, $resetSecond), null);

$ttlRaw = Tokens::issue(Tokens::VERIFY_EMAIL, $v3Owner2Id, 5, 'proprio2@example.org');
$ttlPeek = Tokens::peek(Tokens::VERIFY_EMAIL, $ttlRaw);
check('jeton · durée minimale d\'une minute', strtotime((string) $ttlPeek['expires_at']) - strtotime((string) $ttlPeek['created_at']), 60);
Store::tokens()->mutate(static function (array $data) use ($ttlRaw): array {
    $hash = Tokens::hash($ttlRaw);
    foreach (($data['tokens'] ?? []) as $index => $entry) {
        if (is_array($entry) && ($entry['hash'] ?? null) === $hash) {
            $data['tokens'][$index]['expires_at'] = gmdate('Y-m-d\TH:i:s\Z', time() - 10);
        }
    }
    return $data;
});
check('jeton · expiré ignoré', Tokens::peek(Tokens::VERIFY_EMAIL, $ttlRaw), null);
check('jeton · expiré non consommable', Tokens::consume(Tokens::VERIFY_EMAIL, $ttlRaw), null);
$invRaw = Tokens::issue(Tokens::VERIFY_EMAIL, $v3Owner1Id, 3600, 'proprio1@example.org');
check('jeton · invalidation par compte', Tokens::invalidate($v3Owner1Id), 1);
check('jeton · invalidé', Tokens::peek(Tokens::VERIFY_EMAIL, $invRaw), null);
check('jeton · invalidation par type', Tokens::invalidate($v3Ami3Id, Tokens::VERIFY_EMAIL), 0);
checkTrue('jeton · purge sans erreur', Tokens::purge() >= 0);

// --- Comptes historiques et adresses e-mail --------------------------------
section('V3 · adresses e-mail des comptes');

$updatedOwner2 = Users::setEmail($v3Owner2Id, 'Proprio2@Example.org');
check('e-mail · normalisé', $updatedOwner2['email'], 'proprio2@example.org');
check('e-mail · non vérifié après ajout', $updatedOwner2['email_verified_at'], null);
check('e-mail · doublon refusé', expectError(static fn () => Users::setEmail($v3Owner2Id, 'ami3@example.org'), RuntimeException::class), 'Cette adresse e-mail est déjà utilisée.');
check('e-mail · invalide refusé', expectError(static fn () => Users::setEmail($v3Owner2Id, 'pas-un-email'), RuntimeException::class), 'Adresse e-mail invalide.');
$verifiedOwner2 = Users::verifyEmail($v3Owner2Id);
checkTrue('e-mail · vérification enregistrée', ($verifiedOwner2['email_verified_at'] ?? null) !== null);
check('e-mail · connexion par e-mail', Users::byLogin('proprio2@example.org')['id'] ?? null, $v3Owner2Id);
check('e-mail · recherche par e-mail', Users::byEmail('proprio2@example.org')['id'] ?? null, $v3Owner2Id);
check('e-mail · byEmail ignore l\'identifiant', Users::byEmail('proprio1'), null);
check('e-mail · identifiant e-mail accepté', Users::register('nouveau@example.org', 'Nouveau', Users::MANAGER, password_hash('MotDePasseNouv1', PASSWORD_DEFAULT), 'nouveau@example.org', true)['login'], 'nouveau@example.org');
check('e-mail · identifiant invalide refusé', expectError(static fn () => Users::register('!!', 'X', Users::MANAGER, 'hash'), RuntimeException::class), 'Identifiant invalide (3 à 40 caractères : lettres, chiffres, point, tiret, souligné).');
check('e-mail · identifiant déjà utilisé', expectError(static fn () => Users::register('proprio1', 'X', Users::MANAGER, 'hash', 'x@example.org'), RuntimeException::class), 'Cet identifiant est déjà utilisé.');
check('e-mail · adresse déjà utilisée', expectError(static fn () => Users::register('autre', 'X', Users::MANAGER, 'hash', 'ami3@example.org'), RuntimeException::class), 'Cette adresse e-mail est déjà utilisée.');

// --- Session de lecteur : lecture seule et isolation ------------------------
section('V3 · session de lecteur en lecture seule');

Auth::logout();
Context::set(null);
$readerAttempt = Auth::attempt('invite.un@example.org', 'MotDePasseInvite1');
checkTrue('lecteur · connexion', $readerAttempt !== null);
Auth::login((array) $readerAttempt);
Context::set(null);
check('lecteur · collection résolue côté serveur', Auth::collectionId(), $v3Coll1);
check('lecteur · rôle de collection', Auth::collectionRole(), Permissions::READER);
check('lecteur · écriture interdite', Auth::canWrite(), false);
check('lecteur · collections accessibles', array_keys(Auth::collections()), [$v3Coll1]);
check('lecteur · pas administrateur', Auth::isAdmin(), false);
check('lecteur · sélection d\'une collection non autorisée', Auth::selectCollection($v3Coll2), false);
check('lecteur · sélection de sa collection', Auth::selectCollection($v3Coll1), true);

$identityReader = Account::identity();
check('lecteur · identité · rôle de collection', $identityReader['collection_role'], Permissions::READER);
check('lecteur · identité · lecture seule', $identityReader['read_only'], true);
check('lecteur · identité · écriture refusée', $identityReader['can_write'], false);
check('lecteur · identité · e-mail vérifié', $identityReader['email_verified'], true);

$summaryReader = Account::summary();
check('lecteur · résumé sans quota', $summaryReader['quota'], null);
check('lecteur · résumé sans consommation', $summaryReader['usage'], null);
check('lecteur · résumé sans albums', $summaryReader['albums']['total'], 0);
check('lecteur · résumé sans stockage', $summaryReader['storage']['bytes'], 0);
check('lecteur · résumé sans sauvegardes', $summaryReader['storage']['backups']['files'], 0);
check('lecteur · résumé sans médias', $summaryReader['storage']['media']['originals']['files'], 0);
check('lecteur · résumé de la bonne collection', $summaryReader['collection']['id'], $v3Coll1);
check('lecteur · statistiques refusées', expectError(static fn () => Account::usage(), ReadOnlyException::class), 'Les statistiques de consommation ne sont pas accessibles en lecture seule.');
check('lecteur · écriture refusée sur la collection', expectError(static function (): void {
    Context::set(null);
    Context::assertWrite();
}, ReadOnlyException::class), 'Collection en lecture seule : cette action est réservée à son gestionnaire.');
Context::set($v3Coll1);
Context::assertWrite();
Context::set(null);
checkTrue('lecteur · contexte forcé neutralise le contrôle d\'écriture', true);

// La valorisation n'est jamais transmise à un lecteur.
$valuedAlbums = [
    ['id' => 'a', 'artist' => 'Artiste A', 'market' => ['low_eur' => 20, 'high_eur' => 30, 'value_eur' => 25]],
    ['id' => 'b', 'artist' => 'Artiste B'],
];
$readerAlbums = Collection::withoutMarket($valuedAlbums);
checkTrue('lecteur · estimation retirée de l\'album', !array_key_exists('market', $readerAlbums[0]));
check('lecteur · album sans estimation conservé', $readerAlbums[1]['artist'], 'Artiste B');
check('lecteur · nombre d\'albums inchangé', count($readerAlbums), 2);
check('gestionnaire · estimation conservée côté données', $valuedAlbums[0]['market']['value_eur'], 25);

// Isolation : le lecteur ne voit jamais la collection 2
checkTrue('lecteur · collection 2 absente de ses accès', !array_key_exists($v3Coll2, Auth::collections()));
check('lecteur · accès à la collection 2 refusé', Permissions::roleFor($inviteeId, $v3Coll2), null);
check('lecteur · gestionnaire de la collection 2 intact', Permissions::roleFor($v3Owner2Id, $v3Coll2), Permissions::MANAGER);

// Révocation pendant la session : effet immédiat
Invitations::revoke($inviteeId, $v3Coll1, $v3Owner1Id);
Auth::refresh();
check('lecteur · révocation immédiate', Auth::collections(), []);
Auth::logout();
check('lecteur · session fermée après révocation', Auth::user(), null);
check('lecteur · connexion refusée sans collection', Auth::attempt('invite.un@example.org', 'MotDePasseInvite1'), null);

// --- Session de gestionnaire : changement de collection --------------------
section('V3 · session de gestionnaire');

Auth::logout();
Context::set(null);
Auth::login((array) Auth::attempt('proprio1', 'MotDePasseProprio1'));
Context::set(null);
check('gestionnaire · écriture autorisée', Auth::canWrite(), true);
check('gestionnaire · collection courante', Auth::collectionId(), $v3Coll1);
check('gestionnaire · collection 2 inaccessible', Auth::selectCollection($v3Coll2), false);
check('gestionnaire · collection 1 sélectionnable', Auth::selectCollection($v3Coll1), true);
$identityOwner = Account::identity();
check('gestionnaire · identité · rôle de collection', $identityOwner['collection_role'], Permissions::MANAGER);
check('gestionnaire · identité · lecture seule', $identityOwner['read_only'], false);
check('gestionnaire · identité · écriture', $identityOwner['can_write'], true);
$summaryOwner = Account::summary();
checkTrue('gestionnaire · quota présent', $summaryOwner['quota'] !== null);
checkTrue('gestionnaire · consommation présente', $summaryOwner['usage'] !== null);
Context::set(null);
Context::assertWrite();
checkTrue('gestionnaire · écriture sans exception', true);

// --- Échec SMTP -------------------------------------------------------------
section('V3 · échec SMTP');

$smtpConfig = $v3Config;
$smtpConfig['mail'] = [
    'transport' => 'smtp',
    'host' => '127.0.0.1',
    'port' => 1,
    'secure' => 'none',
    'username' => '',
    'password' => '',
    'from' => ['address' => 'test@example.org', 'name' => 'Test'],
    'reply_to' => '',
    'public_url' => 'https://vinyle.example.org',
    'timeout' => 5,
];
Config::load($smtpConfig);
Mail::clear();
$smtpSent = Mail::send('ami3@example.org', 'Ami Trois', Mail::VERIFY_EMAIL, [
    'name' => 'Ami Trois',
    'url' => 'https://vinyle.example.org/verify-email?token=abc',
    'hours' => 48,
]);
check('smtp · échec signalé', $smtpSent, false);
checkTrue('smtp · erreur renseignée', (string) Mail::lastError() !== '');
check('smtp · tentative enregistrée', count(Mail::sent()), 1);
check('smtp · transport smtp', Mail::sent()[0]['transport'] ?? null, 'smtp');
Config::load($v3Config);
Mail::clear();

Auth::logout();
Context::set(null);
Config::load($originalConfig);
removeTree($sandboxV3);

Auth::logout();
Context::set(null);
Config::load($originalConfig);
removeTree($sandbox2);
removeTree($sandbox3);
ob_end_flush();

// --- Contrôleur frontal ---------------------------------------------------

section('Contrôleur frontal · imports');

// Toute classe du namespace Vinyle utilisée statiquement dans index.php doit
// être importée (ou pleinement qualifiée), sinon erreur 500 « Class not found ».
$controller = (string) file_get_contents(__DIR__ . '/../index.php');
preg_match_all('/^use\s+Vinyle\\\\([A-Za-z0-9_]+)\s*;/m', $controller, $importMatches);
$imported = array_flip($importMatches[1]);
preg_match_all('/(?<![A-Za-z0-9_\\\\])([A-Z][A-Za-z0-9_]*)::/', $controller, $staticMatches);
$missingImports = [];
foreach (array_unique($staticMatches[1]) as $used) {
    if (isset($imported[$used])) {
        continue;
    }
    if (is_file(__DIR__ . '/../app/' . $used . '.php')) {
        $missingImports[] = $used;
    }
}
check('index.php · imports manquants', $missingImports, []);

// --- Bilan ----------------------------------------------------------------

echo "\n", str_repeat('-', 40), "\n";
printf("%d assertion(s) réussie(s), %d échec(s)\n", $passed, $failed);

exit($failed === 0 ? 0 : 1);
