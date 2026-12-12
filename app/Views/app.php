<?php

declare(strict_types=1);

/** @var array{total:int} $counters */
/** @var string $csrf */
/** @var string $appName */

use Vinyle\View;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#f6f4f1" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#14120f" media="(prefers-color-scheme: dark)">
    <title><?= View::escape($appName) ?></title>
    <link rel="stylesheet" href="<?= View::escape(View::asset('assets/styles.css')) ?>">
    <script>
        window.__APP__ = <?= json_encode([
            'csrf' => $csrf,
            'basePath' => rtrim((string) \Vinyle\Config::get('app.base_path', ''), '/'),
            'total' => $counters['total'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
    </script>
    <script src="<?= View::escape(View::asset('assets/app.js')) ?>" defer></script>
</head>
<body>
    <header class="bar">
        <div class="bar-top">
            <h1><?= View::escape($appName) ?></h1>
            <p class="count" id="count" aria-live="polite"></p>
            <button type="button" class="icon" id="open-settings" aria-label="Réglages">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h10"/></svg>
            </button>
        </div>

        <div class="search">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="M16 16l4 4"/></svg>
            <input type="search" id="search" placeholder="Artiste ou album" aria-label="Rechercher un artiste ou un album"
                   autocomplete="off" autocapitalize="off" spellcheck="false">
            <button type="button" class="clear" id="clear-search" aria-label="Effacer" hidden>&times;</button>
        </div>

        <div class="bar-actions">
            <button type="button" class="primary" id="add">Ajouter des vinyles</button>
            <button type="button" class="ghost" id="toggle-view" aria-label="Changer de vue">
                <svg viewBox="0 0 24 24" aria-hidden="true" id="view-icon"><path d="M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z"/></svg>
            </button>
        </div>

        <div class="sorts" role="group" aria-label="Trier">
            <button type="button" data-sort="artist" class="is-active">Artiste</button>
            <button type="button" data-sort="title">Titre</button>
            <button type="button" data-sort="added">Ajout</button>
            <button type="button" data-sort="pending" id="filter-pending" hidden></button>
        </div>
    </header>

    <main>
        <p class="resume" id="resume" hidden></p>
        <div id="grid" class="grid" aria-live="polite"></div>
        <p class="empty" id="empty" hidden></p>
    </main>

    <dialog id="sheet" class="sheet"></dialog>
    <dialog id="importer" class="sheet"></dialog>

    <input type="file" id="file-camera" accept="image/*" capture="environment" multiple hidden>
    <input type="file" id="file-picker" accept="image/*" multiple hidden>
</body>
</html>
