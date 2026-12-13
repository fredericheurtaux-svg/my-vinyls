<?php

declare(strict_types=1);

/**
 * Contrôleur frontal unique, à la racine du projet (exigence Infomaniak).
 *
 * Le serveur web local est lancé par `bin/serve.sh` :
 *   php -S localhost:8080 -t <racine> <racine>/index.php
 */

use Vinyle\Ai\ProviderError;
use Vinyle\Api;
use Vinyle\Auth;
use Vinyle\Collection;
use Vinyle\Config;
use Vinyle\Csrf;
use Vinyle\DiscographyError;
use Vinyle\HttpException;
use Vinyle\Media;
use Vinyle\NotFoundException;
use Vinyle\Request;
use Vinyle\Response;
use Vinyle\Router;
use Vinyle\View;

// Serveur de développement : ne servir que `assets/`, comme la règle .htaccess en production.
if (PHP_SAPI === 'cli-server') {
    $requested = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if (str_starts_with($requested, '/assets/')
        && !str_contains($requested, '..')
        && is_file(__DIR__ . $requested)
    ) {
        return false;
    }
}

require __DIR__ . '/app/bootstrap.php';

Auth::start();

$method = Request::method();
$path = Request::path();

// --- Images : diffusion contrôlée, hors répertoire public -------------------
if (preg_match('#^/media/(originals|covers|thumbs)/([A-Za-z0-9._-]+)$#', $path, $match) === 1) {
    if (!Auth::check()) {
        http_response_code(401);
        exit;
    }
    Media::stream($match[1], $match[2]);
}

if (str_starts_with($path, '/media/')) {
    http_response_code(404);
    exit;
}

// --- Pages ------------------------------------------------------------------
if ($path === '/login' || ($path === '/' && !Auth::check())) {
    if ($method === 'POST') {
        if (!Csrf::valid(is_string($_POST['_csrf'] ?? null) ? $_POST['_csrf'] : null)) {
            Response::html(View::render('login', ['error' => 'Session expirée, recommencez.', 'csrf' => Csrf::token()]), 419);
        }
        if (Auth::locked()) {
            Response::html(View::render('login', ['error' => 'Trop de tentatives. Réessayez dans quelques minutes.', 'csrf' => Csrf::token()]), 429);
        }
        if (Auth::attempt((string) ($_POST['password'] ?? ''))) {
            Auth::recordSuccess();
            Auth::login();
            Csrf::rotate();
            Response::redirect('/');
        }
        Auth::recordFailure();
        Response::html(View::render('login', ['error' => 'Mot de passe incorrect.', 'csrf' => Csrf::token()]), 401);
    }

    if (Auth::check()) {
        Response::redirect('/');
    }

    Response::html(View::render('login', ['error' => null, 'csrf' => Csrf::token()]));
}

if ($path === '/logout') {
    Auth::logout();
    Response::redirect('/login');
}

if (!Auth::check()) {
    Response::redirect('/login');
}

// --- API --------------------------------------------------------------------
if (str_starts_with($path, '/api/')) {
    if (!Auth::check()) {
        Response::error('Authentification requise.', 401);
    }

    if ($method !== 'GET' && !Csrf::valid(Request::csrfToken())) {
        Response::error('Jeton CSRF invalide.', 419);
    }

    $router = new Router();

    $router->add('GET', '/api/meta', static fn (): never => Api::meta());
    $router->add('GET', '/api/collection', static fn (): never => Api::collection());
    $router->add('POST', '/api/albums', static fn (): never => Api::createAlbum());
    $router->add('PATCH', '/api/albums/{id}', static fn (array $p): never => Api::patchAlbum((string) $p['id']));
    $router->add('DELETE', '/api/albums/{id}', static fn (array $p): never => Api::deleteAlbum((string) $p['id']));
    $router->add('POST', '/api/albums/owner', static fn (): never => Api::assignOwner());
    $router->add('POST', '/api/valuation', static fn (): never => Api::valueAlbums());
    $router->add('GET', '/api/usage', static fn (): never => Api::usage());

    $router->add('GET', '/api/artists/search', static fn (): never => Api::searchArtists());
    $router->add('GET', '/api/artists/{id}/albums', static fn (array $p): never => Api::artistAlbums((string) $p['id']));

    $router->add('POST', '/api/imports', static fn (): never => Api::createImport());
    $router->add('GET', '/api/imports', static fn (): never => Api::listImports());
    $router->add('GET', '/api/imports/{id}', static fn (array $p): never => Api::importState((string) $p['id']));
    $router->add('POST', '/api/imports/{id}/photos', static fn (array $p): never => Api::addPhoto((string) $p['id']));
    $router->add('POST', '/api/imports/{id}/next', static fn (array $p): never => Api::analyzeNext((string) $p['id']));
    $router->add('POST', '/api/imports/{id}/close', static fn (array $p): never => Api::closeImport((string) $p['id']));

    $router->add('GET', '/api/export.csv', static fn (): never => Api::exportCsv());
    $router->add('GET', '/api/backup', static fn (): never => Api::backup());

    try {
        if (!$router->dispatch($method, $path)) {
            Response::error('Route inconnue.', 404);
        }
    } catch (NotFoundException $error) {
        Response::error($error->getMessage(), 404);
    } catch (ProviderError $error) {
        Response::error($error->getMessage(), 502, ['reason' => $error->reason()]);
    } catch (DiscographyError $error) {
        Response::error($error->getMessage(), 502, ['reason' => $error->reason()]);
    } catch (HttpException $error) {
        Response::error('Service de reconnaissance injoignable.', 504, ['reason' => $error->reason()]);
    } catch (RuntimeException $error) {
        Response::error($error->getMessage(), 400);
    }

    Response::error('Route inconnue.', 404);
}

// --- Application ------------------------------------------------------------
if ($path !== '/') {
    Response::html(View::render('not-found'), 404);
}

Response::html(View::render('app', [
    'counters' => ['total' => count(Collection::albums())],
    'csrf' => Csrf::token(),
    'appName' => (string) Config::get('app.name', 'Mes vinyles'),
]));
