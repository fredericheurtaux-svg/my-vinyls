<?php

declare(strict_types=1);

/**
 * Migration V1 — collection unique (var/data, var/media) vers le stockage
 * privé par collection (var/collections/<uuid>/, comptes dans var/users.json).
 *
 *   php bin/migrate-v1.php                       simulation (aucune écriture)
 *   php bin/migrate-v1.php --apply               migration réelle
 *   php bin/migrate-v1.php --rollback=<id>       retour à l'état sauvegardé
 *
 * Options : --login=fred --name=Frédéric --collection="Ma collection"
 *
 * La sauvegarde complète (var/data + var/media) est déposée dans
 * var/backups/migration-<id>/ avec un MANIFEST.json (empreintes, comptages).
 * Une seconde exécution refuse de travailler : les données existantes ne sont
 * jamais écrasées.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../app/bootstrap.php';

use Vinyle\Auth;
use Vinyle\Collections;
use Vinyle\Config;
use Vinyle\Context;
use Vinyle\Store;
use Vinyle\Text;
use Vinyle\Users;

// --- Utilitaires -------------------------------------------------------------

/** @return array{apply:bool, rollback:?string, login:string, name:string, collection:string} */
function options(array $args): array
{
    $options = ['apply' => false, 'rollback' => null, 'login' => 'fred', 'name' => 'Frédéric', 'collection' => 'Ma collection'];
    foreach ($args as $arg) {
        if ($arg === '--apply') {
            $options['apply'] = true;
        } elseif (str_starts_with($arg, '--rollback=')) {
            $options['rollback'] = substr($arg, 11);
        } elseif (str_starts_with($arg, '--login=')) {
            $options['login'] = substr($arg, 8);
        } elseif (str_starts_with($arg, '--name=')) {
            $options['name'] = substr($arg, 7);
        } elseif (str_starts_with($arg, '--collection=')) {
            $options['collection'] = substr($arg, 13);
        } elseif ($arg === '--help' || $arg === '-h') {
            fwrite(STDOUT, "Usage : php bin/migrate-v1.php [--apply] [--rollback=<id>] [--login=fred] [--name=…] [--collection=…]\n");
            exit(0);
        } else {
            fwrite(STDERR, "Option inconnue : $arg\n");
            exit(2);
        }
    }

    return $options;
}

/** Copie récursive (sans suivre les liens symboliques). */
function copyTree(string $source, string $target): void
{
    if (!is_dir($target) && !mkdir($target, 0o775, true) && !is_dir($target)) {
        throw new RuntimeException("Impossible de créer $target");
    }
    foreach (scandir($source) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $from = $source . '/' . $entry;
        $to = $target . '/' . $entry;
        if (is_dir($from) && !is_link($from)) {
            copyTree($from, $to);
        } elseif (is_file($from)) {
            if (!copy($from, $to)) {
                throw new RuntimeException("Copie impossible : $from");
            }
            @chmod($to, 0o600);
        }
    }
}

/** Déplace un fichier ou un répertoire (même volume). */
function movePath(string $from, string $to): void
{
    $parent = dirname($to);
    if (!is_dir($parent) && !mkdir($parent, 0o775, true) && !is_dir($parent)) {
        throw new RuntimeException("Impossible de créer $parent");
    }
    if (!rename($from, $to)) {
        throw new RuntimeException("Déplacement impossible : $from → $to");
    }
}

/** Déplace les entrées d'un répertoire vers un autre sans rien écraser. */
function moveContents(string $from, string $to): int
{
    if (!is_dir($from)) {
        return 0;
    }
    $moved = 0;
    foreach (scandir($from) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..' || str_ends_with($entry, '.lock')) {
            continue;
        }
        if (file_exists($to . '/' . $entry)) {
            throw new RuntimeException("Cible déjà occupée : $to/$entry");
        }
        movePath($from . '/' . $entry, $to . '/' . $entry);
        $moved++;
    }

    return $moved;
}

/** @return array<string, string> empreintes sha256 indexées par chemin relatif */
function fingerprints(array $roots): array
{
    $hashes = [];
    foreach ($roots as $label => $root) {
        if (!is_dir($root)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );
        foreach ($iterator as $file) {
            /** @var SplFileInfo $file */
            if (!$file->isFile() || str_ends_with($file->getFilename(), '.lock')) {
                continue;
            }
            $path = $file->getPathname();
            $hashes[$label . '/' . ltrim(substr($path, strlen($root)), '/')] = (string) hash_file('sha256', $path);
        }
    }
    ksort($hashes);

    return $hashes;
}

function removeTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $child = $path . '/' . $entry;
        if (is_dir($child) && !is_link($child)) {
            removeTree($child);
        } else {
            @unlink($child);
        }
    }
    @rmdir($path);
}

function line(string $message = ''): void
{
    fwrite(STDOUT, $message . "\n");
}

// --- Emplacements ------------------------------------------------------------

$root = VINYLE_ROOT;
$dataDir = Config::path('data');
$mediaDir = Config::path('var') . '/media';
$collectionsDir = Config::path('collections');
$backupRoot = Config::path('var') . '/backups';

$options = options(array_slice($argv, 1));
$login = Users::normalizeLogin($options['login']);
if (!Users::validLogin($login)) {
    fwrite(STDERR, "Identifiant invalide : {$options['login']}\n");
    exit(2);
}

line('=== Migration Mes vinyles · V1 multi-collections ===');
line('Source      : ' . $dataDir . ' + ' . $mediaDir);
line('Destination : ' . $collectionsDir . '/<uuid>');
line('Compte      : ' . $login . ' (' . $options['name'] . ', administrateur)');
line('Collection  : ' . $options['collection']);
line();

// --- Retour arrière ----------------------------------------------------------

if ($options['rollback'] !== null) {
    $id = preg_replace('/[^0-9A-Za-z-]/', '', $options['rollback']) ?? '';
    if ($id === '') {
        fwrite(STDERR, "Identifiant de sauvegarde invalide.\n");
        exit(2);
    }
    $backupDir = $backupRoot . '/migration-' . $id;
    $manifestFile = $backupDir . '/MANIFEST.json';
    if (!is_file($manifestFile)) {
        fwrite(STDERR, "Sauvegarde introuvable : $manifestFile\n");
        exit(1);
    }
    $manifest = json_decode((string) file_get_contents($manifestFile), true);
    if (!is_array($manifest)) {
        fwrite(STDERR, "MANIFEST illisible.\n");
        exit(1);
    }
    if (($manifest['state'] ?? '') === 'rolled_back') {
        line('Cette sauvegarde a déjà été restaurée.');
        exit(0);
    }

    $users = Store::users()->read()['users'] ?? [];
    $collections = Store::collections()->read()['collections'] ?? [];
    $otherUsers = array_filter(is_array($users) ? $users : [], static fn (array $u): bool => ($u['id'] ?? '') !== ($manifest['user_id'] ?? ''));
    $otherCollections = array_filter(is_array($collections) ? $collections : [], static fn (array $c): bool => ($c['id'] ?? '') !== ($manifest['collection_id'] ?? ''));
    if ($otherUsers !== [] || $otherCollections !== []) {
        fwrite(STDERR, "Retour arrière refusé : d'autres comptes ou collections existent. Sauvegardez-les d'abord.\n");
        exit(1);
    }

    rollback($manifest, $backupDir, $manifestFile);
    line('Retour arrière terminé : ' . $dataDir . ' et ' . $mediaDir . ' restaurés.');
    exit(0);
}

// --- Garde-fous d'idempotence -----------------------------------------------

if (is_file($root . '/var/users.json') || is_file($root . '/var/collections.json')) {
    $existingUsers = Store::users()->read()['users'] ?? [];
    $existingCollections = Store::collections()->read()['collections'] ?? [];
    if (($existingUsers !== []) || ($existingCollections !== [])) {
        fwrite(STDERR, "Migration déjà effectuée (comptes ou collections présents). Rien n'est modifié.\n");
        exit(1);
    }
}

if (!is_file($dataDir . '/collection.json')) {
    fwrite(STDERR, "Fichier source introuvable : $dataDir/collection.json\n");
    exit(1);
}

$accountFile = $root . '/config/config.php';
$config = require $accountFile;
$passwordHash = (string) ($config['auth']['password_hash'] ?? '');
if ($passwordHash === '' || password_verify('', $passwordHash)) {
    fwrite(STDERR, "config/config.php ne contient pas de mot de passe : renseignez auth.password_hash avant de migrer.\n");
    exit(1);
}

$sourceCollection = json_decode((string) file_get_contents($dataDir . '/collection.json'), true);
if (!is_array($sourceCollection) || !is_array($sourceCollection['albums'] ?? null)) {
    fwrite(STDERR, "collection.json illisible ou invalide.\n");
    exit(1);
}
$sourceAlbums = $sourceCollection['albums'];
$albumCount = count($sourceAlbums);

$sourceUsage = is_file($dataDir . '/usage.json') ? json_decode((string) file_get_contents($dataDir . '/usage.json'), true) : null;
$usageEntries = is_array($sourceUsage) ? count($sourceUsage['entries'] ?? []) : 0;

