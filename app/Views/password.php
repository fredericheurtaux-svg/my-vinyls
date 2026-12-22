<?php

declare(strict_types=1);

/** @var string|null $error */
/** @var string $csrf */
/** @var bool $mustChange */
/** @var string $login */
/** @var string $displayName */
/** @var string $appName */

use Vinyle\View;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title><?= $mustChange ? 'Nouveau mot de passe' : 'Changer le mot de passe' ?> · <?= View::escape($appName) ?></title>
    <link rel="stylesheet" href="<?= View::escape(View::asset('assets/styles.css')) ?>">
</head>
<body class="layout-centered">
    <main class="login">
        <h1>Changer le mot de passe</h1>
        <p class="muted"><?= View::escape($displayName) ?> (<?= View::escape($login) ?>)</p>

        <?php if ($mustChange): ?>
            <p class="muted">Votre mot de passe est temporaire. Choisissez un nouveau mot de passe pour continuer.</p>
        <?php endif; ?>

        <?php if ($error !== null): ?>
            <p class="alert" role="alert"><?= View::escape($error) ?></p>
        <?php endif; ?>

        <form method="post" action="<?= View::escape(View::url('/password')) ?>" autocomplete="on">
            <input type="hidden" name="_csrf" value="<?= View::escape($csrf) ?>">
            <?php if (!$mustChange): ?>
                <label for="current">Mot de passe actuel</label>
                <input id="current" name="current" type="password" required autocomplete="current-password">
            <?php endif; ?>
            <label for="password">Nouveau mot de passe</label>
            <input id="password" name="password" type="password" required minlength="10" autocomplete="new-password"
                   <?= $mustChange ? 'autofocus' : '' ?>>
            <label for="confirm">Confirmer le nouveau mot de passe</label>
            <input id="confirm" name="confirm" type="password" required minlength="10" autocomplete="new-password">
            <button type="submit" class="primary">Enregistrer</button>
        </form>

        <?php if (!$mustChange): ?>
            <p class="muted"><a href="<?= View::escape(View::url('/')) ?>">Revenir à la collection</a></p>
        <?php endif; ?>
    </main>
</body>
</html>
