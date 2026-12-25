<?php

declare(strict_types=1);

/**
 * Migration des données V2 vers le schéma V3 (partage des collections en
 * lecture seule : autorisations explicites, invitations, jetons).
 *
 * Utilisation :
 *   php bin/migrate-v3.php                  simulation (aucune écriture)
 *   php bin/migrate-v3.php --apply          applique la migration
 *   php bin/migrate-v3.php --rollback=<id>  restaure la sauvegarde préalable
 *
 * La migration est idempotente et non destructive : elle matérialise les
 * autorisations `manager` des collections existantes (déjà implicites via
 * `owner_user_id`), crée les fichiers V3 vides s'ils manquent, et ne touche
 * ni aux comptes, ni aux mots de passe, ni aux albums, ni aux médias.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../app/bootstrap.php';

use Vinyle\Collections;
use Vinyle\Config;
use Vinyle\Permissions;
use Vinyle\Text;
use Vinyle\Users;

/** @param list<string> $args @return array{apply:bool,rollback:?string,help:bool} */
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
    line('Migration V2 → V3 de « Mes vinyles »');
    line();
    line('  php bin/migrate-v3.php                    simulation (aucune écriture)');
    line('  php bin/migrate-v3.php --apply            applique la migration');
    line('  php bin/migrate-v3.php --rollback=<id>    restaure la sauvegarde <id>');
    line();
    line('La migration crée les autorisations de gestion des collections existantes');
    line('et les fichiers de partage, sans modifier les comptes ni les albums.');
}

/**
 * Autorisations de gestion à créer (gestionnaire implicite d'une collection).
 *
 * @return list<array{user:string,collection:string,label:string}>
 */
function pendingGrants(): array
{
    $users = [];
    foreach (Users::all() as $user) {
        $id = (string) ($user['id'] ?? '');
        if ($id !== '') {
            $users[$id] = $user;
        }
    }
    $existing = [];
    foreach (Permissions::all() as $entry) {
        $existing[(string) ($entry['user_id'] ?? '') . '|' . (string) ($entry['collection_id'] ?? '')] = true;
    }

    $grants = [];
    foreach (Collections::all() as $collection) {
        $collectionId = (string) ($collection['id'] ?? '');
        $ownerId = (string) ($collection['owner_user_id'] ?? '');
        if ($collectionId === '' || $ownerId === '' || !isset($users[$ownerId])) {
            continue;
        }
        if (isset($existing[$ownerId . '|' . $collectionId])) {
            continue;
        }
        $name = (string) ($collection['name'] ?? $collectionId);
        $login = (string) ($users[$ownerId]['login'] ?? $ownerId);
        $grants[] = [
            'user' => $ownerId,
            'collection' => $collectionId,
            'label' => "Collection « $name » — gestionnaire $login",
        ];
    }

    return $grants;
}

/**
 * Fichiers V3 vides à créer s'ils n'existent pas.
 *
 * @return list<array{key:string,label:string,data:array<string,mixed>}>
 */
function pendingFiles(): array
{
    $var = Config::path('var');
    $out = [];
    if (!is_file($var . '/permissions.json')) {
        $out[] = [
            'key' => 'permissions.json',
            'label' => 'var/permissions.json — autorisations par collection',
            'data' => ['version' => 1, 'permissions' => [], 'updated_at' => Text::nowIso()],
        ];
    }
    if (!is_file($var . '/invitations.json')) {
        $out[] = [
            'key' => 'invitations.json',
            'label' => 'var/invitations.json — invitations de lecteurs',
            'data' => ['version' => 1, 'invitations' => [], 'updated_at' => Text::nowIso()],
        ];
    }
    if (!is_file($var . '/tokens.json')) {
        $out[] = [
            'key' => 'tokens.json',
            'label' => 'var/tokens.json — jetons à usage unique',
            'data' => ['version' => 1, 'tokens' => [], 'updated_at' => Text::nowIso()],
        ];
    }

    return $out;
}

/** @param array<string, mixed> $manifest */
function saveManifest(string $backupDir, array $manifest): void
{
    file_put_contents(
        $backupDir . '/MANIFEST.json',
        json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
    );
}

function validRelativePath(string $path): bool
{
    return in_array($path, [
        'users.json',
        'collections.json',
        'permissions.json',
        'invitations.json',
        'tokens.json',
    ], true);
}

