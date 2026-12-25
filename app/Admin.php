<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;
use Throwable;

/**
 * Administration du site : gestion des comptes et de leur collection.
 *
 * L'administrateur gère les comptes (création, activation, mots de passe,
 * quotas, fonctionnalités IA) et consulte des indicateurs agrégés (nombre de
 * vinyles, stockage, consommation estimée). Il n'a jamais accès au contenu des
 * albums ni aux médias des collections dont il n'est pas le gestionnaire.
 */
final class Admin
{
    public static function guard(): void
    {
        if (!Auth::isAdmin()) {
            Response::error('Accès administrateur requis.', 403);
        }
    }

    public static function users(): never
    {
        self::guard();

        Response::json(['users' => array_map(self::view(...), Users::all())]);
    }

    /** Tableau de bord : agrégats et alertes de quotas (chargé à la demande). */
    public static function overview(): never
    {
        self::guard();
        $views = array_map(self::view(...), Users::all());

        $totals = [
            'accounts' => count($views),
            'active' => 0,
            'disabled' => 0,
            'albums' => 0,
            'storage_bytes' => 0,
            'storage_mb' => 0.0,
            'month_key' => gmdate('Y-m'),
            'month' => self::bucket([]),
            'all_time' => self::bucket([]),
        ];
        $alerts = [];

        foreach ($views as $view) {
            $view['active'] ? $totals['active']++ : $totals['disabled']++;
            $totals['albums'] += (int) $view['albums'];
            $totals['storage_bytes'] += (int) $view['storage']['bytes'];
            $totals['month'] = self::sumBuckets($totals['month'], $view['consumption']['month']);
            $totals['all_time'] = self::sumBuckets($totals['all_time'], $view['consumption']['all_time']);

            foreach ((array) ($view['quota']['dimensions'] ?? []) as $dimension) {
                if (!is_array($dimension) || ($dimension['limit'] ?? null) === null) {
                    continue;
                }
                if (empty($dimension['reached']) && empty($dimension['near'])) {
                    continue;
                }
                $alerts[] = [
                    'user_id' => $view['id'],
                    'login' => $view['login'],
                    'display_name' => $view['display_name'],
                    'dimension' => $dimension['key'] ?? '',
                    'label' => $dimension['label'] ?? '',
                    'used' => $dimension['used'] ?? 0,
                    'limit' => $dimension['limit'],
                    'unit' => $dimension['unit'] ?? '',
                    'percent' => $dimension['percent'] ?? null,
                    'reached' => !empty($dimension['reached']),
                ];
            }
        }
        $totals['storage_mb'] = round($totals['storage_bytes'] / 1048576, 2);
        usort($alerts, static fn (array $a, array $b): int => ($b['reached'] <=> $a['reached']) ?: ((float) ($b['percent'] ?? 0) <=> (float) ($a['percent'] ?? 0)));

        Response::json([
            'generated_at' => Text::nowIso(),
            'totals' => $totals,
            'alerts' => $alerts,
            'accounts' => $views,
        ]);
    }

    public static function create(): never
    {
        self::guard();
        $payload = Request::payload();
        $login = Users::normalizeLogin(self::text($payload, 'login'));
        if (!Users::validLogin($login)) {
            Response::error('Identifiant invalide (3 à 40 caractères : lettres, chiffres, point, tiret, souligné).', 422);
        }
        if (Users::byLogin($login) !== null) {
            Response::error('Cet identifiant est déjà utilisé.', 409);
        }

        $role = self::text($payload, 'role');
        if (!in_array($role, Users::ROLES, true)) {
            Response::error('Rôle invalide.', 422);
        }

        $displayName = Text::clean(self::text($payload, 'display_name'), 80) ?? ucfirst($login);
        $collectionName = Text::clean(self::text($payload, 'collection'), 80) ?? ('Collection de ' . $displayName);

        $collectionId = Text::uuid();
        $created = Users::create($login, $displayName, $role, $collectionId);
        $user = $created['user'];

        try {
            $collection = Collections::create($collectionName, (string) $user['id'], $collectionId);
        } catch (Throwable $error) {
            Users::delete((string) $user['id']);
            throw $error;
        }

        Response::json([
            'user' => self::view($user),
            'password' => $created['password'],
        ], 201);
    }

    public static function setActive(string $id): never
    {
        self::guard();
        self::target($id);
        $active = self::flag(Request::payload(), 'active');
        $updated = Users::setActive($id, $active);
        if ($updated === null) {
            Response::error('Compte introuvable.', 404);
        }
        Response::json(['user' => self::view($updated)]);
    }

