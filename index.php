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
use Vinyle\Context;
use Vinyle\Csrf;
use Vinyle\DiscographyError;
use Vinyle\Export;
use Vinyle\HttpException;
use Vinyle\Invitations;
use Vinyle\Log;
use Vinyle\Mail;
use Vinyle\Media;
use Vinyle\NotFoundException;
use Vinyle\Permissions;
use Vinyle\QuotaExceeded;
use Vinyle\ReadOnlyException;
use Vinyle\Request;
use Vinyle\Response;
use Vinyle\Restore;
use Vinyle\Router;
use Vinyle\Tokens;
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
        $data = ['error' => null, 'notice' => null, 'csrf' => Csrf::token(), 'login' => $login];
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

    $notice = Request::query('reset') === '1' ? 'Votre mot de passe a été modifié. Connectez-vous avec le nouveau.' : null;
    Response::html(View::render('login', [
        'error' => null,
        'notice' => is_string($notice) ? $notice : null,
        'csrf' => Csrf::token(),
        'login' => '',
    ]));
}

// --- Pages publiques : mot de passe oublié, vérification, invitation ---------
if ($path === '/forgot') {
    $data = [
        'error' => null,
        'notice' => null,
        'csrf' => Csrf::token(),
        'email' => '',
        'appName' => (string) Config::get('app.name', 'Mes vinyles'),
    ];

    if ($method === 'POST') {
        $email = Users::normalizeEmail((string) ($_POST['email'] ?? ''));
        $token = is_string($_POST['_csrf'] ?? null) ? $_POST['_csrf'] : null;
        $data['email'] = $email;
        $fail = static function (string $message, int $status) use ($data): never {
            Response::html(View::render('forgot', array_merge($data, ['error' => $message])), $status);
        };
        if (!Csrf::valid($token)) {
            $fail('Session expirée, recommencez.', 419);
        }
        if (!Users::validEmail($email)) {
            $fail('Adresse e-mail invalide.', 422);
        }

        $user = Users::byEmail($email);
        if ($user !== null
            && ($user['active'] ?? false) === true
            && ($user['email_verified_at'] ?? null) !== null
        ) {
            $minutes = max(5, (int) Config::get('security.reset_minutes', 30));
            try {
                $raw = Tokens::issue(Tokens::RESET_PASSWORD, (string) $user['id'], $minutes * 60, $email);
                Mail::send($email, (string) ($user['display_name'] ?? ''), Mail::RESET_PASSWORD, [
                    'name' => (string) ($user['display_name'] ?? ''),
                    'url' => Mail::link('/reset', ['token' => $raw]),
                    'minutes' => $minutes,
                ]);
            } catch (Throwable $error) {
                Log::error('Réinitialisation impossible', ['erreur' => $error->getMessage()]);
            }
        }

        // Réponse identique que le compte existe ou non (anti-énumération).
        $data['notice'] = 'Si un compte correspond à cette adresse, un e-mail de réinitialisation vient d\'être envoyé.';
        Response::html(View::render('forgot', $data));
    }

    Response::html(View::render('forgot', $data));
}

