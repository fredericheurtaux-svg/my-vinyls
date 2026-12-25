<?php

declare(strict_types=1);

/** @var string $csrf */
/** @var string $appName */
/** @var string $displayName */
/** @var string $collectionId */
/** @var string $collectionName */

use Vinyle\Config;
use Vinyle\View;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>Partage de ma collection · <?= View::escape($appName) ?></title>
    <link rel="stylesheet" href="<?= View::escape(View::asset('assets/styles.css')) ?>">
    <script>
        window.__SHARE__ = <?= json_encode([
            'csrf' => $csrf,
            'basePath' => rtrim((string) Config::get('app.base_path', ''), '/'),
            'collectionId' => $collectionId,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
    </script>
    <script src="<?= View::escape(View::asset('assets/share.js')) ?>" defer></script>
</head>
<body>
    <header class="bar">
        <div class="bar-top">
            <h1>Partage de ma collection</h1>
            <p class="count"><?= View::escape($collectionName) ?></p>
            <a class="icon" href="<?= View::escape(View::url('/')) ?>" aria-label="Retour à ma collection">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>
            </a>
        </div>
    </header>

    <main class="admin share">
        <p class="muted">Les personnes invitées peuvent consulter cette collection en lecture seule : voir les vinyles, les pochettes, rechercher et filtrer. Elles ne peuvent rien modifier, ni accéder à vos statistiques.</p>

        <p id="share-status" class="muted" aria-live="polite"></p>
        <p id="share-error" class="alert" role="alert" hidden></p>
        <div id="share-link" class="alert" role="status" hidden></div>

        <section class="admin-box">
            <h2>Inviter une personne</h2>
            <form id="invite-form" class="stack" autocomplete="off">
                <label for="invite-name">Nom de la personne</label>
                <input id="invite-name" name="name" type="text" required maxlength="80" autocomplete="off">
                <label for="invite-email">Adresse e-mail</label>
                <input id="invite-email" name="email" type="email" required maxlength="190" autocomplete="off"
                       autocapitalize="off" spellcheck="false">
                <button type="submit" class="primary">Envoyer l'invitation</button>
            </form>
        </section>

        <section>
            <h2>Personnes ayant accès</h2>
            <ul id="share-list" class="accounts"></ul>
        </section>

        <p class="admin-links">
            <a href="<?= View::escape(View::url('/')) ?>">Ma collection</a>
            · <a href="<?= View::escape(View::url('/password')) ?>">Changer mon mot de passe</a>
        </p>
    </main>
</body>
</html>
