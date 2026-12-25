<?php

declare(strict_types=1);

/** @var array{total:int} $counters */
/** @var string $csrf */
/** @var string $appName */
/** @var array{login:string,display_name:string,role:string,is_admin:bool,ai_enabled:bool} $user */
/** @var array{id:string,name:string,role:string,can_write:bool,read_only:bool} $collection */
/** @var list<array{id:string,name:string,manager:string,role:string}> $collections */
/** @var array{version:int,owners:list<string>,categories:list<string>,styles:list<string>,display:array{cover_size:int,view:string,sort:string,value_dir:string,resolution:?string}} $settings */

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
            'user' => $user,
            'collection' => $collection,
            'collections' => $collections,
            'settings' => $settings,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
    </script>
    <script src="<?= View::escape(View::asset('assets/crop.js')) ?>" defer></script>
    <script src="<?= View::escape(View::asset('assets/app.js')) ?>" defer></script>
</head>
<body>
    <header class="bar">
        <div class="bar-top">
            <h1><?= View::escape($appName) ?></h1>
            <p class="readonly-badge" id="readonly-badge" hidden>Lecture seule</p>
            <p class="count" id="count" aria-live="polite"></p>
            <button type="button" class="icon" id="open-menu" aria-label="Menu">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
            </button>
        </div>

        <div class="collection-bar" id="collection-bar" hidden>
            <label for="collection-switch">Collection</label>
            <select id="collection-switch"></select>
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

        <div class="sorts" role="group" aria-label="Trier et filtrer">
            <button type="button" data-sort="artist" class="is-active">Artiste</button>
            <button type="button" data-sort="title">Titre</button>
            <button type="button" data-sort="added">Ajout</button>
            <button type="button" data-sort="value" id="filter-value" hidden>Valeur <span class="dir" id="value-dir">&darr;</span></button>
            <button type="button" data-sort="pending" id="filter-pending" hidden></button>
            <button type="button" data-sort="unvalued" id="filter-unvalued" hidden>Non valorisés</button>
        </div>

        <div class="tools">
            <select id="filter-owner" aria-label="Filtrer par propriétaire" hidden></select>
            <label class="size">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4z"/></svg>
                <input type="range" id="cover-size" min="80" max="400" step="10" value="150" aria-label="Taille des pochettes">
            </label>
            <button type="button" class="chip" id="toggle-select" aria-pressed="false">Sélectionner</button>
        </div>

        <p class="summary" id="summary" hidden></p>
    </header>

    <main>
        <p class="resume" id="resume" hidden></p>
        <div id="grid" class="grid" aria-live="polite"></div>
        <p class="empty" id="empty" hidden></p>
    </main>

    <dialog id="sheet" class="sheet"></dialog>
    <dialog id="importer" class="sheet"></dialog>

    <div class="selection" id="selection" hidden>
        <div class="selection-info">
            <strong id="selection-count"></strong>
            <span id="selection-value"></span>
        </div>
        <button type="button" class="ghost" id="assign-owner">Propriétaire</button>
        <button type="button" class="ghost" id="end-selection">Terminer</button>
    </div>

    <input type="file" id="file-camera" accept="image/*" capture="environment" multiple hidden>
    <input type="file" id="file-picker" accept="image/*" multiple hidden>
</body>
</html>
