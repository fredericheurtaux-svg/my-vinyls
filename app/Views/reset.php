<?php

declare(strict_types=1);

/** @var string|null $error */
/** @var string $csrf */
/** @var string $token */
/** @var bool $valid */
/** @var string $appName */

use Vinyle\View;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>Nouveau mot de passe · <?= View::escape($appName) ?></title>
    <link rel="stylesheet" href="<?= View::escape(View::asset('assets/styles.css')) ?>">
</head>
<body class="layout-centered">
    <main class="login">
        <h1>Nouveau mot de passe</h1>

        <?php if ($error !== null): ?>
            <p class="alert" role="alert"><?= View::escape($error) ?></p>
        <?php endif; ?>

        <?php if ($valid): ?>
            <p class="muted">Choisissez un nouveau mot de passe. Les sessions ouvertes avec l'ancien mot de passe seront déconnectées.</p>
            <form method="post" action="<?= View::escape(View::url('/reset')) ?>" autocomplete="on">
                <input type="hidden" name="_csrf" value="<?= View::escape($csrf) ?>">
                <input type="hidden" name="token" value="<?= View::escape($token) ?>">
                <label for="password">Nouveau mot de passe</label>
                <input id="password" name="password" type="password" required minlength="10" autocomplete="new-password" autofocus>
                <label for="confirm">Confirmer le mot de passe</label>
                <input id="confirm" name="confirm" type="password" required minlength="10" autocomplete="new-password">
                <button type="submit" class="primary">Enregistrer</button>
            </form>
        <?php endif; ?>

        <p class="muted"><a href="<?= View::escape(View::url('/login')) ?>">Revenir à la connexion</a></p>
    </main>
</body>
</html>
