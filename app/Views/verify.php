<?php

declare(strict_types=1);

/** @var bool $ok */
/** @var string $message */
/** @var string $appName */

use Vinyle\View;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>Vérification de l'adresse · <?= View::escape($appName) ?></title>
    <link rel="stylesheet" href="<?= View::escape(View::asset('assets/styles.css')) ?>">
</head>
<body class="layout-centered">
    <main class="login">
        <h1>Vérification de l'adresse e-mail</h1>
        <p class="<?= $ok ? 'notice' : 'alert' ?>" role="status"><?= View::escape($message) ?></p>
        <p class="muted">
            <?php if ($ok): ?>
                <a href="<?= View::escape(View::url('/')) ?>">Continuer</a>
            <?php else: ?>
                <a href="<?= View::escape(View::url('/login')) ?>">Revenir à la connexion</a>
            <?php endif; ?>
        </p>
    </main>
</body>
</html>
