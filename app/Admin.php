<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;
use Throwable;

/**
 * Administration du site : gestion des comptes et de leur collection.
 *
 * L'administrateur gère les comptes (création, activation, mots de passe,
 * fonctionnalités IA) sans accéder aux albums, médias ou statistiques des
 * collections dont il n'est pas le gestionnaire.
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
        $names = [];
        foreach (Collections::all() as $collection) {
            $names[(string) $collection['id']] = (string) ($collection['name'] ?? '');
        }
        $self = Auth::id();

        $users = array_map(static function (array $user) use ($names, $self): array {
            $view = Users::publicView($user);
            $view['collection_name'] = $names[(string) $view['collection_id']] ?? '';
            $view['is_self'] = $view['id'] === $self;

            return $view;
        }, Users::all());

        Response::json(['users' => $users]);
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
            'user' => Users::publicView($user) + ['collection_name' => $collection['name'], 'is_self' => false],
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
        Response::json(['user' => Users::publicView($updated)]);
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
        Response::json(['user' => Users::publicView($updated), 'password' => $password]);
    }

    public static function setAi(string $id): never
    {
        self::guard();
        $enabled = self::flag(Request::payload(), 'enabled');
        $updated = Users::setAi($id, $enabled);
        if ($updated === null) {
            Response::error('Compte introuvable.', 404);
        }
        Response::json(['user' => Users::publicView($updated)]);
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