$sourceMedia = [];
foreach (['originals', 'covers', 'thumbs'] as $kind) {
    $sourceMedia[$kind] = [];
    foreach (scandir($mediaDir . '/' . $kind) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..' || str_ends_with($entry, '.lock')) {
            continue;
        }
        if (is_file($mediaDir . '/' . $kind . '/' . $entry)) {
            $sourceMedia[$kind][] = $entry;
        }
    }
    sort($sourceMedia[$kind]);
}

line(sprintf('Contenu source : %d vinyle(s), %d entrée(s) de consommation, %d/%d/%d image(s)',
    $albumCount, $usageEntries, count($sourceMedia['originals']), count($sourceMedia['covers']), count($sourceMedia['thumbs'])));
line(sprintf('Sauvegarde prévue : %s/migration-<horodatage>/', $backupRoot));
line();

if (!$options['apply']) {
    line('Simulation uniquement : relancez avec --apply pour exécuter la migration.');
    exit(0);
}

// --- Exécution ---------------------------------------------------------------

$backupId = gmdate('Ymd-His');
$backupDir = $backupRoot . '/migration-' . $backupId;
$manifestFile = $backupDir . '/MANIFEST.json';
$userId = Text::uuid();
$collectionId = Text::uuid();
$now = Text::nowIso();

$manifest = [
    'version' => 1,
    'id' => $backupId,
    'state' => 'pending',
    'started_at' => $now,
    'user_id' => $userId,
    'login' => $login,
    'display_name' => $options['name'],
    'collection_id' => $collectionId,
    'collection_name' => $options['collection'],
    'source' => ['data' => 'var/data', 'media' => 'var/media'],
    'counts' => [
        'albums' => $albumCount,
        'usage_entries' => $usageEntries,
        'originals' => count($sourceMedia['originals']),
        'covers' => count($sourceMedia['covers']),
        'thumbs' => count($sourceMedia['thumbs']),
    ],
    'hashes' => [],
];

try {
    // 1. Sauvegarde intégrale avant toute écriture.
    if (!mkdir($backupDir, 0o700, true) && !is_dir($backupDir)) {
        throw new RuntimeException("Impossible de créer la sauvegarde : $backupDir");
    }
    copyTree($dataDir, $backupDir . '/data');
    copyTree($mediaDir, $backupDir . '/media');
    $manifest['hashes'] = fingerprints(['data' => $dataDir, 'media' => $mediaDir]);
    file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    line('1. Sauvegarde créée : ' . $backupDir);

    // 2. Collection + répertoire privé.
    Context::set($collectionId);
    Collections::create($options['collection'], $userId, $collectionId);
    line('2. Collection créée : ' . $collectionId . ' (' . $options['collection'] . ')');

    // 3. Compte administrateur : conserve le mot de passe actuel.
    $created = Users::create($login, $options['name'], Users::ADMIN, $collectionId, $userId);
    Users::setPassword($userId, $passwordHash, false);
    line('3. Compte administrateur créé : ' . $login);

    // 4. Déplacement des données.
    $collectionDir = $collectionsDir . '/' . $collectionId;
    movePath($dataDir . '/collection.json', $collectionDir . '/albums.json');
    if (is_file($dataDir . '/collection.json.lock')) {
        movePath($dataDir . '/collection.json.lock', $collectionDir . '/albums.json.lock');
    }
    if (is_file($dataDir . '/usage.json')) {
        movePath($dataDir . '/usage.json', $collectionDir . '/usage.json');
    }
    if (is_file($dataDir . '/usage.json.lock')) {
        movePath($dataDir . '/usage.json.lock', $collectionDir . '/usage.json.lock');
    }
    moveContents($dataDir . '/imports', $collectionDir . '/imports');
    moveContents($dataDir . '/backups', $collectionDir . '/backups');
    foreach (['originals', 'covers', 'thumbs'] as $kind) {
        moveContents($mediaDir . '/' . $kind, $collectionDir . '/media/' . $kind);
    }
    line('4. Données déplacées vers var/collections/' . $collectionId);

    // 5. Vérification.
    $target = json_decode((string) file_get_contents($collectionDir . '/albums.json'), true);
    $checks = [];
    $checks['vinyle(s) conservé(s)'] = is_array($target) && count($target['albums'] ?? []) === $albumCount;
    $checks['identifiants des vinyles inchangés'] = is_array($target)
        && array_column($target['albums'] ?? [], 'id') === array_column($sourceAlbums, 'id');
    $checks['empreinte de albums.json'] = hash_file('sha256', $collectionDir . '/albums.json') === hash_file('sha256', $backupDir . '/data/collection.json');
    if ($usageEntries > 0) {
        $checks['consommation conservée'] = hash_file('sha256', $collectionDir . '/usage.json') === hash_file('sha256', $backupDir . '/data/usage.json');
    }
    foreach (['originals', 'covers', 'thumbs'] as $kind) {
        $present = [];
        foreach (scandir($collectionDir . '/media/' . $kind) ?: [] as $entry) {
            if (is_file($collectionDir . '/media/' . $kind . '/' . $entry)) {
                $present[] = $entry;
            }
        }
        sort($present);
        $checks['images ' . $kind . ' (' . count($sourceMedia[$kind]) . ')'] = $present === $sourceMedia[$kind];
        $checks['source ' . $kind . ' vidée'] = (scandir($mediaDir . '/' . $kind) ?: []) === ['.', '..'] || array_values(array_diff(scandir($mediaDir . '/' . $kind) ?: [], ['.', '..'])) === [];
    }
    $missing = [];
    foreach ($target['albums'] ?? [] as $album) {
        $media = $album['media'] ?? [];
        foreach (['originals' => 'original', 'covers' => 'cover', 'thumbs' => 'thumb'] as $kind => $key) {
            $name = $media[$key] ?? null;
            if (is_string($name) && $name !== '' && !is_file($collectionDir . '/media/' . $kind . '/' . $name)) {
                $missing[] = $name;
            }
        }
    }
    $checks['références d\'images résolues'] = $missing === [];

    foreach ($checks as $label => $ok) {
        line('   ' . ($ok ? '[ok] ' : '[échec] ') . $label);
    }
    if (in_array(false, $checks, true)) {
        throw new RuntimeException('Vérification incomplète : ' . implode(', ', array_keys(array_filter($checks, static fn (bool $ok): bool => !$ok))));
    }

    $manifest['state'] = 'applied';
    $manifest['applied_at'] = Text::nowIso();
    $manifest['checks'] = $checks;
    file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    line('5. Vérifications réussies.');
    line();
    line('Migration terminée.');
    line('  Identifiant : ' . $login);
    line('  Mot de passe : celui déjà défini dans config/config.php');
    line('  Retour arrière : php bin/migrate-v1.php --rollback=' . $backupId);
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, "\nÉchec : " . $error->getMessage() . "\n");
    try {
        rollback($manifest, $backupDir, $manifestFile);
        fwrite(STDERR, "État initial restauré depuis la sauvegarde.\n");
    } catch (Throwable $restoreError) {
        fwrite(STDERR, "Restauration automatique impossible : " . $restoreError->getMessage() . "\n");
        fwrite(STDERR, "Restaurez manuellement : " . $backupDir . "/data → var/data et " . $backupDir . "/media → var/media\n");
    }
    exit(1);
}