if ($path === '/reset') {
    $raw = $method === 'POST' ? (string) ($_POST['token'] ?? '') : Request::query('token', '');
    $raw = is_string($raw) ? $raw : '';
    $data = [
        'error' => null,
        'csrf' => Csrf::token(),
        'token' => $raw,
        'valid' => false,
        'appName' => (string) Config::get('app.name', 'Mes vinyles'),
    ];
    $tokenOk = static function () use ($raw): bool {
        $entry = Tokens::peek(Tokens::RESET_PASSWORD, $raw);
        if ($entry === null) {
            return false;
        }
        $user = Users::find((string) $entry['user_id']);
        $email = $user === null ? '' : Users::normalizeEmail((string) ($user['email'] ?? ''));

        return $user !== null
            && ($user['active'] ?? false) === true
            && ($user['email_verified_at'] ?? null) !== null
            && $email !== ''
            && hash_equals($email, Users::normalizeEmail((string) ($entry['email'] ?? '')));
    };
    $data['valid'] = $tokenOk();
    if (!$data['valid']) {
        $data['error'] = 'Ce lien de réinitialisation n\'est pas valide ou a expiré.';
        Response::html(View::render('reset', $data), 400);
    }

    if ($method === 'POST') {
        $token = is_string($_POST['_csrf'] ?? null) ? $_POST['_csrf'] : null;
        $new = (string) ($_POST['password'] ?? '');
        $confirm = (string) ($_POST['confirm'] ?? '');
        $fail = static function (string $message, int $status) use ($data): never {
            $data['valid'] = true;
            Response::html(View::render('reset', array_merge($data, ['error' => $message])), $status);
        };
        if (!Csrf::valid($token)) {
            $fail('Session expirée, recommencez.', 419);
        }
        if ($new !== $confirm) {
            $fail('Les deux mots de passe ne correspondent pas.', 422);
        }
        $entry = Tokens::peek(Tokens::RESET_PASSWORD, $raw);
        $user = $entry === null ? null : Users::find((string) $entry['user_id']);
        if ($user === null) {
            $data['valid'] = false;
            $data['error'] = 'Ce lien de réinitialisation n\'est pas valide ou a expiré.';
            Response::html(View::render('reset', $data), 400);
        }
        try {
            Auth::assertPassword($new, (string) $user['login']);
        } catch (RuntimeException $error) {
            $fail($error->getMessage(), 422);
        }
        if (Tokens::consume(Tokens::RESET_PASSWORD, $raw) === null) {
            $data['valid'] = false;
            $data['error'] = 'Ce lien de réinitialisation n\'est pas valide ou a expiré.';
            Response::html(View::render('reset', $data), 400);
        }
        Users::setPassword((string) $user['id'], password_hash($new, PASSWORD_DEFAULT), false);
        Tokens::invalidate((string) $user['id']);
        if (Auth::check() && (string) Auth::id() === (string) $user['id']) {
            Auth::logout();
        }
        Log::info('Mot de passe réinitialisé', ['user_id' => (string) $user['id']]);
        Response::redirect('/login?reset=1');
    }

    Response::html(View::render('reset', $data));
}

if ($path === '/verify-email') {
    $raw = Request::query('token', '');
    $raw = is_string($raw) ? $raw : '';
    $ok = false;
    $message = 'Ce lien de vérification n\'est pas valide ou a déjà été utilisé.';
    $entry = Tokens::peek(Tokens::VERIFY_EMAIL, $raw);
    if ($entry !== null) {
        $user = Users::find((string) $entry['user_id']);
        $email = $user === null ? '' : Users::normalizeEmail((string) ($user['email'] ?? ''));
        if ($user !== null && $email !== ''
            && hash_equals($email, Users::normalizeEmail((string) ($entry['email'] ?? '')))
        ) {
            if (Tokens::consume(Tokens::VERIFY_EMAIL, $raw) !== null) {
                Users::verifyEmail((string) $user['id']);
                $ok = true;
                $message = 'Votre adresse e-mail est vérifiée.';
            }
        }
    }
    Response::html(View::render('verify', [
        'ok' => $ok,
        'message' => $message,
        'appName' => (string) Config::get('app.name', 'Mes vinyles'),
    ]), $ok ? 200 : 400);
}

