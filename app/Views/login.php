<?php

declare(strict_types=1);

/** @var string|null $error */
/** @var string|null $notice */
/** @var string $csrf */
/** @var string $login */

use Vinyle\Config;
use Vinyle\View;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>Connexion · <?= View::escape(Config::get('app.name', 'Mes vinyles')) ?></title>
    <link rel="stylesheet" href="<?= View::escape(View::asset('assets/styles.css')) ?>">
</head>
<body class="layout-centered">
    <main class="login">
        <h1><?= View::escape(Config::get('app.name', 'Mes vinyles')) ?></h1>
        <p class="muted">Accès réservé. Les comptes sont créés par l'administrateur.</p>

        <?php if ($error !== null): ?>
            <p class="alert" role="alert"><?= View::escape($error) ?></p>
        <?php endif; ?>
        <?php if ($notice !== null): ?>
            <p class="notice" role="status"><?= View::escape($notice) ?></p>
        <?php endif; ?>

        <form method="post" action="<?= View::escape(View::url('/login')) ?>" autocomplete="on">
            <input type="hidden" name="_csrf" value="<?= View::escape($csrf) ?>">
            <label for="login">Identifiant ou adresse e-mail</label>
            <input id="login" name="login" type="text" required autofocus value="<?= View::escape($login) ?>"
                   autocapitalize="off" autocorrect="off" spellcheck="false" autocomplete="username">
            <label for="password">Mot de passe</label>
            <input id="password" name="password" type="password" required
                   autocomplete="current-password">
            <button type="submit" class="primary">Entrer</button>
        </form>
        <p class="muted"><a href="<?= View::escape(View::url('/forgot')) ?>">Mot de passe oublié ?</a></p>
    </main>
</body>
</html>
