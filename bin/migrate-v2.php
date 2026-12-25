<?php

declare(strict_types=1);

/**
 * Migration des données V1 vers le schéma V2 (quotas, préférences, statistiques
 * mensuelles, personnalisation des collections).
 *
 * Utilisation :
 *   php bin/migrate-v2.php              simulation (aucune écriture)
 *   php bin/migrate-v2.php --apply      applique la migration
 *   php bin/migrate-v2.php --rollback=<id>   restaure la sauvegarde préalable
 *
 * La migration est idempotente : relancée sur des données déjà migrées, elle
 * ne modifie rien. Les données existantes (albums, médias, comptes, mots de
 * passe) ne sont jamais remplacées ; seuls des champs manquants sont ajoutés.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../app/bootstrap.php';

use Vinyle\Collections;
use Vinyle\Config;
use Vinyle\Context;
use Vinyle\Presets;
use Vinyle\Quota;
use Vinyle\Settings;
use Vinyle\Store;
use Vinyle\Text;
use Vinyle\Usage;

/**
 * Options de ligne de commande.
 *
 * @param list<string> $args
 * @return array{apply:bool,rollback:?string,help:bool}
 */
function options(array $args): array
{
    $options = ['apply' => false, 'rollback' => null, 'help' => false];
    foreach ($args as $arg) {
        if ($arg === '--apply') {
            $options['apply'] = true;
        } elseif (str_starts_with($arg, '--rollback=')) {
            $options['rollback'] = substr($arg, 11);
        } elseif ($arg === '--help' || $arg === '-h') {
            $options['help'] = true;
        } else {
            fwrite(STDERR, "Option inconnue : $arg\n");
            exit(2);
        }
    }

    return $options;
}

function line(string $message = ''): void
{
    fwrite(STDOUT, $message . "\n");
}

function usage(): void
{
    line('Migration V1 → V2 de « Mes vinyles »');
    line();
    line('  php bin/migrate-v2.php                    simulation (aucune écriture)');
    line('  php bin/migrate-v2.php --apply            applique la migration');
    line('  php bin/migrate-v2.php --rollback=<id>    restaure la sauvegarde <id>');
    line();
    line('La migration ajoute les champs V2 manquants sans écraser les données existantes.');
}

/**
 * Complète les comptes : quotas par défaut et préférence de résolution.
 *
 * @param array<string, mixed> $data
 * @return array<string, mixed>
 */
function migrateUsers(array $data): array
{
    $users = is_array($data['users'] ?? null) ? $data['users'] : [];
    foreach ($users as $index => $user) {
        if (!is_array($user)) {
            continue;
        }
        $quotas = is_array($user['quotas'] ?? null) ? $user['quotas'] : [];
        $user['quotas'] = $quotas === [] ? Quota::defaults() : Quota::clean($quotas);
        $preferences = is_array($user['preferences'] ?? null) ? $user['preferences'] : [];
        $resolution = is_string($preferences['resolution'] ?? null) ? $preferences['resolution'] : null;
        $user['preferences'] = ['resolution' => Presets::resolve($resolution)];
        $users[$index] = $user;
    }
    $data['users'] = $users;
    $data['version'] = 1;

    return $data;
}

/**
 * Valeurs distinctes d'un champ des albums d'une collection (propriétaire, catégorie).
 *
 * @return list<string>
 */
function albumValues(string $collectionId, string $field): array
{
    $albums = Store::inCollection($collectionId, 'albums')->read()['albums'] ?? [];
    $values = [];
    foreach (is_array($albums) ? $albums : [] as $album) {
        if (!is_array($album)) {
            continue;
        }
        $value = $album[$field] ?? null;
        if (!is_string($value)) {
            continue;
        }
        $value = trim($value);
        if ($value !== '' && !in_array($value, $values, true)) {
            $values[] = $value;
        }
    }

    return array_slice($values, 0, 100);
}

/**
 * Complète les préférences de collection (propriétaires, catégories, styles, affichage).
 *
 * @param array<string, mixed> $raw
 * @return array<string, mixed>
 */
