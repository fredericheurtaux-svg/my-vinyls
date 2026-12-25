<?php

declare(strict_types=1);

/** @var string $state */
/** @var array<string, mixed>|null $invitation */
/** @var array<string, mixed>|null $collection */
/** @var string $manager */
/** @var bool $accountExists */
/** @var string|null $error */
/** @var string $csrf */
/** @var string $token */
/** @var string $name */
/** @var bool $loggedIn */
/** @var string $loggedInName */
/** @var string $loggedInEmail */
/** @var string $appName */

use Vinyle\View;

$collectionName = (string) ($collection['name'] ?? '');
$invitedEmail = (string) ($invitation['email'] ?? '');
$messages = [
    'unknown' => 'Ce lien d\'invitation n\'est pas valide.',
    'used' => 'Cette invitation a déjà été utilisée.',
    'expired' => 'Cette invitation a expiré. Demandez un nouveau lien au gestionnaire de la collection.',
    'collection' => 'La collection concernée n\'est plus disponible.',
    'inactive' => 'Le compte associé à cette adresse est désactivé.',
    'unverified' => 'Un compte existe pour cette adresse mais son adresse e-mail n\'est pas vérifiée.',
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>Invitation · <?= View::escape($appName) ?></title>
    <link rel="stylesheet" href="<?= View::escape(View::asset('assets/styles.css')) ?>">
</head>
<body class="layout-centered">
    <main class="login">
        <h1>Invitation à une collection</h1>

        <?php if ($error !== null): ?>
            <p class="alert" role="alert"><?= View::escape($error) ?></p>
        <?php endif; ?>

        <?php if ($state === 'valid' || $state === 'login_required' || $state === 'wrong_account'): ?>
            <p class="muted">
                <strong><?= View::escape($manager) ?></strong> vous invite à consulter en lecture seule la collection
                <strong><?= View::escape($collectionName) ?></strong>
                (<?= View::escape($invitedEmail) ?>).
            </p>
            <p class="muted">Cette invitation permet de consulter les vinyles, les rechercher et filtrer, sans pouvoir les modifier.</p>
        <?php else: ?>
            <p class="alert" role="alert"><?= View::escape($messages[$state] ?? 'Cette invitation n\'est pas valide.') ?></p>
        <?php endif; ?>

        <?php if ($state === 'valid' && $accountExists): ?>
            <form method="post" action="<?= View::escape(View::url('/invitation')) ?>">
                <input type="hidden" name="_csrf" value="<?= View::escape($csrf) ?>">
                <input type="hidden" name="token" value="<?= View::escape($token) ?>">
                <p class="muted">Connecté en tant que <strong><?= View::escape($loggedInName) ?></strong> (<?= View::escape($loggedInEmail) ?>).</p>
                <button type="submit" class="primary">Accepter l'invitation</button>
            </form>
        <?php elseif ($state === 'valid' && !$accountExists): ?>
            <form method="post" action="<?= View::escape(View::url('/invitation')) ?>" autocomplete="on">
                <input type="hidden" name="_csrf" value="<?= View::escape($csrf) ?>">
                <input type="hidden" name="token" value="<?= View::escape($token) ?>">
                <label for="name">Votre nom</label>
                <input id="name" name="name" type="text" required maxlength="80" value="<?= View::escape($name) ?>" autocomplete="name">
                <label for="password">Mot de passe</label>
                <input id="password" name="password" type="password" required minlength="10" autocomplete="new-password">
                <label for="confirm">Confirmer le mot de passe</label>
                <input id="confirm" name="confirm" type="password" required minlength="10" autocomplete="new-password">
                <p class="muted">Votre identifiant de connexion sera votre adresse e-mail : <?= View::escape($invitedEmail) ?>.</p>
                <button type="submit" class="primary">Créer mon compte et accepter</button>
            </form>
        <?php elseif ($state === 'login_required'): ?>
            <p class="muted">Un compte existe déjà pour cette adresse. Connectez-vous avec ce compte, puis rouvrez ce lien d'invitation.</p>
            <p><a class="button primary" href="<?= View::escape(View::url('/login')) ?>">Se connecter</a></p>
        <?php elseif ($state === 'wrong_account'): ?>
            <p class="alert" role="alert">Cette invitation est destinée à <?= View::escape($invitedEmail) ?>. Vous êtes connecté avec un autre compte (<?= View::escape($loggedInEmail) ?>).</p>
            <form method="post" action="<?= View::escape(View::url('/logout')) ?>">
                <input type="hidden" name="_csrf" value="<?= View::escape($csrf) ?>">
                <button type="submit">Se déconnecter</button>
            </form>
        <?php else: ?>
            <p class="muted"><a href="<?= View::escape(View::url('/')) ?>">Revenir à l'application</a></p>
        <?php endif; ?>
    </main>
</body>
</html>
