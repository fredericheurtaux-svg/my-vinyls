<?php

declare(strict_types=1);

/**
 * Configuration commune (modèle).
 *
 * Copier ce fichier en `config/config.php` puis renseigner les valeurs
 * propres à la machine ou à l'hébergement. `config/config.php` n'est jamais
 * versionné et reste hors du répertoire public.
 *
 * En local (Mac), lancer : php bin/password.php
 * puis coller le hash obtenu dans auth.password_hash.
 */

$root = dirname(__DIR__);

return [
    'app' => [
        'name' => 'Mes vinyles',
        'debug' => false,
        'base_path' => '',            // ex. '/vinyles' si le site vit dans un sous-dossier
    ],

    'paths' => [
        'root' => $root,
        'web' => $root,                // racine web (index.php, assets/)
        'var' => $root . '/var',
        'data' => $root . '/var/data',
        'imports' => $root . '/var/data/imports',
        'backups' => $root . '/var/data/backups',
        'originals' => $root . '/var/media/originals',
        'covers' => $root . '/var/media/covers',
        'thumbs' => $root . '/var/media/thumbs',
        // V1 multi-collections : facultatifs, déduits de `var` s'ils sont absents
        'collections' => $root . '/var/collections',
        'security' => $root . '/var/security',
        'logs' => $root . '/var/logs',
        'tmp' => $root . '/var/tmp',
    ],

    'auth' => [
        // Généré par `php bin/password.php`. Laisser vide désactive la connexion
        // (utile la première fois, à ne jamais laisser ainsi en production).
        'password_hash' => '',
        'session_name' => 'vinyles_session',
        'lifetime_minutes' => 43200,   // 30 jours
        'max_attempts' => 8,           // tentatives avant blocage temporaire
        'lock_minutes' => 15,
    ],

    'upload' => [
        // Limites applicatives (elles restent plus basses que php.ini).
        'max_bytes' => 12 * 1024 * 1024,
        'max_files' => 6,
        'allowed_mime' => ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
        'max_pixels' => 40 * 1000 * 1000,
        'thumb_px' => 400,
        'thumb_quality' => 78,
        'cover_px' => 1200,
        'cover_quality' => 82,
    ],

    'ai' => [
        'provider' => 'deepseek',      // deepseek | mock
        'deepseek' => [
            'api_key' => '',
            'base_url' => 'https://api.deepseek.com',
            'model' => 'deepseek-flash',
            'timeout_ms' => 60000,
        ],
    ],

    'recognition' => [
        'default_resolution' => 'p1024',
    ],

    // Recherche de discographie : MusicBrainz est gratuit et ne demande aucune
    // clé. Quota public : une requête par seconde, User-Agent identifiable
    // obligatoire (ajoutez un contact réel, c'est la règle de MusicBrainz).
    'musicbrainz' => [
        'base_url' => 'https://musicbrainz.org/ws/2',
        'user_agent' => 'MesVinyles/1.0 ( contact@example.org )',
        'timeout_ms' => 15000,
        'min_interval_ms' => 1100,
        'cache_ttl' => 2592000,   // 30 jours
    ],

    'storage' => [
        'keep_backups' => 30,
    ],
];
