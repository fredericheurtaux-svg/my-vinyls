<?php

declare(strict_types=1);

/**
 * Génère un hachage de mot de passe pour config/config.php.
 * Usage : php bin/password.php "mon mot de passe"
 */

if ($argc < 2 || trim((string) $argv[1]) === '') {
    fwrite(STDERR, "Usage : php bin/password.php \"mon mot de passe\"\n");
    exit(1);
}

$hash = password_hash((string) $argv[1], PASSWORD_DEFAULT);

printf("Hachage à coller dans config/config.php :\n\n    'password_hash' => '%s',\n\n", $hash);
printf(
    "Vérification : %s\n",
    password_verify((string) $argv[1], $hash) ? 'OK' : 'ÉCHEC',
);