    public static function resetPassword(string $id): never
    {
        self::guard();
        self::target($id);
        $password = Users::randomPassword();
        $updated = Users::setPassword($id, password_hash($password, PASSWORD_DEFAULT), true);
        if ($updated === null) {
            Response::error('Compte introuvable.', 404);
        }
        Response::json(['user' => self::view($updated), 'password' => $password]);
    }

    public static function setAi(string $id): never
    {
        self::guard();
        $enabled = self::flag(Request::payload(), 'enabled');
        $updated = Users::setAi($id, $enabled);
        if ($updated === null) {
            Response::error('Compte introuvable.', 404);
        }
        Response::json(['user' => self::view($updated)]);
    }

    /** Enregistre les quotas (limites, autorisations IA) d'un compte. */
    public static function setQuotas(string $id): never
    {
        self::guard();
        if (!Context::valid($id)) {
            throw new RuntimeException('Compte invalide.');
        }
        $payload = Request::payload();
        $input = is_array($payload['quotas'] ?? null) ? $payload['quotas'] : $payload;
        if (self::flag($payload, 'reset')) {
            $input = Quota::defaults();
        }
        $updated = Users::setQuotas($id, $input);
        if ($updated === null) {
            Response::error('Compte introuvable.', 404);
        }
        Response::json(['user' => self::view($updated)]);
    }

    /** Modifie le nom affiché, les préférences ou le nom de collection d'un compte. */
    public static function updateProfile(string $id): never
    {
        self::guard();
        if (!Context::valid($id)) {
            throw new RuntimeException('Compte invalide.');
        }
        $user = Users::find($id);
        if ($user === null) {
            Response::error('Compte introuvable.', 404);
        }
        $payload = Request::payload();
        $patch = [];
        if (array_key_exists('display_name', $payload)) {
            $name = Text::clean(self::text($payload, 'display_name'), 80);
            if ($name === null) {
                Response::error('Le nom affiché est obligatoire.', 422);
            }
            $patch['display_name'] = $name;
        }
        if (is_array($payload['preferences'] ?? null)) {
            $patch['preferences'] = $payload['preferences'];
        }
        $updated = Users::setProfile($id, $patch);
        if ($updated === null) {
            Response::error('Compte introuvable.', 404);
        }
        if (array_key_exists('collection_name', $payload)) {
            $name = Text::clean(self::text($payload, 'collection_name'), 80);
            if ($name === null) {
                Response::error('Le nom de la collection est obligatoire.', 422);
            }
            Collections::rename((string) ($updated['collection_id'] ?? ''), $name);
        }
        Response::json(['user' => self::view($updated)]);
    }

    /**
     * Vue administrateur d'un compte : identité, collection, volume, stockage,
     * consommation estimée et quotas. Aucun album, média ni contenu de collection.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private static function view(array $user): array
    {
        $collectionId = (string) ($user['collection_id'] ?? '');
        $valid = Context::valid($collectionId);
        $collection = $valid ? Collections::find($collectionId) : null;
        $view = Users::publicView($user);
        $view['collection_name'] = (string) ($collection['name'] ?? '');
        $view['email'] = (string) ($user['email'] ?? '');
        $view['email_verified'] = !empty($user['email_verified_at']);
        $view['is_self'] = ($view['id'] ?? null) === Auth::id();
        $view['albums'] = $valid ? self::albumCount($collectionId) : 0;
        $view['storage'] = $valid ? Account::storage($collectionId) : ['bytes' => 0, 'used_mb' => 0.0, 'files' => 0];
        $view['consumption'] = self::consumption($collectionId);
        $view['quota'] = Quota::status($user);

        return $view;
    }

    private static function albumCount(string $collectionId): int
    {
        if (!Context::valid($collectionId)) {
            return 0;
        }

        try {
            $data = Store::inCollection($collectionId, 'albums')->read();
        } catch (Throwable) {
            return 0;
        }
        $albums = $data['albums'] ?? [];

        return is_array($albums) ? count($albums) : 0;
    }

    /** @return array<string, mixed> */
    private static function consumption(string $collectionId): array
    {
        $monthKey = gmdate('Y-m');
        if (!Context::valid($collectionId)) {
            return ['month_key' => $monthKey, 'month' => self::bucket([]), 'all_time' => self::bucket([])];
        }

        $usage = Usage::forCollection($collectionId);
        $months = is_array($usage['months'] ?? null) ? $usage['months'] : [];
        $current = is_array($months[$monthKey] ?? null) ? $months[$monthKey] : [];
        $totals = is_array($usage['totals'] ?? null) ? $usage['totals'] : [];

        return [
            'month_key' => $monthKey,
            'month' => self::bucket($current),
            'all_time' => self::bucket($totals),
        ];
    }

