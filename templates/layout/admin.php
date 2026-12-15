<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title><?= $e($title ?? 'Area riservata') ?></title>
    <link rel="stylesheet" href="<?= $e($basePath ?? '') ?>/assets/css/base.css">
    <link rel="stylesheet" href="<?= $e($basePath ?? '') ?>/assets/css/admin.css">
<?php if (isset($branding)): ?>
    <style>:root{--color-primary:<?= $e($branding->primaryColor()) ?>;--color-accent:<?= $e($branding->accentColor()) ?>;--font-body:<?= $e($branding->fontStack()) ?>}</style>
<?php endif; ?>
</head>
<body class="admin">
<?php if (!empty($adminUser)): ?>
<header class="admin-bar">
    <a href="<?= $e($basePath ?? '') ?>/admin">Agenda</a>
    <form method="post" action="<?= $e($basePath ?? '') ?>/admin/logout">
        <input type="hidden" name="_csrf" value="<?= $e($csrf ?? '') ?>">
        <button type="submit" class="link">Esci</button>
    </form>
</header>
<?php endif; ?>
<main class="admin-main">
<?= $content ?? '' ?>
</main>
</body>
</html>