function migrateSettings(array $raw, string $collectionId): array
{
    $normalized = Settings::normalize($raw);
    if ($normalized['owners'] === []) {
        $derived = albumValues($collectionId, 'owner');
        $normalized['owners'] = $derived !== [] ? $derived : Settings::DEFAULT_OWNERS;
    }
    if ($normalized['categories'] === []) {
        $derived = albumValues($collectionId, 'category');
        $normalized['categories'] = $derived !== [] ? $derived : Settings::DEFAULT_CATEGORIES;
    }

    $next = $raw;
    $next['version'] = 1;
    $next['owners'] = $normalized['owners'];
    $next['categories'] = $normalized['categories'];
    $next['styles'] = $normalized['styles'];
    // Passe canonique supplémentaire : la résolution par défaut (`null`) est
    // résolue en identifiant de palier pour que la migration reste idempotente.
    $next['display'] = Settings::display($normalized['display']);
    if (!isset($next['created_at']) || !is_string($next['created_at'])) {
        $next['created_at'] = Text::nowIso();
    }

    return $next;
}

/**
 * Reconstruit les compteurs mensuels et le cumul depuis les entrées V1.
 *
 * @param array<string, mixed> $raw
 * @return array<string, mixed>
 */
function migrateUsage(array $raw): array
{
    if (
        array_key_exists('months', $raw)
        && array_key_exists('totals', $raw)
        && array_key_exists('reservations', $raw)
        && isset($raw['created_at'])
    ) {
        return $raw;
    }

    $entries = is_array($raw['entries'] ?? null) ? array_values($raw['entries']) : [];
    $months = [];
    $totals = [];
    foreach ($entries as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $category = (string) ($entry['category'] ?? '');
        if (!isset(Usage::LABELS[$category])) {
            continue;
        }
        $at = is_string($entry['at'] ?? null) && $entry['at'] !== '' ? (string) $entry['at'] : Text::nowIso();
        $month = Usage::monthOf($at);
        $normalized = $entry + ['at' => $at, 'success' => true];
        $months[$month][$category] = Usage::accumulate(
            is_array($months[$month][$category] ?? null) ? $months[$month][$category] : Usage::blank($category),
            $normalized,
        );
        $totals[$category] = Usage::accumulate(
            is_array($totals[$category] ?? null) ? $totals[$category] : Usage::blank($category),
            $normalized,
        );
    }
    ksort($months);
    if (count($months) > 36) {
        $months = array_slice($months, -36, null, true);
    }

    $createdAt = is_string($raw['created_at'] ?? null) && $raw['created_at'] !== ''
        ? (string) $raw['created_at']
        : (string) ($entries[0]['at'] ?? Text::nowIso());

    return [
        'created_at' => $createdAt,
        'entries' => $entries,
        'months' => $months,
        'totals' => $totals,
        'reservations' => is_array($raw['reservations'] ?? null) ? $raw['reservations'] : [],
    ];
}

/** @return array<string, mixed> */
function manifestPath(string $backupDir): string
{
    return $backupDir . '/MANIFEST.json';
}

/** @param array<string, mixed> $manifest */
function saveManifest(string $backupDir, array $manifest): void
{
    file_put_contents(
        manifestPath($backupDir),
        json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
    );
}

function validRelativePath(string $path): bool
{
    return (bool) preg_match(
        '#^(users\.json|collections\.json|collections/[a-f0-9-]{36}/[a-z]+\.json)$#',
        $path,
    );
}

/**
 * Restaure les fichiers sauvegardés avant migration.
 */
