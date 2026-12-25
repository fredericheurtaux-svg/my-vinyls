<?php

declare(strict_types=1);

/** @var string|null $error */
/** @var string|null $notice */
/** @var string $csrf */
/** @var string $email */
/** @var string $appName */

use Vinyle\View;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>Mot de passe oublié · <?= View::escape($appName) ?></title>
    <link rel="stylesheet" href="<?= View::escape(View::asset('assets/styles.css')) ?>">
</head>
<body class="layout-centered">
    <main class="login">
        <h1>Mot de passe oublié</h1>
        <p class="muted">Indiquez l'adresse e-mail de votre compte. Un lien temporaire vous sera envoyé si un compte avec une adresse vérifiée y correspond.</p>

        <?php if ($error !== null): ?>
            <p class="alert" role="alert"><?= View::escape($error) ?></p>
        <?php endif; ?>
        <?php if ($notice !== null): ?>
            <p class="notice" role="status"><?= View::escape($notice) ?></p>
        <?php endif; ?>

        <form method="post" action="<?= View::escape(View::url('/forgot')) ?>" autocomplete="on">
            <input type="hidden" name="_csrf" value="<?= View::escape($csrf) ?>">
            <label for="email">Adresse e-mail</label>
            <input id="email" name="email" type="email" required autofocus value="<?= View::escape($email) ?>"
                   autocomplete="email" autocapitalize="off" spellcheck="false">
            <button type="submit" class="primary">Envoyer le lien</button>
        </form>
        <p class="muted"><a href="<?= View::escape(View::url('/login')) ?>">Revenir à la connexion</a></p>
    </main>
</body>
</html>
