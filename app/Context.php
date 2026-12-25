<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;

/**
 * Collection courante, résolue côté serveur depuis la session authentifiée.
 *
 * Aucun identifiant de collection n'est jamais accepté depuis le navigateur :
 * tous les chemins de stockage privés (JSON et médias) dérivent d'ici.
 */
final class Context
{
    private const UUID = '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/';

    private static ?string $forced = null;

    /** Force la collection (tests, migration). `null` revient à la session. */
    public static function set(?string $collectionId): void
    {
        self::$forced = self::valid($collectionId) ? $collectionId : null;
    }

    public static function valid(mixed $collectionId): bool
    {
        return is_string($collectionId) && preg_match(self::UUID, $collectionId) === 1;
    }

    public static function id(): string
    {
        if (self::$forced !== null) {
            return self::$forced;
        }

        $id = Auth::collectionId();
        if (!self::valid($id)) {
            throw new RuntimeException('Aucune collection associée à ce compte.');
        }

        return $id;
    }

    /**
     * Refuse une opération d'écriture lorsque le compte n'est que lecteur de la
     * collection courante (contrôle serveur centralisé).
     */
    public static function assertWrite(): void
    {
        if (self::$forced !== null) {
            return;
        }
        Auth::user();
        if (!Auth::canWrite()) {
            throw new ReadOnlyException('Collection en lecture seule : cette action est réservée à son gestionnaire.');
        }
    }

    public static function exists(): bool
    {
        try {
            return Collections::find(self::id()) !== null;
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * Répertoire privé d'une collection identifiée (lecture seule, sans création).
     * N'accepte qu'un UUID valide : jamais un chemin transmis par le navigateur.
     */
    public static function dir(string $collectionId): string
    {
        if (!self::valid($collectionId)) {
            throw new RuntimeException('Collection inconnue.');
        }

        return Config::path('collections') . '/' . $collectionId;
    }

    /**
     * Répertoire privé de la collection courante, sous-dossiers créés au besoin.
     */
    public static function path(string ...$parts): string
    {
        $path = Config::path('collections') . '/' . self::id();
        foreach ($parts as $part) {
            if ($part === '.' || $part === '..' || preg_match('/^[A-Za-z0-9._-]+$/', $part) !== 1) {
                throw new RuntimeException('Chemin de collection invalide.');
            }
            $path .= '/' . $part;
        }
        if (!is_dir($path) && !mkdir($path, 0o775, true) && !is_dir($path)) {
            throw new RuntimeException("Répertoire de collection inaccessible : $path");
        }

        return $path;
    }
}