function rollback(string $id): int
{
    if (!preg_match('/^[A-Za-z0-9._-]+$/', $id)) {
        line('[échec] Identifiant de sauvegarde invalide.');
        return 1;
    }
    $backupDir = Config::path('var') . '/backups/migration-v3-' . $id;
    $manifestFile = $backupDir . '/MANIFEST.json';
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
    foreach ($files as $relative => $meta) {
        $relative = (string) $relative;
        if (!validRelativePath($relative)) {
            line("[échec] Chemin refusé : $relative");
            return 1;
        }
        $target = $var . '/' . $relative;
        if (empty($meta['existed'])) {
            if (is_file($target)) {
                @unlink($target);
                line("[ok] Supprimé (créé par la migration) : var/$relative");
            }
            continue;
        }
        $source = $backupDir . '/files/' . $relative;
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

$grants = pendingGrants();
$files = pendingFiles();

line('Migration V2 → V3 de « Mes vinyles »');
line();

if ($grants === [] && $files === []) {
    line('[ok] Déjà migré : aucune écriture nécessaire.');
    exit(0);
}

foreach ($files as $file) {
    line('  • ' . $file['label']);
}
foreach ($grants as $grant) {
    line('  • Autorisation : ' . $grant['label']);
}
line();

if (!$options['apply']) {
    line('Simulation : aucune écriture effectuée. Relancez avec --apply pour appliquer.');
    exit(0);
}

$var = Config::path('var');
$id = gmdate('Ymd-His');
$backupRoot = $var . '/backups';
$backupDir = $backupRoot . '/migration-v3-' . $id;
$suffix = 1;
while (is_dir($backupDir)) {
    $backupDir = $backupRoot . '/migration-v3-' . $id . '-' . $suffix++;
}
if (!mkdir($backupDir . '/files', 0o775, true) && !is_dir($backupDir . '/files')) {
    line('[échec] Impossible de créer la sauvegarde préalable.');
    exit(1);
}

$manifest = [
    'version' => 1,
    'kind' => 'migration-v3',
    'id' => substr(basename($backupDir), strlen('migration-v3-')),
    'state' => 'pending',
    'started_at' => Text::nowIso(),
    'source' => 'var/ (schéma V2)',
    'files' => [],
    'changes' => [],
];
saveManifest($backupDir, $manifest);

$allKeys = array_values(array_unique(array_merge(
    ['users.json', 'collections.json'],
    array_map(static fn (array $f): string => $f['key'], $files),
)));

try {
    // 1. Sauvegarde intégrale des fichiers JSON globaux avant toute écriture.
    foreach ($allKeys as $relative) {
        $source = $var . '/' . $relative;
        $existed = is_file($source);
        $manifest['files'][$relative] = ['existed' => $existed, 'sha256' => null, 'bytes' => 0];
        if ($existed) {
            $target = $backupDir . '/files/' . $relative;
            if (!copy($source, $target)) {
                throw new RuntimeException("Sauvegarde impossible : $relative");
            }
            @chmod($target, 0o600);
            $manifest['files'][$relative]['sha256'] = hash_file('sha256', $source);
            $manifest['files'][$relative]['bytes'] = (int) filesize($source);
        }
    }
    saveManifest($backupDir, $manifest);
    line('[ok] Sauvegarde préalable : ' . $backupDir);

    // 2. Création des fichiers V3 manquants.
    foreach ($files as $file) {
        $path = $var . '/' . $file['key'];
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
        $json = json_encode($file['data'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        if (file_put_contents($tmp, $json) === false || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Écriture impossible : var/' . $file['key']);
        }
        @chmod($path, 0o640);
        $manifest['changes'][] = $file['label'];
        line('[ok] Créé : var/' . $file['key']);
    }

    // 3. Autorisations explicites de gestion (idempotent via Store::mutate).
    $admin = null;
    foreach (Users::all() as $user) {
        if (($user['role'] ?? null) === Users::ADMIN) {
            $admin = (string) $user['id'];
            break;
        }
    }
    foreach ($grants as $grant) {
        Permissions::grant($grant['user'], $grant['collection'], Permissions::MANAGER, $admin ?? $grant['user']);
        $manifest['changes'][] = 'Autorisation : ' . $grant['label'];
        line('[ok] Autorisé : ' . $grant['label']);
    }

    // 4. Vérifications.
    if (pendingGrants() !== []) {
        throw new RuntimeException('Autorisations incomplètes après migration.');
    }
    if (pendingFiles() !== []) {
        throw new RuntimeException('Fichiers V3 manquants après migration.');
    }
    foreach (['users.json', 'collections.json'] as $relative) {
        $before = $manifest['files'][$relative]['sha256'] ?? null;
        if ($before !== null && hash_file('sha256', $var . '/' . $relative) !== $before) {
            throw new RuntimeException("Fichier modifié inopinément : $relative");
        }
    }

    $manifest['state'] = 'applied';
    $manifest['applied_at'] = Text::nowIso();
    saveManifest($backupDir, $manifest);
    line('[ok] Vérifications réussies.');
    line();
    line('Migration terminée. Retour possible :');
    line('  php bin/migrate-v3.php --rollback=' . $manifest['id']);
    exit(0);
} catch (Throwable $error) {
    line('[échec] ' . $error->getMessage());
    line('Restauration de la sauvegarde préalable…');
    rollback($manifest['id']);
    line('Migration annulée : les données précédentes ont été remises en place.');
    exit(1);
}
