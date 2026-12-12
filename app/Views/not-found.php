<?php

declare(strict_types=1);

use Vinyle\View;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Page introuvable</title>
    <link rel="stylesheet" href="<?= View::escape(View::asset('assets/styles.css')) ?>">
</head>
<body class="layout-centered">
    <main class="login">
        <h1>Page introuvable</h1>
        <p class="muted"><a href="<?= View::escape(View::url('/')) ?>">Revenir à la collection</a></p>
    </main>
</body>
</html>
