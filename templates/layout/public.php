<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($title ?? 'Prenotazioni') ?></title>
    <link rel="stylesheet" href="<?= $e($basePath ?? '') ?>/assets/css/base.css">
    <link rel="stylesheet" href="<?= $e($basePath ?? '') ?>/assets/css/public.css">
<?php if (isset($branding)): ?>
<?php include __DIR__ . '/../partials/theme.php'; ?>
<?php endif; ?>
<?php foreach (($meta ?? []) as $m): ?>
    <meta <?= $m[0] ?>="<?= $e($m[1]) ?>" content="<?= $e($m[2]) ?>">
<?php endforeach; ?>
</head>
<body class="public">
<?php if (isset($branding)): ?>
<header class="site-header">
    <a href="<?= $e($basePath ?? '') ?>/">
<?php if ($logo = $branding->logoUrl($basePath ?? '')): ?>
        <img class="site-logo" src="<?= $e($logo) ?>" alt="" height="32">
<?php endif; ?>
        <span><?= $e($branding->salonName()) ?></span>
    </a>
</header>
<?php endif; ?>
<main class="public-main">
<?= $content ?? '' ?>
</main>
</body>
</html>