    /**
     * Agrège les compteurs d'une collection (reconnaissance + valorisation).
     *
     * @param array<string, mixed> $counters
     * @return array<string, mixed>
     */
    private static function bucket(array $counters): array
    {
        $bucket = [
            'requests' => 0,
            'albums' => 0,
            'prompt_tokens' => 0,
            'completion_tokens' => 0,
            'cost_usd' => 0.0,
            'cost_eur' => 0.0,
            'success' => 0,
            'failed' => 0,
            'models' => [],
            'categories' => [],
        ];

        foreach (array_keys(Usage::LABELS) as $category) {
            $raw = $counters[$category] ?? null;
            $counter = is_array($raw) ? Usage::accumulate(Usage::blank($category), $raw) : Usage::blank($category);
            $category_used = [
                'label' => Usage::LABELS[$category],
                'requests' => (int) ($counter['requests'] ?? 0),
                'albums' => (int) ($counter['albums'] ?? 0),
                'prompt_tokens' => (int) ($counter['prompt_tokens'] ?? 0),
                'completion_tokens' => (int) ($counter['completion_tokens'] ?? 0),
                'cost_usd' => (float) ($counter['cost_usd'] ?? 0.0),
                'cost_eur' => Pricing::toEur((float) ($counter['cost_usd'] ?? 0.0)),
                'success' => (int) ($counter['success'] ?? 0),
                'failed' => (int) ($counter['failed'] ?? 0),
                'last_at' => $counter['last_at'] ?? null,
            ];
            $bucket['categories'][$category] = $category_used;
            $bucket['requests'] += $category_used['requests'];
            $bucket['albums'] += $category_used['albums'];
            $bucket['prompt_tokens'] += $category_used['prompt_tokens'];
            $bucket['completion_tokens'] += $category_used['completion_tokens'];
            $bucket['cost_usd'] += $category_used['cost_usd'];
            $bucket['success'] += $category_used['success'];
            $bucket['failed'] += $category_used['failed'];
            foreach ((array) ($counter['models'] ?? []) as $model => $count) {
                if (is_string($model) && $model !== '') {
                    $bucket['models'][$model] = (int) ($bucket['models'][$model] ?? 0) + (int) $count;
                }
            }
        }
        $bucket['cost_usd'] = round($bucket['cost_usd'], 6);
        $bucket['cost_eur'] = Pricing::toEur($bucket['cost_usd']);

        return $bucket;
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     * @return array<string, mixed>
     */
    private static function sumBuckets(array $a, array $b): array
    {
        foreach (['requests', 'albums', 'prompt_tokens', 'completion_tokens', 'success', 'failed'] as $key) {
            $a[$key] = (int) ($a[$key] ?? 0) + (int) ($b[$key] ?? 0);
        }
        $a['cost_usd'] = (float) ($a['cost_usd'] ?? 0.0) + (float) ($b['cost_usd'] ?? 0.0);
        $a['cost_eur'] = Pricing::toEur($a['cost_usd']);
        foreach ((array) ($b['models'] ?? []) as $model => $count) {
            $a['models'][$model] = (int) ($a['models'][$model] ?? 0) + (int) $count;
        }
        foreach ((array) ($b['categories'] ?? []) as $category => $counter) {
            $current = is_array($a['categories'][$category] ?? null) ? $a['categories'][$category] : null;
            if ($current === null) {
                $a['categories'][$category] = $counter;
                continue;
            }
            foreach (['requests', 'albums', 'prompt_tokens', 'completion_tokens', 'cost_usd', 'success', 'failed'] as $key) {
                $current[$key] = (float) ($current[$key] ?? 0) + (float) ($counter[$key] ?? 0);
            }
            $current['cost_eur'] = Pricing::toEur((float) $current['cost_usd']);
            $a['categories'][$category] = $current;
        }

        return $a;
    }

    /** Refuse toute action destructrice de l'administrateur sur son propre compte. */
    private static function target(string $id): void
    {
        if (!Context::valid($id)) {
            throw new RuntimeException('Compte invalide.');
        }
        if ($id === Auth::id()) {
            Response::error('Utilisez les réglages de votre compte pour cette action.', 422);
        }
    }

    /** @param array<string, mixed> $payload */
    private static function text(array $payload, string $key): string
    {
        $value = $payload[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }

    /** @param array<string, mixed> $payload */
    private static function flag(array $payload, string $key): bool
    {
        $value = $payload[$key] ?? false;

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false;
    }
}