if ($path === '/invitation') {
    $raw = $method === 'POST' ? (string) ($_POST['token'] ?? '') : Request::query('token', '');
    $raw = is_string($raw) ? $raw : '';
    $preview = Invitations::preview($raw);
    $account = Auth::user();
    $data = [
        'state' => (string) $preview['state'],
        'invitation' => $preview['invitation'],
        'collection' => $preview['collection'],
        'manager' => (string) $preview['manager'],
        'accountExists' => (bool) (($preview['account']['exists'] ?? false) === true),
        'error' => null,
        'csrf' => Csrf::token(),
        'token' => $raw,
        'name' => '',
        'loggedIn' => $account !== null,
        'loggedInName' => (string) ($account['display_name'] ?? ''),
        'loggedInEmail' => (string) ($account['email'] ?? $account['login'] ?? ''),
        'appName' => (string) Config::get('app.name', 'Mes vinyles'),
    ];
    $renderInvite = static function (array $view, int $status = 200): never {
        Response::html(View::render('invitation', $view), $status);
    };
    if ($data['state'] !== 'valid') {
        $renderInvite($data, 404);
    }
    if ($data['accountExists'] && !$data['loggedIn']) {
        $data['state'] = 'login_required';
        $renderInvite($data, 200);
    }
    if ($data['accountExists'] && $data['loggedIn']) {
        $invited = Users::byEmail((string) ($data['invitation']['email'] ?? ''));
        if ($invited === null || (string) $invited['id'] !== (string) Auth::id()) {
            $data['state'] = 'wrong_account';
            $renderInvite($data, 403);
        }
    }

    if ($method === 'POST') {
        $token = is_string($_POST['_csrf'] ?? null) ? $_POST['_csrf'] : null;
        if (!Csrf::valid($token)) {
            $data['error'] = 'Session expirée, recommencez.';
            $renderInvite($data, 419);
        }
        $name = $data['accountExists'] ? '' : (string) ($_POST['name'] ?? '');
        $password = $data['accountExists'] ? '' : (string) ($_POST['password'] ?? '');
        if (!$data['accountExists']) {
            $data['name'] = Text::clean($name, 80) ?? '';
            if ($data['name'] === '') {
                $data['error'] = 'Indiquez votre nom.';
                $renderInvite($data, 422);
            }
            if ($password !== (string) ($_POST['confirm'] ?? '')) {
                $data['error'] = 'Les deux mots de passe ne correspondent pas.';
                $renderInvite($data, 422);
            }
        }
        $result = Invitations::accept($raw, $data['accountExists'] ? Auth::user() : null, $name, $password);
        if (($result['ok'] ?? false) !== true || !is_array($result['user'] ?? null)) {
            $reason = (string) ($result['reason'] ?? 'error');
            $data['error'] = (string) ($result['error'] ?? 'Invitation impossible.');
            if ($reason === 'login_required') {
                $data['state'] = 'login_required';
            } elseif ($reason === 'wrong_account') {
                $data['state'] = 'wrong_account';
            } elseif (in_array($reason, ['invalid', 'expired', 'collection', 'inactive', 'unverified'], true)) {
                $data['state'] = $reason === 'invalid' ? 'unknown' : $reason;
            }
            $renderInvite($data, in_array($reason, ['invalid_name', 'invalid_password'], true) ? 422 : 400);
        }

        $user = $result['user'];
        if (!Auth::check() || (string) Auth::id() !== (string) $user['id']) {
            Auth::login($user);
        }
        Auth::selectCollection((string) $result['collection_id']);
        Log::info('Invitation acceptée', [
            'user_id' => (string) $user['id'],
            'collection_id' => (string) $result['collection_id'],
        ]);
        Response::redirect('/');
    }

    $renderInvite($data);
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
    $router->add('GET', '/api/account/identity', static fn (): never => Response::json(['identity' => Account::identity()]));
    $router->add('GET', '/api/account/usage', static function (): never {
        $month = Request::query('month', '');
        $month = is_string($month) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1 ? $month : '';
        Response::json(Account::usage($month));
    });
    $router->add('PATCH', '/api/account', static fn (): never => Response::json(['account' => Account::update(Request::payload())]));
    $router->add('POST', '/api/account/email', static function (): never {
        $payload = Request::payload();
        $email = Users::normalizeEmail(is_string($payload['email'] ?? null) ? $payload['email'] : '');
        if (!Users::validEmail($email)) {
            throw new RuntimeException('Adresse e-mail invalide.');
        }
        $updated = Users::setEmail((string) Auth::id(), $email);
        Auth::refresh();
        $hours = max(1, (int) Config::get('security.verify_hours', 48));
        $raw = Tokens::issue(Tokens::VERIFY_EMAIL, (string) Auth::id(), $hours * 3600, $email);
        $sent = Mail::send($email, (string) ($updated['display_name'] ?? ''), Mail::VERIFY_EMAIL, [
            'name' => (string) ($updated['display_name'] ?? ''),
            'url' => Mail::link('/verify-email', ['token' => $raw]),
            'hours' => $hours,
        ]);
        Response::json(['identity' => Account::identity(), 'sent' => $sent]);
    });
    $router->add('POST', '/api/account/email/resend', static function (): never {
        $user = Auth::user();
        $email = Users::normalizeEmail((string) ($user['email'] ?? ''));
        if ($email === '' || !Users::validEmail($email)) {
            throw new RuntimeException('Aucune adresse e-mail à vérifier.');
        }
        if (($user['email_verified_at'] ?? null) !== null) {
            throw new RuntimeException('Cette adresse e-mail est déjà vérifiée.');
        }
        $hours = max(1, (int) Config::get('security.verify_hours', 48));
        $raw = Tokens::issue(Tokens::VERIFY_EMAIL, (string) Auth::id(), $hours * 3600, $email);
        $sent = Mail::send($email, (string) ($user['display_name'] ?? ''), Mail::VERIFY_EMAIL, [
            'name' => (string) ($user['display_name'] ?? ''),
            'url' => Mail::link('/verify-email', ['token' => $raw]),
            'hours' => $hours,
        ]);
        Response::json(['identity' => Account::identity(), 'sent' => $sent]);
    });

    // Changement de collection : la cible est validée côté serveur par Auth.
    $router->add('POST', '/api/collection/select', static function (): never {
        $payload = Request::payload();
        $id = is_string($payload['id'] ?? null) ? $payload['id'] : '';
        if (!Auth::selectCollection($id)) {
            Response::error('Collection non autorisée.', 403, ['reason' => 'forbidden']);
        }
        $role = Auth::collectionRole();
        Response::json([
            'ok' => true,
            'collection_id' => (string) Auth::collectionId(),
            'collection_role' => $role,
            'can_write' => $role === Permissions::MANAGER,
            'read_only' => $role === Permissions::READER,
        ]);
    });

    // Partage d'une collection (gestionnaire uniquement, toujours en lecture seule).
    $router->add('GET', '/api/share', static function (): never {
        Context::assertWrite();
        $id = Context::id();
        Response::json([
            'collection' => Collections::find($id),
            'list' => Invitations::forCollection($id),
            'hours' => Invitations::hours(),
            'mail_configured' => Mail::fromAddress() !== '',
        ]);
    });
    $router->add('POST', '/api/share/invite', static function (): never {
        Context::assertWrite();
        $collectionId = Context::id();
        $payload = Request::payload();
        $email = is_string($payload['email'] ?? null) ? $payload['email'] : '';
        $name = is_string($payload['name'] ?? null) ? $payload['name'] : '';
        $result = Invitations::invite($collectionId, $email, $name, (string) Auth::id());
        $link = null;
        $sent = false;
        if (is_string($result['token'] ?? null) && $result['token'] !== '') {
            $link = Mail::link('/invitation', ['token' => $result['token']]);
            $collection = Collections::find($collectionId);
            $sent = Mail::send((string) $result['email'], (string) $result['name'], ($result['existing'] ?? false) ? Mail::INVITATION_EXISTING : Mail::INVITATION, [
                'name' => (string) $result['name'],
                'collection' => (string) ($collection['name'] ?? ''),
                'manager' => (string) (Auth::user()['display_name'] ?? ''),
                'url' => $link,
                'hours' => Invitations::hours(),
            ]);
        }
        Response::json([
            'result' => $result,
            'link' => $link,
            'sent' => $sent,
            'mail_configured' => Mail::fromAddress() !== '',
            'list' => Invitations::forCollection($collectionId),
        ]);
    });
    $router->add('POST', '/api/share/resend', static function (): never {
        Context::assertWrite();
        $collectionId = Context::id();
        $payload = Request::payload();
        $id = is_string($payload['id'] ?? null) ? $payload['id'] : '';
        $result = Invitations::resend($id, (string) Auth::id());
        $collectionId = (string) ($result['invitation']['collection_id'] ?? $collectionId);
        $collection = Collections::find($collectionId);
        $link = Mail::link('/invitation', ['token' => $result['token']]);
        $sent = Mail::send((string) $result['email'], (string) $result['name'], ($result['existing'] ?? false) ? Mail::INVITATION_EXISTING : Mail::INVITATION, [
            'name' => (string) $result['name'],
            'collection' => (string) ($collection['name'] ?? ''),
            'manager' => (string) (Auth::user()['display_name'] ?? ''),
            'url' => $link,
            'hours' => Invitations::hours(),
        ]);
        Response::json([
            'result' => $result,
            'link' => $link,
            'sent' => $sent,
            'mail_configured' => Mail::fromAddress() !== '',
            'list' => Invitations::forCollection($collectionId),
        ]);
    });
    $router->add('POST', '/api/share/cancel', static function (): never {
        Context::assertWrite();
        $collectionId = Context::id();
        $payload = Request::payload();
        $id = is_string($payload['id'] ?? null) ? $payload['id'] : '';
        if (!Invitations::cancel($id, (string) Auth::id())) {
            Response::error('Invitation introuvable.', 404);
        }
        Response::json(['ok' => true, 'list' => Invitations::forCollection($collectionId)]);
    });
    $router->add('POST', '/api/share/revoke', static function (): never {
        Context::assertWrite();
        $collectionId = Context::id();
        $payload = Request::payload();
        $userId = is_string($payload['user_id'] ?? null) ? $payload['user_id'] : '';
        if (!Invitations::revoke($userId, $collectionId, (string) Auth::id())) {
            throw new RuntimeException('Impossible de retirer cet accès.');
        }
        Response::json(['ok' => true, 'list' => Invitations::forCollection($collectionId)]);
    });

    // Personnalisation de la collection (propriétaires, catégories, styles, affichage).
    $router->add('GET', '/api/settings', static fn (): never => Response::json(['settings' => Settings::read()]));
    $router->add('PATCH', '/api/settings', static function (): never {
        Context::assertWrite();
        Response::json(['settings' => Settings::update(Request::payload())]);
    });
    foreach (['owner' => 'owner', 'category' => 'category'] as $kind) {
        $router->add('POST', '/api/settings/' . $kind . '/remove', static function () use ($kind): never {
            Context::assertWrite();
            $payload = Request::payload();
            $name = is_string($payload['name'] ?? null) ? $payload['name'] : '';
            $reassign = Text::clean($payload['reassign'] ?? null, 60);
            Response::json(Settings::remove($kind, $name, $reassign));
        });
    }

    // Restauration d'une collection depuis une sauvegarde (analyse puis application confirmée).
    $router->add('POST', '/api/restore/check', static function (): never {
        Context::assertWrite();
        Response::json(['report' => Restore::check($_FILES['archive'] ?? [])]);
    });
    $router->add('POST', '/api/restore/apply', static function (): never {
        Context::assertWrite();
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
    } catch (ReadOnlyException $error) {
        Response::error($error->getMessage(), 403, ['reason' => 'read_only']);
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

if ($path === '/share') {
    try {
        Context::assertWrite();
    } catch (ReadOnlyException) {
        Response::html(View::render('not-found'), 403);
    }
    $user = Auth::user();
    Response::html(View::render('share', [
        'csrf' => Csrf::token(),
        'appName' => (string) Config::get('app.name', 'Mes vinyles'),
        'displayName' => (string) ($user['display_name'] ?? ''),
        'login' => (string) ($user['login'] ?? ''),
        'collectionId' => Context::id(),
        'collectionName' => (string) (Collections::find(Context::id())['name'] ?? ''),
        'hours' => Invitations::hours(),
    ]));
}

// --- Application ------------------------------------------------------------
if ($path !== '/') {
    Response::html(View::render('not-found'), 404);
}

$user = Auth::user();
$collectionId = Auth::collectionId() ?? '';
$collection = $collectionId === '' ? null : Collections::find($collectionId);
$role = Auth::collectionRole();
$canWrite = $role === Permissions::MANAGER;
$collections = [];
foreach (Auth::collections() as $entry) {
    $collections[] = [
        'id' => (string) ($entry['id'] ?? ''),
        'name' => (string) ($entry['name'] ?? ''),
        'manager' => (string) ($entry['manager'] ?? ''),
        'role' => (string) ($entry['role'] ?? ''),
    ];
}

Response::html(View::render('app', [
    'counters' => ['total' => count(Collection::albums())],
    'settings' => $collectionId === '' ? Settings::defaults() : Settings::read($collectionId),
    'csrf' => Csrf::token(),
    'appName' => (string) Config::get('app.name', 'Mes vinyles'),
    'user' => [
        'login' => (string) $user['login'],
        'display_name' => (string) $user['display_name'],
        'role' => (string) $user['role'],
        'is_admin' => Auth::isAdmin(),
        'ai_enabled' => $canWrite && Auth::aiEnabled(),
    ],
    'collectionName' => (string) ($collection['name'] ?? ''),
    'collection' => [
        'id' => $collectionId,
        'name' => (string) ($collection['name'] ?? ''),
        'role' => (string) $role,
        'can_write' => $canWrite,
        'read_only' => $role === Permissions::READER,
    ],
    'collections' => $collections,
    'aiEnabled' => $canWrite && Auth::aiEnabled(),
]));

