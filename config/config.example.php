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
        'min_password_length' => 10,   // V2 : longueur minimale imposée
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
        // V2 : tarifs indicatifs (USD par million de tokens). Les valeurs
        // intégrées à Pricing::TABLE servent de repli si cette section manque.
        'pricing' => [
            'usd_to_eur' => 0.92,      // taux indicatif pour l'estimation de budget
            'models' => [
                'deepseek-flash' => [
                    'inputCacheMiss' => ['peak' => 0.30, 'offPeak' => 0.15],
                    'inputCacheHit' => ['peak' => 0.006, 'offPeak' => 0.003],
                    'output' => ['peak' => 1.20, 'offPeak' => 0.60],
                ],
            ],
        ],
    ],

    // V2 : quotas par défaut des nouveaux comptes (`null` = pas de limite,
    // `0` = interdit). Chaque compte peut ensuite être ajusté par l'admin.
    'quotas' => [
        'defaults' => [
            'recognition_per_month' => null,
            'valuation_albums_per_month' => null,
            'budget_eur_per_month' => null,
            'storage_mb' => null,
            'ai_recognition' => true,
            'ai_valuation' => true,
            'unlimited' => false,
        ],
        'recognition_eur' => 0.02,      // coût forfaitaire servant au plafond de budget
        'valuation_album_eur' => 0.002,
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
        'keep_media_backups' => 2,     // V2 : sauvegardes média conservées (bin/backup-media.php)
    ],

    // V3 : envoi des e-mails transactionnels (invitations, vérification
    // d'adresse, mot de passe oublié). Les secrets restent hors dépôt.
    // `transport` : 'auto' (SMTP si un hôte et un expéditeur sont renseignés,
    // sinon envoi désactivé), 'smtp' (forcé) ou 'null' (aucun envoi réel).
    'mail' => [
        'transport' => 'auto',
        'host' => '',
        'port' => 465,
        'secure' => 'ssl',            // 'ssl' (465), 'tls' (587) ou ''
        'username' => '',
        'password' => '',
        'from' => [
            'address' => '',
            'name' => 'Mes vinyles',
        ],
        'reply_to' => '',
        // URL publique utilisée dans les liens des e-mails. Vide : déduite de
        // la requête (HTTPS requis en production).
        'public_url' => '',
        'timeout' => 15,
    ],

    // V3 : durée de vie des liens à usage unique.
    'security' => [
        'invitation_hours' => 48,
        'reset_minutes' => 30,
        'verify_hours' => 48,
    ],
];
