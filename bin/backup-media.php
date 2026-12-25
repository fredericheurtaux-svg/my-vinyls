<?php

declare(strict_types=1);

/**
 * Sauvegarde périodique des médias (pochettes, miniatures, originaux) par
 * collection. Conçue pour une tâche planifiée (cron Infomaniak) ou un appel
 * manuel en ligne de commande ; aucun traitement permanent n'est lancé.
 *
 * Utilisation :
 *   php bin/backup-media.php                  sauvegarde si les médias ont changé
 *   php bin/backup-media.php --force          force une nouvelle archive
 *   php bin/backup-media.php --dry-run        affiche le travail sans écrire
 *   php bin/backup-media.php --no-originals   exclut les photographies originales
 *   php bin/backup-media.php --collection=<uuid>
 *   php bin/backup-media.php --keep=<n>       nombre d'archives conservées
 *
 * Les archives sont écrites sous `var/backups/media/<collection>/` (hors racine
 * web) et ne contiennent que des images : ni clé API, ni compte, ni JSON privé.
 * Une rotation supprime les archives les plus anciennes au-delà de la limite.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../app/bootstrap.php';

use Vinyle\Collections;
use Vinyle\Config;
use Vinyle\Context;
use Vinyle\Media;
use Vinyle\Text;
use Vinyle\Zip;

/**
 * @param list<string> $args
 * @return array{dry:bool,force:bool,originals:bool,collection:?string,keep:?int,help:bool}
 */
function options(array $args): array
{
    $options = [
        'dry' => false,
        'force' => false,
        'originals' => true,
        'collection' => null,
        'keep' => null,
        'help' => false,
    ];
    foreach ($args as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            $options['help'] = true;
        } elseif ($arg === '--dry-run') {
            $options['dry'] = true;
        } elseif ($arg === '--force') {
            $options['force'] = true;
        } elseif ($arg === '--no-originals') {
            $options['originals'] = false;
        } elseif (str_starts_with($arg, '--collection=')) {
            $options['collection'] = substr($arg, strlen('--collection='));
        } elseif (str_starts_with($arg, '--keep=')) {
            $raw = substr($arg, strlen('--keep='));
            if (!ctype_digit($raw) || (int) $raw < 1) {
                line('[erreur] --keep attend un entier positif.');
                exit(2);
            }
            $options['keep'] = (int) $raw;
        } else {
            line('[erreur] Option inconnue : ' . $arg);
            usage();
            exit(2);
        }
    }

    return $options;
}

function usage(): void
{
    line('Sauvegarde des médias par collection (Mes vinyles).');
    line();
    line('Options :');
    line('  --force                créer une archive même sans changement');
    line('  --dry-run              simulation, aucune écriture');
    line('  --no-originals         exclure les photographies originales');
    line('  --collection=<uuid>    limiter à une collection');
    line('  --keep=<n>             archives conservées par collection');
    line('  --help                 afficher cette aide');
}

function line(string $message = ''): void
{
    echo $message . PHP_EOL;
}

/**
 * Liste les images d'un dossier de médias, de façon déterministe.
 *
 * @return list<string> noms de fichiers
 */
function mediaFiles(string $dir): array
{
    if (!is_dir($dir)) {
        return [];
    }
    $names = [];
    $entries = scandir($dir);
    if ($entries === false) {
        return [];
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
            continue;
        }
        $path = $dir . '/' . $entry;
        if (is_link($path) || !is_file($path) || !Media::validName($entry)) {
            continue;
        }
        $extension = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            continue;
        }
        $names[] = $entry;
    }
    sort($names, SORT_STRING);

    return $names;
}

/**
 * @param list<array{kind:string,name:string,path:string,bytes:int,mtime:int}> $files
 */
function fingerprint(array $files): string
{
    $context = hash_init('sha256');
    foreach ($files as $file) {
        hash_update($context, $file['kind'] . '/' . $file['name'] . '|' . $file['bytes'] . '|' . $file['mtime'] . "\n");
    }

    return hash_final($context);
}

/**
 * @return array<string, mixed>
 */
function readState(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    $raw = @file_get_contents($file);
    if ($raw === false || $raw === '') {
        return [];
    }
    $data = json_decode($raw, true);

    return is_array($data) ? $data : [];
}