function rollback(string $id): int
{
    if (!preg_match('/^[A-Za-z0-9._-]+$/', $id)) {
        line('[échec] Identifiant de sauvegarde invalide.');
        return 1;
    }
    $backupDir = Config::path('var') . '/backups/migration-v2-' . $id;
    $manifestFile = manifestPath($backupDir);
    if (!is_file($manifestFile)) {
        line("[échec] Sauvegarde introuvable : $backupDir");
        return 1;
    }
    $manifest = json_decode((string) file_get_contents($manifestFile), true);
    if (!is_array($manifest)) {
        line('[échec] Manifeste illisible.');
        return 1;
    }
    if (($manifest['state'] ?? '') === 'rolled_back') {
        line('[ok] Cette sauvegarde a déjà été restaurée.');
        return 0;
    }

    $files = is_array($manifest['files'] ?? null) ? $manifest['files'] : [];
    $var = Config::path('var');
    foreach (array_keys($files) as $relative) {
        $relative = (string) $relative;
        if (!validRelativePath($relative)) {
            line("[échec] Chemin refusé : $relative");
            return 1;
        }
        $source = $backupDir . '/files/' . $relative;
        $target = $var . '/' . $relative;
        if (!is_file($source)) {
            line("[échec] Copie manquante : $relative");
            return 1;
        }
        $tmp = $target . '.restore.' . bin2hex(random_bytes(4));
        if (!copy($source, $tmp)) {
            line("[échec] Copie impossible : $relative");
            return 1;
        }
        @chmod($tmp, 0o640);
        if (!rename($tmp, $target)) {
            @unlink($tmp);
            line("[échec] Remplacement impossible : $relative");
            return 1;
        }
        line("[ok] Restauré : var/$relative");
    }

    $manifest['state'] = 'rolled_back';
    $manifest['rolled_back_at'] = Text::nowIso();
    saveManifest($backupDir, $manifest);
    line("Sauvegarde marquée comme restaurée : $backupDir");

    return 0;
}

$options = options(array_slice($argv, 1));
if ($options['help']) {
    usage();
    exit(0);
}
if ($options['rollback'] !== null) {
    exit(rollback($options['rollback']));
}

// Plan de migration : uniquement des fichiers existants à compléter.
/** @var list<array{key:string,label:string,store:Store,fn:callable}> $changes */
$changes = [];
$albumCounts = [];

$usersStore = Store::users();
$usersRaw = $usersStore->read();
if ($usersRaw !== [] && migrateUsers($usersRaw) !== $usersRaw) {
    $changes[] = [
        'key' => 'users.json',
        'label' => 'var/users.json — quotas par défaut et préférences de résolution',
        'store' => $usersStore,
        'fn' => 'migrateUsers',
    ];
}

foreach (Collections::all() as $collection) {
    $collectionId = (string) ($collection['id'] ?? '');
    if (!Context::valid($collectionId)) {
        continue;
    }
    $albums = Store::inCollection($collectionId, 'albums')->read()['albums'] ?? [];
    $albumCounts[$collectionId] = is_array($albums) ? count($albums) : 0;

    $settingsStore = Store::inCollection($collectionId, 'settings');
    $settingsRaw = $settingsStore->read();
    if ($settingsRaw !== []) {
        $next = migrateSettings($settingsRaw, $collectionId);
        if ($next !== $settingsRaw) {
            $changes[] = [
                'key' => "collections/$collectionId/settings.json",
                'label' => "var/collections/$collectionId/settings.json — propriétaires, catégories, styles, affichage",
                'store' => $settingsStore,
                'fn' => static fn (array $data): array => migrateSettings($data, $collectionId),
            ];
        }
    }

    $usageStore = Store::inCollection($collectionId, 'usage');
    if (is_file($usageStore->path())) {
        $usageRaw = $usageStore->read();
        if ($usageRaw !== [] && migrateUsage($usageRaw) !== $usageRaw) {
            $changes[] = [
                'key' => "collections/$collectionId/usage.json",
                'label' => "var/collections/$collectionId/usage.json — statistiques mensuelles et cumulées",
                'store' => $usageStore,
                'fn' => 'migrateUsage',
            ];
        }
    }
}

line('Migration V1 → V2 de « Mes vinyles »');
line();

if ($changes === []) {
    line('[ok] Déjà migré : aucun fichier à mettre à jour.');
    exit(0);
}

foreach ($changes as $change) {
    line('  • ' . $change['label']);
}
line();

if (!$options['apply']) {
    line('Simulation : aucune écriture effectuée. Relancez avec --apply pour appliquer.');
    exit(0);
}

