<?php

declare(strict_types=1);

/** @var string $csrf */
/** @var string $appName */
/** @var string $displayName */
/** @var string $login */
/** @var string $userId */

use Vinyle\Config;
use Vinyle\View;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>Administration · <?= View::escape($appName) ?></title>
    <link rel="stylesheet" href="<?= View::escape(View::asset('assets/styles.css')) ?>">
    <script>
        window.__ADMIN__ = <?= json_encode([
            'csrf' => $csrf,
            'basePath' => rtrim((string) Config::get('app.base_path', ''), '/'),
            'userId' => $userId,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
    </script>
    <script src="<?= View::escape(View::asset('assets/admin.js')) ?>" defer></script>
</head>
<body>
    <header class="bar">
        <div class="bar-top">
            <h1>Administration</h1>
            <p class="count"><?= View::escape($displayName) ?></p>
            <a class="icon" href="<?= View::escape(View::url('/')) ?>" aria-label="Retour à ma collection">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>
            </a>
        </div>
    </header>

    <main class="admin">
        <p class="muted">Gestion des comptes. Vous ne voyez ici que les comptes et leur statut, jamais le contenu des collections.</p>

        <p id="admin-status" class="muted" aria-live="polite"></p>
        <p id="admin-error" class="alert" role="alert" hidden></p>
        <div id="secret" class="alert admin-secret" role="status" hidden></div>

        <section id="overview" class="admin-box">
            <h2>Tableau de bord</h2>
            <div id="overview-totals" class="stats-grid" aria-live="polite"></div>
            <h3>Quotas proches de la limite</h3>
            <ul id="overview-alerts" class="alerts-list"></ul>
        </section>

        <section>
            <h2>Comptes</h2>
            <ul id="accounts" class="accounts"></ul>
        </section>

        <section class="admin-box">
            <h2>Créer un compte</h2>
            <p class="muted">Un compte et sa collection privée sont créés ensemble. Un mot de passe temporaire s'affiche une seule fois : transmettez-le à l'utilisateur, qui devra le changer à sa première connexion.</p>
            <form id="create-account" class="stack" autocomplete="off">
                <label for="new-login">Identifiant</label>
                <input id="new-login" name="login" type="text" required minlength="3" maxlength="40"
                       pattern="[A-Za-z0-9][A-Za-z0-9._\-]{2,39}" autocapitalize="off" autocorrect="off" spellcheck="false">

                <label for="new-name">Nom affiché</label>
                <input id="new-name" name="display_name" type="text" maxlength="80">

                <label for="new-role">Rôle</label>
                <select id="new-role" name="role">
                    <option value="manager" selected>Gestionnaire de collection</option>
                    <option value="admin">Administrateur du site</option>
                </select>

                <label for="new-collection">Nom de la collection</label>
                <input id="new-collection" name="collection" type="text" maxlength="80" placeholder="Collection de …">

                <button type="submit" class="primary">Créer le compte et la collection</button>
            </form>
        </section>

        <p class="admin-links">
            <a href="<?= View::escape(View::url('/')) ?>">Ma collection</a>
            · <a href="<?= View::escape(View::url('/password')) ?>">Changer mon mot de passe</a>
        </p>
    </main>
</body>
</html>
