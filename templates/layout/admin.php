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
<?php include __DIR__ . '/../partials/theme.php'; ?>
<?php endif; ?>
</head>
<body class="admin">
<?php if (!empty($adminUser)): ?>
<header class="admin-bar">
    <nav class="admin-nav" aria-label="Menu area riservata">
<?php
$items = ['agenda' => ['/admin', 'Agenda'], 'servizi' => ['/admin/impostazioni/servizi', 'Servizi'],
    'operatori' => ['/admin/impostazioni/operatori', 'Operatori'], 'orari' => ['/admin/impostazioni/orari', 'Orari'],
    'chiusure' => ['/admin/impostazioni/chiusure', 'Chiusure'], 'regole' => ['/admin/impostazioni/regole', 'Regole'],
    'vetrina' => ['/admin/impostazioni/vetrina', 'Vetrina']];
if ($adminUser->role->value === 'installer') {
    $items['tecnico'] = ['/admin/tecnico', 'Tecnico'];
}
foreach ($items as $key => [$path, $label]): ?>
        <a href="<?= $e(($basePath ?? '') . $path) ?>"<?= ($active ?? 'agenda') === $key ? ' aria-current="page"' : '' ?>><?= $e($label) ?></a>
<?php endforeach; ?>
    </nav>
    <form method="post" action="<?= $e($basePath ?? '') ?>/admin/logout">
        <input type="hidden" name="_csrf" value="<?= $e($csrf ?? '') ?>">
        <button type="submit" class="link">Esci</button>
    </form>
</header>
<?php endif; ?>
<main class="admin-main">
<?php if (!empty($adminUser) && isset($pendingMigrations) && $pendingMigrations instanceof Closure && $pendingMigrations() !== []): ?>
    <p class="warning" role="alert">Aggiornamento del database in sospeso: <?= $adminUser->role->value === 'installer' ? 'apri Tecnico › Aggiorna database.' : 'contatta il tecnico.' ?></p>
<?php endif; ?>
<?= $content ?? '' ?>
</main>
</body>
</html>
