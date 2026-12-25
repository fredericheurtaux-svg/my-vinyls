<?php

declare(strict_types=1);

/**
 * Contrôleur frontal unique, à la racine du projet (exigence Infomaniak).
 *
 * Chaque requête authentifiée est rattachée à la collection résolue côté
 * serveur (app/Context.php) : aucun identifiant de collection ne vient du
 * navigateur.
 *
 * Le serveur web local est lancé par `bin/serve.sh` :
 *   php -S localhost:8080 -t <racine> <racine>/index.php
 */

use Vinyle\Account;
use Vinyle\Admin;
use Vinyle\Ai\ProviderError;
use Vinyle\Api;
use Vinyle\Auth;
use Vinyle\Collection;
use Vinyle\Collections;
use Vinyle\Config;
use Vinyle\Csrf;
use Vinyle\DiscographyError;
use Vinyle\Export;
use Vinyle\HttpException;
use Vinyle\Media;
use Vinyle\NotFoundException;
use Vinyle\QuotaExceeded;
use Vinyle\Request;
use Vinyle\Response;
use Vinyle\Restore;
use Vinyle\Router;
use Vinyle\Settings;
use Vinyle\Text;
use Vinyle\Users;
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
    // La collection est celle de la session : un fichier d'une autre collection
    // est introuvable (Media::path ne quitte jamais le dossier de la session).
    if (!Auth::check() || Auth::mustChangePassword()) {
        http_response_code(401);
        exit;
    }
    Media::stream($match[1], $match[2]);
}

if (str_starts_with($path, '/media/')) {
    http_response_code(404);
    exit;
}

// --- Connexion --------------------------------------------------------------
if ($path === '/login' || ($path === '/' && !Auth::check())) {
    if (Users::all() === []) {
        Response::html(View::render('login', [
            'error' => 'Aucun compte configuré sur ce serveur : la migration V1 n\'a pas encore été exécutée (php bin/migrate-v1.php --apply).',
            'csrf' => Csrf::token(),
            'login' => '',
        ]), 503);
    }

    if ($method === 'POST') {
        $login = Users::normalizeLogin((string) ($_POST['login'] ?? ''));
        $token = is_string($_POST['_csrf'] ?? null) ? $_POST['_csrf'] : null;
        $data = ['error' => null, 'csrf' => Csrf::token(), 'login' => $login];
        // array_merge (et non `+`) : le message doit écraser la clé `error` existante.
        $fail = static function (string $message, int $status) use ($data): never {
            Response::html(View::render('login', array_merge($data, ['error' => $message])), $status);
        };

        if (!Csrf::valid($token)) {
            $fail('Session expirée, recommencez.', 419);
        }
        if (Auth::locked($login)) {
            $fail('Trop de tentatives. Réessayez dans quelques minutes.', 429);
        }

        $user = Auth::attempt($login, (string) ($_POST['password'] ?? ''));
        if ($user !== null) {
            Auth::recordSuccess($login);
            Auth::login($user);
            Response::redirect(!empty($user['must_change_password']) ? '/password' : '/');
        }

        Auth::recordFailure($login);
        $fail('Identifiant ou mot de passe incorrect.', 401);
    }

    if (Auth::check()) {
        Response::redirect('/');
    }

    Response::html(View::render('login', ['error' => null, 'csrf' => Csrf::token(), 'login' => '']));
}

// --- Déconnexion : réservée au POST protégé par CSRF ------------------------
if ($path === '/logout') {
    if ($method === 'POST') {
        if (!Csrf::valid(Request::csrfToken())) {
            Response::html(View::render('not-found'), 419);
        }
        Auth::logout();
        Response::redirect('/login');
    }

    Response::redirect(Auth::check() ? '/' : '/login');
}

if (!Auth::check()) {
    if (str_starts_with($path, '/api/')) {
        Response::error('Authentification requise.', 401);
    }
    Response::redirect('/login');
}

