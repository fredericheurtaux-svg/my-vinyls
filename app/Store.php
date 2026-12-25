<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;

/**
 * Fichier JSON protégé par verrou + remplacement atomique + sauvegarde.
 *
 * Toute écriture passe par `mutate()`, qui maintient un verrou exclusif sur
 * l'ensemble de la séquence lecture → modification → écriture. Le fichier
 * n'est jamais réécrit en place : le contenu part dans un fichier temporaire
 * renommé ensuite (rename est atomique sur un même système de fichiers).
 */
final class Store
{
    private string $path;
    private string $lockPath;

    public function __construct(string $path, private string $backupDir, private int $keepBackups = 30)
    {
        $this->path = $path;
        $this->lockPath = $path . '.lock';
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new RuntimeException("Répertoire inaccessible : $dir");
        }
    }

    private static function keep(): int
    {
        return (int) Config::get('storage.keep_backups', 30);
    }

    private static function globalBackups(string $sub): string
    {
        return Config::path('backups') . '/' . $sub;
    }

    /** Comptes (`var/users.json`). */
    public static function users(): self
    {
        return new self(
            Config::path('var') . '/users.json',
            self::globalBackups('accounts'),
            20,
        );
    }

    /** Collections (`var/collections.json`). */
    public static function collections(): self
    {
        return new self(
            Config::path('var') . '/collections.json',
            self::globalBackups('accounts'),
            20,
        );
    }

    /** Autorisations par collection (`var/permissions.json`, V3). */
    public static function permissions(): self
    {
        return new self(
            Config::path('var') . '/permissions.json',
            self::globalBackups('accounts'),
            20,
        );
    }

    /** Invitations de lecteurs (`var/invitations.json`, V3). */
    public static function invitations(): self
    {
        return new self(
            Config::path('var') . '/invitations.json',
            self::globalBackups('accounts'),
            20,
        );
    }

    /** Jetons à usage unique (`var/tokens.json`, V3 : vérification, réinitialisation). */
    public static function tokens(): self
    {
        return new self(
            Config::path('var') . '/tokens.json',
            self::globalBackups('accounts'),
            20,
        );
    }

    /** Limitation des tentatives de connexion (`var/security/attempts.json`). */
    public static function security(): self
    {
        $dir = Config::path('security');

        return new self($dir . '/attempts.json', $dir . '/backups', 10);
    }

    /** Albums de la collection courante (résolue depuis la session). */
    public static function collection(): self
    {
        return new self(Context::path() . '/albums.json', Context::path('backups'), self::keep());
    }

    /** Préférences de la collection courante. */
    public static function settings(): self
    {
        $dir = Context::path();

        return new self($dir . '/settings.json', Context::path('backups'), 10);
    }

    /** Fichier JSON de la collection courante (`usage.json`, …). */
    public static function inData(string $name): self
    {
        $safe = preg_replace('/[^a-z0-9-]/i', '', $name);
        $dir = Context::path();

        return new self($dir . '/' . $safe . '.json', Context::path('backups'), self::keep());
    }

    /**
     * Fichier JSON d'une collection identifiée (administration, tests),
     * sans dépendre de la session. L'identifiant doit être un UUID valide.
     */
    public static function inCollection(string $collectionId, string $name): self
    {
        $dir = Context::dir($collectionId);
        $safe = preg_replace('/[^a-z0-9-]/i', '', $name);

        return new self($dir . '/' . $safe . '.json', $dir . '/backups', self::keep());
    }

    /** État d'un import de la collection courante. */
    public static function import(string $importId): self
    {
        $safe = preg_replace('/[^a-z0-9-]/i', '', $importId);

        return new self(Context::path('imports') . '/' . $safe . '.json', Context::path('backups'), self::keep());
    }

    public function path(): string
    {
        return $this->path;
    }

    /** @return array<string, mixed> */
    public function read(): array
    {
        if (!is_file($this->path)) {
            return [];
        }

        $raw = file_get_contents($this->path);
        if ($raw === false || trim($raw) === '') {
            return [];
        }

        $data = json_decode($raw, true);
        if (is_array($data)) {
            return $data;
        }

        // Fichier illisible : on récupère la dernière sauvegarde connue.
        $restored = $this->restoreLatest();
        if ($restored !== null) {
            Log::warn('JSON corrompu restauré depuis une sauvegarde : ' . $this->path);

            return $restored;
        }

        throw new RuntimeException('Fichier JSON illisible : ' . basename($this->path));
    }

    /**
     * Verrouille, lit, applique $fn puis écrit.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $fn
     * @return array<string, mixed> données effectivement écrites
     */
    public function mutate(callable $fn): array
    {
        $lock = fopen($this->lockPath, 'c');
        if ($lock === false) {
            throw new RuntimeException('Verrou indisponible : ' . basename($this->lockPath));
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Verrou exclusif impossible.');
            }
            $data = $this->read();
            $next = $fn($data);
            $this->write($next);

            return $next;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param array<string, mixed> $data */
    public function write(array $data): void
    {
        $this->backup();

        $json = json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        if ($json === false) {
            throw new RuntimeException('Encodage JSON impossible : ' . json_last_error_msg());
        }

        $tmp = $this->path . '.tmp.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $json, LOCK_EX) === false) {
            throw new RuntimeException('Écriture temporaire impossible.');
        }
        @chmod($tmp, 0o640);

        if (!rename($tmp, $this->path)) {
            @unlink($tmp);
            throw new RuntimeException('Remplacement atomique impossible.');
        }
    }

    private function backup(): void
    {
        if (!is_file($this->path)) {
            return;
        }

        $base = pathinfo($this->path, PATHINFO_FILENAME);
        $target = sprintf(
            '%s/%s-%s-%s.json',
            rtrim($this->backupDir, '/'),
            $base,
            date('Ymd-His'),
            bin2hex(random_bytes(2)),
        );
        @copy($this->path, $target);
        $this->pruneBackups($base);
    }

    private function pruneBackups(string $base): void
    {
        $files = glob(rtrim($this->backupDir, '/') . '/' . $base . '-*.json') ?: [];
        if (count($files) <= $this->keepBackups) {
            return;
        }
        sort($files);
        foreach (array_slice($files, 0, count($files) - $this->keepBackups) as $old) {
            @unlink($old);
        }
    }

    /** @return array<string, mixed>|null */
    private function restoreLatest(): ?array
    {
        $base = pathinfo($this->path, PATHINFO_FILENAME);
        $files = glob(rtrim($this->backupDir, '/') . '/' . $base . '-*.json') ?: [];
        rsort($files);
        foreach ($files as $file) {
            $data = json_decode((string) file_get_contents($file), true);
            if (is_array($data)) {
                @copy($file, $this->path);

                return $data;
            }
        }

        return null;
    }
}