/**
 * Remet les données d'origine et supprime le compte/la collection créés.
 *
 * @param array<string, mixed> $manifest
 */
function rollback(array $manifest, string $backupDir, string $manifestFile): void
{
    $userId = (string) ($manifest['user_id'] ?? '');
    $collectionId = (string) ($manifest['collection_id'] ?? '');

    // Compte créé.
    if ($userId !== '') {
        $usersStore = Store::users();
        $users = $usersStore->read();
        if (is_array($users['users'] ?? null)) {
            $users['users'] = array_values(array_filter($users['users'], static fn (array $u): bool => ($u['id'] ?? '') !== $userId));
            if ($users['users'] === []) {
                @unlink($usersStore->path());
                @unlink($usersStore->path() . '.lock');
            } else {
                $usersStore->write($users);
            }
        }
    }

    // Collection créée.
    if ($collectionId !== '') {
        $collectionsStore = Store::collections();
        $collections = $collectionsStore->read();
        if (is_array($collections['collections'] ?? null)) {
            $collections['collections'] = array_values(array_filter($collections['collections'], static fn (array $c): bool => ($c['id'] ?? '') !== $collectionId));
            if ($collections['collections'] === []) {
                @unlink($collectionsStore->path());
                @unlink($collectionsStore->path() . '.lock');
            } else {
                $collectionsStore->write($collections);
            }
        }
        removeTree(Config::path('collections') . '/' . $collectionId);
    }

    // Données d'origine.
    $dataDir = Config::path('data');
    $mediaDir = Config::path('var') . '/media';
    if (is_dir($backupDir . '/data')) {
        removeTree($dataDir);
        copyTree($backupDir . '/data', $dataDir);
    }
    if (is_dir($backupDir . '/media')) {
        removeTree($mediaDir);
        copyTree($backupDir . '/media', $mediaDir);
    }

    $manifest['state'] = 'rolled_back';
    $manifest['rolled_back_at'] = Text::nowIso();
    if (is_file($manifestFile)) {
        file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