function writeAtomic(string $target, string $contents, int $mode = 0o640): void
{
    $tmp = $target . '.tmp.' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $contents, LOCK_EX) === false) {
        throw new RuntimeException('Écriture impossible : ' . basename($target));
    }
    @chmod($tmp, $mode);
    if (!rename($tmp, $target)) {
        @unlink($tmp);
        throw new RuntimeException('Remplacement impossible : ' . basename($target));
    }
}

/**
 * Écrit l'archive ZIP des médias d'une collection.
 *
 * @param list<array{kind:string,name:string,path:string,bytes:int,mtime:int}> $files
 * @param array<string, mixed> $manifest
 */
function writeArchive(string $target, array $files, array $manifest): void
{
    $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($manifestJson === false) {
        throw new RuntimeException('Manifeste impossible à produire.');
    }

    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Création de l\'archive impossible.');
        }
        try {
            $zip->addFromString('manifest.json', $manifestJson);
            foreach ($files as $file) {
                $zip->addFile($file['path'], 'media/' . $file['kind'] . '/' . $file['name']);
            }
            if (!$zip->close()) {
                throw new RuntimeException('Écriture de l\'archive impossible.');
            }
        } finally {
            // Libère les descripteurs ouverts par ZipArchive en cas d'échec.
            if (is_file($target) && @filesize($target) === 0) {
                @unlink($target);
            }
        }

        return;
    }

    $entries = ['manifest.json' => ['data' => $manifestJson]];
    foreach ($files as $file) {
        $entries['media/' . $file['kind'] . '/' . $file['name']] = ['path' => $file['path']];
    }
    Zip::write($target, $entries);
}

/**
 * Supprime les archives au-delà du nombre conservé.
 *
 * @return list<string> noms supprimés
 */
function rotate(string $dir, string $keepName, int $keep): array
{
    $names = [];
    foreach (scandir($dir) ?: [] as $entry) {
        if (preg_match('/^media-[0-9]{8}-[0-9]{6}(-[0-9]+)?\.zip$/', $entry) === 1) {
            $names[] = $entry;
        }
    }
    rsort($names, SORT_STRING);
    $kept = [$keepName];
    $removed = [];
    foreach ($names as $name) {
        if ($name === $keepName) {
            continue;
        }
        if (count($kept) < $keep) {
            $kept[] = $name;
            continue;
        }
        if (@unlink($dir . '/' . $name)) {
            $removed[] = $name;
        }
    }

    return $removed;
}

$options = options(array_slice($argv, 1));
if ($options['help']) {
    usage();
    exit(0);
}

$backupRoot = Config::path('var') . '/backups/media';
if (!is_dir($backupRoot) && !mkdir($backupRoot, 0o775, true) && !is_dir($backupRoot)) {
    line('[échec] Impossible de préparer le dossier de sauvegarde.');
    exit(1);
}

$keep = $options['keep'] ?? max(1, (int) Config::get('storage.keep_media_backups', 2));

$lockPath = $backupRoot . '/.lock';
$lock = fopen($lockPath, 'c');
if ($lock === false) {
    line('[échec] Verrouillage impossible.');
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    fclose($lock);
    line('[info] Une sauvegarde des médias est déjà en cours.');
    exit(0);
}

$collections = Collections::all();
if ($options['collection'] !== null) {
    if (!Context::valid($options['collection'])) {
        flock($lock, LOCK_UN);
        fclose($lock);
        line('[erreur] Identifiant de collection invalide.');
        exit(2);
    }
    $matched = array_values(array_filter(
        $collections,
        static fn (array $collection): bool => ($collection['id'] ?? null) === $options['collection'],
    ));
    if ($matched === []) {
        flock($lock, LOCK_UN);
        fclose($lock);
        line('[erreur] Collection introuvable.');
        exit(2);
    }
    $collections = $matched;
}

line('Sauvegarde des médias — ' . gmdate('Y-m-d H:i:s') . ' UTC');
if ($options['dry']) {
    line('(simulation : aucune écriture)');
}
line();

$kinds = $options['originals'] ? ['originals', 'covers', 'thumbs'] : ['covers', 'thumbs'];
$failures = 0;
$created = 0;