$tmp = Config::path('var') . '/tmp';
if (!is_dir($tmp)) {
    @mkdir($tmp, 0o775, true);
}

$id = gmdate('Ymd-His');
$backupRoot = Config::path('var') . '/backups';
$backupDir = $backupRoot . '/migration-v2-' . $id;
$suffix = 1;
while (is_dir($backupDir)) {
    $backupDir = $backupRoot . '/migration-v2-' . $id . '-' . $suffix++;
}
if (!mkdir($backupDir . '/files', 0o775, true) && !is_dir($backupDir . '/files')) {
    line('[échec] Impossible de créer la sauvegarde préalable.');
    exit(1);
}

$manifest = [
    'version' => 1,
    'kind' => 'migration-v2',
    'id' => substr(basename($backupDir), strlen('migration-v2-')),
    'state' => 'pending',
    'started_at' => Text::nowIso(),
    'source' => 'var/ (schéma V1)',
    'files' => [],
    'changes' => [],
];
saveManifest($backupDir, $manifest);

try {
    // 1. Sauvegarde des fichiers concernés avant toute écriture.
    foreach ($changes as $change) {
        $relative = $change['key'];
        $source = Config::path('var') . '/' . $relative;
        $target = $backupDir . '/files/' . $relative;
        $dir = dirname($target);
        if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new RuntimeException("Sauvegarde impossible : $relative");
        }
        if (!copy($source, $target)) {
            throw new RuntimeException("Sauvegarde impossible : $relative");
        }
        @chmod($target, 0o600);
        $manifest['files'][$relative] = [
            'sha256' => hash_file('sha256', $source),
            'bytes' => (int) filesize($source),
        ];
        $manifest['changes'][] = $change['label'];
    }
    saveManifest($backupDir, $manifest);
    line("[ok] Sauvegarde préalable : " . $backupDir);

    // 2. Application, fichier par fichier, sous verrou et écriture atomique.
    foreach ($changes as $change) {
        $store = $change['store'];
        $store->mutate(static fn (array $data): array => ($change['fn'])($data));
        line('[ok] Migré : var/' . $change['key']);
    }

    // 3. Vérifications : plus aucune migration en attente, albums inchangés.
    $checkUsers = Store::users()->read();
    if ($checkUsers !== [] && migrateUsers($checkUsers) !== $checkUsers) {
        throw new RuntimeException('Comptes non conformes après migration.');
    }
    foreach (Collections::all() as $collection) {
        $collectionId = (string) ($collection['id'] ?? '');
        if (!Context::valid($collectionId)) {
            continue;
        }
        $albums = Store::inCollection($collectionId, 'albums')->read()['albums'] ?? [];
        $after = is_array($albums) ? count($albums) : 0;
        if ($after !== ($albumCounts[$collectionId] ?? 0)) {
            throw new RuntimeException("Nombre d'albums modifié pour $collectionId.");
        }
        $settingsStore = Store::inCollection($collectionId, 'settings');
        $settingsRaw = $settingsStore->read();
        if ($settingsRaw !== [] && migrateSettings($settingsRaw, $collectionId) !== $settingsRaw) {
            throw new RuntimeException("Préférences non conformes pour $collectionId.");
        }
        $usageStore = Store::inCollection($collectionId, 'usage');
        if (is_file($usageStore->path())) {
            $usageRaw = $usageStore->read();
            if ($usageRaw !== [] && migrateUsage($usageRaw) !== $usageRaw) {
                throw new RuntimeException("Statistiques non conformes pour $collectionId.");
            }
        }
    }

    $manifest['state'] = 'applied';
    $manifest['applied_at'] = Text::nowIso();
    saveManifest($backupDir, $manifest);
    line('[ok] Vérifications réussies.');
    line();
    line('Migration terminée. Retour possible :');
    line('  php bin/migrate-v2.php --rollback=' . $manifest['id']);
    exit(0);
} catch (Throwable $error) {
    line('[échec] ' . $error->getMessage());
    line('Restauration de la sauvegarde préalable…');
    rollback($manifest['id']);
    line('Migration annulée : les données précédentes ont été remises en place.');
    exit(1);
}
