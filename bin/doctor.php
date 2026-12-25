<?php

declare(strict_types=1);

/**
 * Diagnostic de l'installation (CLI uniquement, sans secret affiché).
 * Usage : php bin/doctor.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Commande réservée à la ligne de commande.\n");
}

$root = dirname(__DIR__);
$configFile = $root . '/config/config.php';
if (!is_file($configFile)) {
    fwrite(STDOUT, "FAIL  config/config.php absent\n");
    exit(1);
}

require __DIR__ . '/../app/bootstrap.php';

use Vinyle\Collections;
use Vinyle\Config;
use Vinyle\Context;
use Vinyle\Log;
use Vinyle\Store;
use Vinyle\Users;

// Test réel d'écriture de session : doit précéder toute sortie (CLI = en-têtes figés).
$sessionSavePath = (string) ini_get('session.save_path');
$sessionTestId = '';
$sessionWritten = false;
session_name((string) Config::get('auth.session_name', 'vinyles_session'));
if (@session_start()) {
    $_SESSION['doctor'] = time();
    $sessionTestId = session_id();
    session_write_close();
    $dir = $sessionSavePath !== '' ? rtrim(explode(';', $sessionSavePath)[0], ';') : sys_get_temp_dir();
    $sessionDir = str_contains($dir, '/') ? $dir : sys_get_temp_dir();
    $sessionWritten = $sessionTestId !== '' && is_file($sessionDir . DIRECTORY_SEPARATOR . 'sess_' . $sessionTestId);
}

$failures = 0;

$report = static function (string $level, string $label, string $detail = '') use (&$failures): void {
    if ($level === 'FAIL') {
        $failures++;
    }
    printf("%-4s  %-28s %s\n", $level, $label, $detail);
};

$check = static function (bool $ok, string $label, string $detail = '') use ($report): void {
    $report($ok ? 'OK' : 'FAIL', $label, $detail);
};

// 1. Environnement PHP.
$check(PHP_VERSION_ID >= 80100, 'Version PHP', PHP_VERSION . ' (8.1 minimum requis)');
foreach (['pdo', 'json', 'mbstring', 'gd'] as $extension) {
    $check(extension_loaded($extension), 'Extension ' . $extension, extension_loaded($extension) ? '' : 'absente');
}
$report(
    'INFO',
    'Extension zip',
    class_exists('ZipArchive') ? 'ZipArchive disponible' : 'absente (repli PHP interne, archives plus lentes)'
);

// 2. Configuration.
$report('INFO', 'Débogage', Config::get('app.debug', false) ? 'activé' : 'désactivé');
$report('INFO', 'base_path', var_export(Config::get('app.base_path', ''), true));

// 3. Chemins privés : présence et écriture.
$paths = [
    'var' => Config::path('var'),
    'data' => Config::path('data'),
    'logs' => Config::path('logs'),
    'collections' => Config::path('collections'),
    'security' => Config::path('security'),
    'tmp' => Config::path('tmp'),
];
foreach ($paths as $key => $path) {
    $check(is_dir($path) && is_writable($path), 'Dossier ' . $key, $path . (is_writable($path) ? '' : ' (non inscriptible)'));
}
$mediaBackups = $paths['var'] . '/backups/media';
$report(
    'INFO',
    'Sauvegardes médias',
    is_dir($mediaBackups) ? $mediaBackups : 'aucune archive (php bin/backup-media.php)'
);

// 4. Journalisation effective.
$logFile = $paths['logs'] . '/app.log';
$written = @file_put_contents($logFile, '', FILE_APPEND);
$check($written !== false, 'Journal app.log', $written === false ? 'écriture impossible' : $logFile);
Log::init($logFile);

// 5. Comptes et collections.
try {
    $users = Users::all();
    $collections = Collections::all();
    $check($users !== [], 'Comptes', count($users) . ' compte(s)');
    $check($collections !== [], 'Collections', count($collections) . ' collection(s)');
} catch (Throwable $error) {
    $report('FAIL', 'Lecture des JSON', $error->getMessage());
    $users = [];
    $collections = [];
}

$hasAdmin = false;
foreach ($users as $user) {
    $login = (string) ($user['login'] ?? '?');
    $role = (string) ($user['role'] ?? '?');
    $collectionId = (string) ($user['collection_id'] ?? '');
    $hasAdmin = $hasAdmin || ($role === 'admin' && ($user['active'] ?? false) === true);

    $problems = [];
    if (($user['active'] ?? false) !== true) {
        $problems[] = 'désactivé';
    }
    if (!Context::valid($collectionId) || Collections::find($collectionId) === null) {
        $problems[] = 'collection introuvable';
    } else {
        Context::set($collectionId);
        $dir = Context::path();
        if (!is_dir($dir) || !is_writable($dir)) {
            $problems[] = 'dossier collection non inscriptible';
        }
        if (!is_file($dir . '/albums.json')) {
            $problems[] = 'albums.json absent';
        }
        Context::set(null);
    }
    if ((string) ($user['password_hash'] ?? '') === '') {
        $problems[] = 'mot de passe non défini';
    }

    $report(
        $problems === [] ? 'OK' : 'WARN',
        'Compte ' . $login,
        sprintf(
            '%s%s%s%s',
            $role,
            ($user['active'] ?? false) === true ? '' : ' [inactif]',
            ($user['must_change_password'] ?? false) === true ? ' [mot de passe à changer]' : '',
            $problems === [] ? '' : ' — ' . implode(', ', $problems),
        ),
    );
}
$check($hasAdmin, 'Administrateur actif', $hasAdmin ? '' : 'aucun compte administrateur actif');

// 6. Verrouillage des tentatives de connexion.
try {
    $locked = [];
    foreach (Store::security()->read()['attempts'] ?? [] as $key => $entry) {
        if (is_array($entry) && (int) ($entry['until'] ?? 0) > time()) {
            $until = date('H:i', (int) $entry['until']);
            $locked[] = substr((string) $key, 0, 10) . '… jusqu’à ' . $until;
        }
    }
    $report($locked === [] ? 'OK' : 'WARN', 'Tentatives bloquées', $locked === [] ? 'aucune' : implode(', ', $locked));
} catch (Throwable $error) {
    $report('FAIL', 'Fichier de sécurité', $error->getMessage());
}

// 6 bis. V3 : partage des collections, messagerie, jetons.
try {
    $permissions = \Vinyle\Permissions::all();
    $check(is_file($paths['var'] . '/permissions.json'), 'permissions.json', count($permissions) . ' autorisation(s)');
    $managers = [];
    foreach ($permissions as $entry) {
        if (($entry['role'] ?? null) === \Vinyle\Permissions::MANAGER) {
            $managers[(string) ($entry['collection_id'] ?? '')] = true;
        }
    }
    $orphans = [];
    foreach ($collections as $collection) {
        $collectionId = (string) ($collection['id'] ?? '');
        $ownerId = (string) ($collection['owner_user_id'] ?? '');
        if (!isset($managers[$collectionId]) && $ownerId !== '' && \Vinyle\Users::find($ownerId) !== null) {
            $orphans[] = (string) ($collection['name'] ?? $collectionId);
        }
    }
    $report(
        $orphans === [] ? 'OK' : 'WARN',
        'Gestionnaires',
        $orphans === [] ? 'chaque collection a un gestionnaire' : 'gestionnaire implicite non matérialisé : ' . implode(', ', $orphans) . ' (php bin/migrate-v3.php --apply)',
    );
    $invitations = \Vinyle\Store::invitations()->read()['invitations'] ?? [];
    $pendingInvites = 0;
    foreach (is_array($invitations) ? $invitations : [] as $entry) {
        if (is_array($entry) && ($entry['status'] ?? '') === \Vinyle\Invitations::PENDING) {
            $pendingInvites++;
        }
    }
    $report('INFO', 'Invitations', $pendingInvites . ' en attente');
    $tokens = \Vinyle\Store::tokens()->read()['tokens'] ?? [];
    $report('INFO', 'Jetons à usage unique', count(is_array($tokens) ? $tokens : []) . ' jeton(s)');
} catch (Throwable $error) {
    $report('FAIL', 'Partage V3', $error->getMessage());
}

$phpmailer = $root . '/vendor/phpmailer/PHPMailer.php';
$check(is_file($phpmailer), 'PHPMailer', is_file($phpmailer) ? 'vendor/phpmailer présent' : 'absent');
$mailConfig = \Vinyle\Mail::config();
$mailHost = trim((string) ($mailConfig['host'] ?? ''));
$mailFrom = \Vinyle\Mail::fromAddress();
$mailTransport = (string) ($mailConfig['transport'] ?? 'auto');
if ($mailTransport === 'null') {
    $report('WARN', 'Messagerie', 'transport null (aucun e-mail envoyé)');
} elseif ($mailTransport === 'smtp' || $mailHost !== '' || $mailFrom !== '') {
    $check($mailHost !== '' && $mailFrom !== '', 'Messagerie', $mailHost . ':' . (int) ($mailConfig['port'] ?? 465) . ' / ' . ($mailFrom !== '' ? $mailFrom : 'expéditeur vide'));
} else {
    $report('INFO', 'Messagerie', 'non configurée (invitations : lien affiché manuellement)');
}
$report('INFO', 'URL publique e-mails', (string) (\Vinyle\Mail::publicUrl() ?: 'déduite de la requête'));

// 7. Sessions PHP.
$savePath = (string) ini_get('session.save_path');
$sessionPath = $savePath !== '' ? rtrim(explode(';', $savePath)[0], ';') : sys_get_temp_dir();
$sessionDir = str_contains($sessionPath, '/') ? $sessionPath : sys_get_temp_dir();
$check(is_dir($sessionDir) && is_writable($sessionDir), 'Sessions PHP', $sessionDir . ' (session.save_path = ' . ($savePath !== '' ? $savePath : 'défaut') . ')');
$report('INFO', 'Session', 'name=' . Config::get('auth.session_name', 'vinyles_session') . ', gc_maxlifetime=' . ini_get('session.gc_maxlifetime'));
$check($sessionWritten, 'Écriture de session', $sessionWritten ? $sessionTestId : 'impossible (la connexion ne pourra pas être conservée)');
$https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
    || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
    || in_array(strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')), ['https'], true);
$report('INFO', 'HTTPS détecté', $https ? 'oui' : 'non (cookie Secure conditionnel)');

// 8. Configuration IA (aucune clé affichée).
$report('INFO', 'Fournisseur IA', (string) Config::get('ai.provider', '—') . ' / ' . (string) Config::get('ai.deepseek.model', '—'));
$key = (string) Config::get('ai.deepseek.api_key', '');
$report($key === '' ? 'WARN' : 'OK', 'Clé API', $key === '' ? 'vide (reconnaissance indisponible)' : 'présente');

echo "\n";
echo $failures === 0 ? "Aucun échec bloquant.\n" : $failures . " échec(s) bloquant(s).\n";
exit($failures === 0 ? 0 : 1);
