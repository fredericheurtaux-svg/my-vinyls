<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;

/**
 * Authentification par compte (identifiant + mot de passe) et session.
 *
 * La session ne contient qu'un identifiant de compte, l'époque de session et
 * l'identifiant de collection associé. L'utilisateur est relu et revérifié à
 * chaque requête : un compte désactivé, un mot de passe réinitialisé ou une
 * collection supprimée invalident immédiatement la session en cours.
 */
final class Auth
{
    private const SESSION_KEY = 'auth';

    /** @var array<string, mixed>|null */
    private static ?array $user = null;
    private static bool $resolved = false;
    /** @var array<string, array{id: string, name: string, manager: string, role: string, last_access_at: string|null}> */
    private static array $collections = [];
    private static ?string $collection = null;
    private static ?string $role = null;

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');

        $lifetime = max(1, (int) Config::get('auth.lifetime_minutes', 43200)) * 60;
        // Sans cela, le ramasse-miettes de PHP supprime la session au bout de 24 min.
        ini_set('session.gc_maxlifetime', (string) $lifetime);
        session_name((string) Config::get('auth.session_name', 'vinyles_session'));
        session_set_cookie_params([
            'lifetime' => $lifetime,
            'path' => '/',
            'secure' => self::https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        if (!@session_start()) {
            Log::error('Session indisponible', [
                'save_path' => (string) ini_get('session.save_path'),
                'writable' => is_writable((string) (ini_get('session.save_path') ?: sys_get_temp_dir())),
            ]);
        }
    }

    /** @return array<string, mixed>|null compte authentifié, ou null */
    public static function user(): ?array
    {
        if (self::$resolved) {
            return self::$user;
        }
        self::$resolved = true;
        self::$user = null;
        self::$collections = [];
        self::$collection = null;
        self::$role = null;

        self::start();
        $state = $_SESSION[self::SESSION_KEY] ?? null;
        if (!is_array($state) || !is_string($state['user_id'] ?? null)) {
            return null;
        }

        $user = Users::find($state['user_id']);
        $valid = $user !== null
            && ($user['active'] ?? false) === true
            && (int) ($user['session_epoch'] ?? 0) === (int) ($state['epoch'] ?? -1);

        if (!$valid) {
            Log::warn('Session invalidée', [
                'raison' => match (true) {
                    $user === null => 'compte inexistant',
                    ($user['active'] ?? false) !== true => 'compte désactivé',
                    default => 'époque de session obsolète',
                },
            ]);
            self::clearSession();

            return null;
        }

        // Les autorisations sont relues à chaque requête : une révocation est
        // effective immédiatement, même pour une session déjà ouverte.
        $userId = (string) $user['id'];
        $accessible = Permissions::collectionsOf($userId);
        if ($accessible === []) {
            Log::warn('Session invalidée', ['raison' => 'aucune collection autorisée']);
            self::clearSession();

            return null;
        }

        $selected = $state['collection_id'] ?? null;
        if (!is_string($selected) || !isset($accessible[$selected])) {
            $own = $user['collection_id'] ?? null;
            $selected = is_string($own) && isset($accessible[$own])
                ? $own
                : (string) array_key_first($accessible);
            $_SESSION[self::SESSION_KEY]['collection_id'] = $selected;
        }

        self::$collections = $accessible;
        self::$collection = $selected;
        self::$role = (string) ($accessible[$selected]['role'] ?? Permissions::READER);
        self::$user = $user;
        Permissions::touch($userId, $selected);

        return $user;
    }

    public static function refresh(): void
    {
        self::$resolved = false;
        self::$user = null;
        self::$collections = [];
        self::$collection = null;
        self::$role = null;
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function id(): ?string
    {
        $user = self::user();

        return $user === null ? null : (string) $user['id'];
    }

    public static function collectionId(): ?string
    {
        self::user();

        return self::$collection;
    }

    public static function collectionRole(): ?string
    {
        self::user();

        return self::$role;
    }

    public static function canWrite(): bool
    {
        return self::collectionRole() === Permissions::MANAGER;
    }

    /**
     * Collections accessibles au compte connecté (sans les données des albums).
     *
     * @return array<string, array{id: string, name: string, manager: string, role: string, last_access_at: string|null}>
     */
    public static function collections(): array
    {
        self::user();

        return self::$collections;
    }

    /**
     * Change la collection consultée après vérification des droits côté serveur.
     */
    public static function selectCollection(string $collectionId): bool
    {
        $userId = self::id();
        if ($userId === null) {
            return false;
        }
        if (Permissions::roleFor($userId, $collectionId) === null) {
            return false;
        }
        self::start();
        if (!is_array($_SESSION[self::SESSION_KEY] ?? null)) {
            return false;
        }
        $_SESSION[self::SESSION_KEY]['collection_id'] = $collectionId;
        self::refresh();
        self::user();

        return self::$collection === $collectionId;
    }

    public static function isAdmin(): bool
    {
        $user = self::user();

        return $user !== null && ($user['role'] ?? null) === Users::ADMIN;
    }

    public static function mustChangePassword(): bool
    {
        $user = self::user();

        return $user !== null && ($user['must_change_password'] ?? false) === true;
    }

    public static function aiEnabled(): bool
    {
        $user = self::user();

        return $user !== null && ($user['ai_enabled'] ?? true) === true;
    }

    /**
     * Vérifie identifiant + mot de passe. Retourne le compte, `null` sinon.
     *
     * @return array<string, mixed>|null
     */
    public static function attempt(string $login, string $password): ?array
    {
        $user = Users::byLogin($login);
        if ($user === null) {
            // Comparaison factice pour lisser le temps de réponse.
            password_verify($password, '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
            Log::warn('Connexion refusée', ['login' => $login, 'raison' => 'compte inconnu']);

            return null;
        }
        if (!password_verify($password, (string) ($user['password_hash'] ?? ''))) {
            Log::warn('Connexion refusée', ['login' => $login, 'raison' => 'mot de passe incorrect']);

            return null;
        }
        if (($user['active'] ?? false) !== true) {
            Log::warn('Connexion refusée', ['login' => $login, 'raison' => 'compte désactivé']);

            return null;
        }
        $own = is_string($user['collection_id'] ?? null)
            && Context::valid($user['collection_id'])
            && Collections::find($user['collection_id']) !== null;
        if (!$own && Permissions::collectionsOf((string) $user['id']) === []) {
            Log::warn('Connexion refusée', ['login' => $login, 'raison' => 'aucune collection autorisée']);

            return null;
        }

        return $user;
    }

    /** Ouvre la session pour le compte fourni (après vérification). */
    public static function login(array $user): void
    {
        $userId = (string) $user['id'];
        $accessible = Permissions::collectionsOf($userId);

        $target = null;
        if (is_string($user['collection_id'] ?? null) && isset($accessible[$user['collection_id']])) {
            $target = $user['collection_id'];
        } elseif ($accessible !== []) {
            $target = (string) array_key_first($accessible);
        }

        self::start();
        session_regenerate_id(true);
        $_SESSION = [
            self::SESSION_KEY => [
                'user_id' => $user['id'],
                'epoch' => (int) ($user['session_epoch'] ?? 0),
                'collection_id' => $target,
                'at' => time(),
            ],
        ];
        Csrf::rotate();
        Users::recordLogin($userId);
        Log::info('Connexion réussie', ['login' => $user['login'] ?? null, 'collection' => $target]);
        self::refresh();
    }

    public static function logout(): void
    {
        self::start();
        self::clearSession();
        self::refresh();
    }

    public static function locked(string $login): bool
    {
        $key = self::attemptKey($login);
        $data = Store::security()->read();
        $entry = $data['attempts'][$key] ?? null;
        if (!is_array($entry)) {
            return false;
        }

        return (int) ($entry['until'] ?? 0) > time();
    }

    public static function recordFailure(string $login): void
    {
        $key = self::attemptKey($login);
        $max = max(1, (int) Config::get('auth.max_attempts', 8));
        $lock = max(1, (int) Config::get('auth.lock_minutes', 15)) * 60;
        $now = time();

        Store::security()->mutate(static function (array $data) use ($key, $max, $lock, $now): array {
            $data['attempts'] ??= [];
            $entry = is_array($data['attempts'][$key] ?? null) ? $data['attempts'][$key] : ['count' => 0, 'until' => 0];
            if ((int) ($entry['until'] ?? 0) > 0 && (int) $entry['until'] <= $now) {
                $entry = ['count' => 0, 'until' => 0];
            }
            $entry['count'] = (int) ($entry['count'] ?? 0) + 1;
            $entry['last'] = Text::nowIso();
            if ($entry['count'] >= $max) {
                $entry['until'] = $now + $lock;
                $entry['count'] = 0;
            }
            $data['attempts'][$key] = $entry;

            foreach ($data['attempts'] as $name => $item) {
                if (is_array($item) && (int) ($item['until'] ?? 0) > 0 && (int) $item['until'] < $now - 86400) {
                    unset($data['attempts'][$name]);
                }
            }
            $data['updated_at'] = Text::nowIso();

            return $data;
        });
    }

    public static function recordSuccess(string $login): void
    {
        $key = self::attemptKey($login);
        $data = Store::security()->read();
        if (!isset($data['attempts'][$key])) {
            return;
        }
        Store::security()->mutate(static function (array $data) use ($key): array {
            unset($data['attempts'][$key]);
            $data['updated_at'] = Text::nowIso();

            return $data;
        });
    }

    /**
     * Change le mot de passe du compte connecté.
     *
     * Le mot de passe actuel est exigé sauf changement obligatoire (première
     * connexion avec un mot de passe temporaire).
     */
    public static function changePassword(?string $current, string $new): void
    {
        $user = self::user();
        if ($user === null) {
            throw new RuntimeException('Session expirée.');
        }

        if (!self::mustChangePassword()) {
            if ($current === null || $current === '' || !password_verify($current, (string) $user['password_hash'])) {
                throw new RuntimeException('Mot de passe actuel incorrect.');
            }
        }

        self::assertPassword($new, (string) $user['login']);

        $updated = Users::setPassword((string) $user['id'], password_hash($new, PASSWORD_DEFAULT), false);
        if ($updated === null) {
            throw new RuntimeException('Compte introuvable.');
        }

        // L'époque a été incrémentée : on aligne la session courante pour
        // rester connecté, les autres sessions du compte sont invalidées.
        $_SESSION[self::SESSION_KEY]['epoch'] = (int) $updated['session_epoch'];
        self::refresh();
    }

    public static function assertPassword(string $password, string $login): void
    {
        $min = max(8, (int) Config::get('auth.min_password_length', 10));
        if (mb_strlen($password, 'UTF-8') < $min) {
            throw new RuntimeException("Le mot de passe doit contenir au moins $min caractères.");
        }
        if (mb_strtolower($password, 'UTF-8') === $login) {
            throw new RuntimeException('Le mot de passe ne doit pas être identique à l\'identifiant.');
        }
    }

    private static function attemptKey(string $login): string
    {
        return hash('sha256', Users::normalizeLogin($login));
    }

    private static function clearSession(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'] ?: '/',
                'secure' => (bool) $params['secure'],
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_destroy();
        }
    }

    private static function https(): bool
    {
        $https = $_SERVER['HTTPS'] ?? '';
        if (is_string($https) && $https !== '' && strtolower($https) !== 'off') {
            return true;
        }

        return (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    }
}
