<?php

declare(strict_types=1);

/**
 * Amorçage commun : autoload, configuration, journal, fuseau horaire.
 *
 * Aucun framework, aucun gestionnaire de dépendances : le chargement des
 * classes se limite au préfixe Vinyle\ vers le dossier app/.
 */

use Vinyle\Config;
use Vinyle\Log;

define('VINYLE_ROOT', dirname(__DIR__));

spl_autoload_register(static function (string $class): void {
    $prefix = 'Vinyle\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $path = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) {
        require $path;
    }
});

$configFile = VINYLE_ROOT . '/config/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    exit('Configuration manquante : copiez config/config.example.php en config/config.php.');
}

$config = require $configFile;
if (!is_array($config)) {
    http_response_code(500);
    exit('Configuration invalide : config/config.php doit renvoyer un tableau.');
}

Config::load($config);
date_default_timezone_set('UTC');

$debug = (bool) Config::get('app.debug', false);
$logs = Config::path('logs');

// Production : aucune trace affichée au visiteur, mais tout est journalisé.
error_reporting(E_ALL);
ini_set('display_errors', $debug ? '1' : '0');
ini_set('display_startup_errors', $debug ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', $logs . '/php.log');

Log::init($logs . '/app.log');

set_exception_handler(static function (Throwable $error) use ($debug): void {
    Log::error($error->getMessage(), ['file' => $error->getFile(), 'line' => $error->getLine()]);

    $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $wantsJson = is_string($path) && str_starts_with($path, '/api/');

    if (!headers_sent()) {
        http_response_code(500);
        header($wantsJson
            ? 'Content-Type: application/json; charset=utf-8'
            : 'Content-Type: text/html; charset=utf-8');
    }

    $message = $debug ? $error->getMessage() : 'Erreur serveur.';

    echo $wantsJson
        ? json_encode(['error' => $message], JSON_UNESCAPED_UNICODE)
        : '<!doctype html><html lang="fr"><meta charset="utf-8"><title>Erreur</title>'
            . '<p style="font-family:system-ui,sans-serif;padding:2rem">'
            . htmlspecialchars($message, ENT_QUOTES, 'UTF-8')
            . '</p></html>';
});