// --- API --------------------------------------------------------------------
if (str_starts_with($path, '/api/')) {
    if (Auth::mustChangePassword()) {
        Response::error('Vous devez d\'abord changer votre mot de passe.', 403, ['reason' => 'password_change_required']);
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
    $router->add('POST', '/api/albums/speed', static fn (): never => Api::assignSpeed());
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
    $router->add('GET', '/api/export.json', static fn (): never => Api::exportJson());
    $router->add('GET', '/api/backup', static fn (): never => Api::backup());

    // Espace personnel : informations du compte, consommation, préférences.
    $router->add('GET', '/api/account', static fn (): never => Response::json(['account' => Account::summary()]));
    $router->add('GET', '/api/account/usage', static function (): never {
        $month = Request::query('month', '');
        $month = is_string($month) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1 ? $month : '';
        Response::json(Account::usage($month));
    });
    $router->add('PATCH', '/api/account', static fn (): never => Response::json(['account' => Account::update(Request::payload())]));

    // Personnalisation de la collection (propriétaires, catégories, styles, affichage).
    $router->add('GET', '/api/settings', static fn (): never => Response::json(['settings' => Settings::read()]));
    $router->add('PATCH', '/api/settings', static fn (): never => Response::json(['settings' => Settings::update(Request::payload())]));
    foreach (['owner' => 'owner', 'category' => 'category'] as $kind) {
        $router->add('POST', '/api/settings/' . $kind . '/remove', static function () use ($kind): never {
            $payload = Request::payload();
            $name = is_string($payload['name'] ?? null) ? $payload['name'] : '';
            $reassign = Text::clean($payload['reassign'] ?? null, 60);
            Response::json(Settings::remove($kind, $name, $reassign));
        });
    }

    // Restauration d'une collection depuis une sauvegarde (analyse puis application confirmée).
    $router->add('POST', '/api/restore/check', static fn (): never => Response::json(['report' => Restore::check($_FILES['archive'] ?? [])]));
    $router->add('POST', '/api/restore/apply', static function (): never {
        $payload = Request::payload();
        $token = is_string($payload['token'] ?? null) ? $payload['token'] : '';
        $confirm = is_string($payload['confirm'] ?? null) ? $payload['confirm'] : '';
        Response::json(['result' => Restore::apply($token, $confirm)]);
    });

    // Administration du site (comptes uniquement, jamais le contenu des collections).
    $router->add('GET', '/api/admin/users', static fn (): never => Admin::users());
    $router->add('POST', '/api/admin/users', static fn (): never => Admin::create());
    $router->add('PATCH', '/api/admin/users/{id}', static fn (array $p): never => Admin::updateProfile((string) $p['id']));
    $router->add('POST', '/api/admin/users/{id}/active', static fn (array $p): never => Admin::setActive((string) $p['id']));
    $router->add('POST', '/api/admin/users/{id}/password', static fn (array $p): never => Admin::resetPassword((string) $p['id']));
    $router->add('POST', '/api/admin/users/{id}/ai', static fn (array $p): never => Admin::setAi((string) $p['id']));
    $router->add('POST', '/api/admin/users/{id}/quotas', static fn (array $p): never => Admin::setQuotas((string) $p['id']));
    $router->add('GET', '/api/admin/overview', static fn (): never => Admin::overview());

    try {
        if (!$router->dispatch($method, $path)) {
            Response::error('Route inconnue.', 404);
        }
    } catch (QuotaExceeded $error) {
        Response::error($error->getMessage(), 429, array_merge(['reason' => $error->reason()], $error->details()));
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

// --- Pages protégées --------------------------------------------------------
if (Auth::mustChangePassword() && $path !== '/password') {
    Response::redirect('/password');
}

if ($path === '/password') {
    $data = [
        'error' => null,
        'notice' => null,
        'csrf' => Csrf::token(),
        'mustChange' => Auth::mustChangePassword(),
        'login' => (string) (Auth::user()['login'] ?? ''),
        'displayName' => (string) (Auth::user()['display_name'] ?? ''),
        'appName' => (string) Config::get('app.name', 'Mes vinyles'),
    ];

    if ($method === 'POST') {
        $token = is_string($_POST['_csrf'] ?? null) ? $_POST['_csrf'] : null;
        $new = (string) ($_POST['password'] ?? '');
        $confirm = (string) ($_POST['confirm'] ?? '');
        $current = $data['mustChange'] ? null : (string) ($_POST['current'] ?? '');

        $fail = static function (string $message, int $status) use ($data): never {
            Response::html(View::render('password', array_merge($data, ['error' => $message])), $status);
        };

        if (!Csrf::valid($token)) {
            $fail('Session expirée, recommencez.', 419);
        }
        if ($new !== $confirm) {
            $fail('Les deux mots de passe ne correspondent pas.', 422);
        }

        try {
            Auth::changePassword($current, $new);
            Response::redirect('/');
        } catch (RuntimeException $error) {
            $fail($error->getMessage(), 422);
        }
    }

    Response::html(View::render('password', $data));
}

if ($path === '/admin') {
    if (!Auth::isAdmin()) {
        Response::html(View::render('not-found'), 403);
    }

    Response::html(View::render('admin', [
        'csrf' => Csrf::token(),
        'appName' => (string) Config::get('app.name', 'Mes vinyles'),
        'displayName' => (string) (Auth::user()['display_name'] ?? ''),
        'login' => (string) (Auth::user()['login'] ?? ''),
        'userId' => (string) Auth::id(),
    ]));
}

// --- Application ------------------------------------------------------------
if ($path !== '/') {
    Response::html(View::render('not-found'), 404);
}

$user = Auth::user();

Response::html(View::render('app', [
    'counters' => ['total' => count(Collection::albums())],
    'settings' => Settings::read(),
    'csrf' => Csrf::token(),
    'appName' => (string) Config::get('app.name', 'Mes vinyles'),
    'user' => [
        'login' => (string) $user['login'],
        'display_name' => (string) $user['display_name'],
        'role' => (string) $user['role'],
        'is_admin' => Auth::isAdmin(),
        'ai_enabled' => Auth::aiEnabled(),
    ],
    'collectionName' => (string) (Collections::find((string) $user['collection_id'])['name'] ?? ''),
    'aiEnabled' => Auth::aiEnabled(),
]));