try {
    foreach ($collections as $collection) {
        $id = (string) ($collection['id'] ?? '');
        $name = (string) ($collection['name'] ?? 'Collection');
        if (!Context::valid($id)) {
            continue;
        }
        $mediaDir = Context::dir($id) . '/media';
        if (!is_dir($mediaDir)) {
            continue;
        }

        $files = [];
        $bytes = 0;
        foreach ($kinds as $kind) {
            foreach (mediaFiles($mediaDir . '/' . $kind) as $fileName) {
                $path = $mediaDir . '/' . $kind . '/' . $fileName;
                $size = (int) filesize($path);
                $files[] = [
                    'kind' => $kind,
                    'name' => $fileName,
                    'path' => $path,
                    'bytes' => $size,
                    'mtime' => (int) filemtime($path),
                ];
                $bytes += $size;
            }
        }
        if ($files === []) {
            line('[—] ' . $name . ' : aucun média' . ($options['originals'] ? '' : ' (originaux exclus)') . '.');
            continue;
        }

        $targetDir = $backupRoot . '/' . $id;
        $stateFile = $targetDir . '/state.json';
        $state = readState($stateFile);
        $print = fingerprint($files);
        $originals = $options['originals'] ? 1 : 0;

        if (
            !$options['force']
            && ($state['fingerprint'] ?? null) === $print
            && (int) ($state['originals'] ?? 0) === $originals
            && is_file($targetDir . '/' . (string) ($state['archive'] ?? ''))
        ) {
            line('[=] ' . $name . ' : inchangé (' . count($files) . ' fichiers).');
            continue;
        }

        if ($options['dry']) {
            line('[sim] ' . $name . ' : ' . count($files) . ' fichiers, ' . number_format($bytes / 1048576, 2, ',', ' ') . ' Mo.');
            continue;
        }

        if (!is_dir($targetDir) && !mkdir($targetDir, 0o775, true) && !is_dir($targetDir)) {
            line('[échec] ' . $name . ' : dossier de sauvegarde inaccessible.');
            $failures++;
            continue;
        }

        $stamp = gmdate('Ymd-His');
        $archiveName = 'media-' . $stamp . '.zip';
        $suffix = 1;
        while (is_file($targetDir . '/' . $archiveName)) {
            $archiveName = 'media-' . $stamp . '-' . $suffix++ . '.zip';
        }
        $tmp = $targetDir . '/.' . $archiveName . '.tmp';
        @unlink($tmp);

        try {
            $manifest = [
                'version' => 1,
                'kind' => 'media-backup',
                'collection_id' => $id,
                'collection_name' => $name,
                'created_at' => Text::nowIso(),
                'include_originals' => $options['originals'],
                'files' => count($files),
                'bytes' => $bytes,
                'fingerprint' => $print,
            ];
            writeArchive($tmp, $files, $manifest);
            @chmod($tmp, 0o640);
            if (!rename($tmp, $targetDir . '/' . $archiveName)) {
                throw new RuntimeException('Archive finale impossible à écrire.');
            }
            $removed = rotate($targetDir, $archiveName, $keep);
            writeAtomic($stateFile, json_encode([
                'version' => 1,
                'fingerprint' => $print,
                'originals' => $originals,
                'archive' => $archiveName,
                'files' => count($files),
                'bytes' => $bytes,
                'created_at' => $manifest['created_at'],
                'archive_bytes' => (int) filesize($targetDir . '/' . $archiveName),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');

            line(
                '[ok] ' . $name . ' : ' . count($files) . ' fichiers, '
                . number_format($bytes / 1048576, 2, ',', ' ') . ' Mo → ' . $archiveName
                . ($removed !== []
                    ? ' (rotation : ' . count($removed) . (count($removed) === 1 ? ' ancienne archive supprimée' : ' anciennes archives supprimées') . ')'
                    : ''),
            );
            $created++;
        } catch (Throwable $error) {
            @unlink($tmp);
            line('[échec] ' . $name . ' : ' . $error->getMessage());
            $failures++;
        }
        unset($files);
    }
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}

line();
line($options['dry']
    ? 'Simulation terminée.'
    : ($failures === 0
        ? 'Terminé : ' . $created . ' archive(s) créée(s).'
        : 'Terminé avec ' . $failures . ' échec(s).'));

exit($failures === 0 ? 0 : 1);
