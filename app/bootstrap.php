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

if ((bool) Config::get('app.debug', false)) {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
} else {
    error_reporting(E_ALL);
    ini_set('display_errors', '0');
}

Log::init(Config::path('logs') . '/app.log');

set_exception_handler(static function (Throwable $error): void {
    Log::error($error->getMessage(), ['file' => $error->getFile(), 'line' => $error->getLine()]);
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(
        ['error' => (bool) Config::get('app.debug', false) ? $error->getMessage() : 'Erreur serveur.'],
        JSON_UNESCAPED_UNICODE,
    );
});
