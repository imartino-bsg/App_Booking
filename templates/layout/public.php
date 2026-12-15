<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($title ?? 'Prenotazioni') ?></title>
    <link rel="stylesheet" href="<?= $e($basePath ?? '') ?>/assets/css/base.css">
    <link rel="stylesheet" href="<?= $e($basePath ?? '') ?>/assets/css/public.css">
<?php if (isset($branding)): ?>
    <style><?= $branding->cssVariables() /* sicuro: solo valori validati/costanti */ ?></style>
<?php endif; ?>
</head>
<body class="public">
<?php if (isset($branding)): ?>
<header class="site-header">
    <a href="<?= $e($basePath ?? '') ?>/"><?= $e($branding->salonName()) ?></a>
</header>
<?php endif; ?>
<main class="public-main">
<?= $content ?? '' ?>
</main>
</body>
</html>
