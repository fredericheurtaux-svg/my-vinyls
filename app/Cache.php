<?php

declare(strict_types=1);

namespace Vinyle;

/**
 * Petit cache JSON avec durée de vie, pour les réponses d'API externes.
 *
 * Volontairement simple : un seul fichier, écriture atomique, aucune
 * sauvegarde (une perte de cache est sans conséquence).
 */
final class Cache
{
    private const MAX_ENTRIES = 120;

    public function __construct(
        private string $file,
        private int $ttlSeconds = 2_592_000,
    ) {
    }

    public static function discography(): self
    {
        return new self(
            Config::path('data') . '/discography-cache.json',
            (int) Config::get('musicbrainz.cache_ttl', 2_592_000),
        );
    }

    public function file(): string
    {
        return $this->file;
    }

    /** @return array<string, mixed>|null */
    public function get(string $key): ?array
    {
        $entry = $this->load()[$key] ?? null;
        if (!is_array($entry) || !is_array($entry['value'] ?? null)) {
            return null;
        }
        $age = time() - (int) ($entry['at'] ?? 0);
        if ($this->ttlSeconds > 0 && $age > $this->ttlSeconds) {
            return null;
        }

        return $entry['value'];
    }

    /** @param array<string, mixed> $value */
    public function put(string $key, array $value): void
    {
        $entries = $this->load();
        $entries[$key] = ['at' => time(), 'value' => $value];

        if (count($entries) > self::MAX_ENTRIES) {
            uasort($entries, static fn (array $a, array $b): int => (int) ($a['at'] ?? 0) <=> (int) ($b['at'] ?? 0));
            $entries = array_slice($entries, -self::MAX_ENTRIES, null, true);
        }

        $json = json_encode(['version' => 1, 'entries' => $entries], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return;
        }

        $tmp = $this->file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            return;
        }
        @chmod($tmp, 0o640);
        if (!@rename($tmp, $this->file)) {
            @unlink($tmp);
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function load(): array
    {
        if (!is_file($this->file)) {
            return [];
        }
        $raw = @file_get_contents($this->file);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        $entries = is_array($data) && is_array($data['entries'] ?? null) ? $data['entries'] : [];

        return array_filter($entries, 'is_array');
    }
}
