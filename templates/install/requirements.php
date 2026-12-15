<?php
/** @var list<array{label:string, ok:bool, hint:string}> $checks */
$allOk = !in_array(false, array_column($checks, 'ok'), true);
?>
<h1><?= $e($title) ?></h1>
<p>Prima di cominciare controlliamo che l'hosting abbia tutto il necessario.</p>
<ul class="req-list">
<?php foreach ($checks as $c): ?>
    <li class="<?= $c['ok'] ? 'ok' : 'ko' ?>">
        <strong><?= $c['ok'] ? '✔' : '✘' ?> <?= $e($c['label']) ?></strong>
<?php if (!$c['ok']): ?>
        <span class="hint"><?= $e($c['hint']) ?></span>
<?php endif; ?>
    </li>
<?php endforeach; ?>
</ul>
<?php if ($allOk): ?>
<form method="post" action="<?= $e(($basePath ?? '') . '/install') ?>" class="settings-form">
<?php include __DIR__ . '/_form_open.php'; ?>
    <button type="submit" class="primary">Avanti</button>
</form>
<?php else: ?>
<p class="error" role="alert">Risolvi i punti segnati in rosso dal pannello dell'hosting, poi ricarica questa pagina.</p>
<p><a href="<?= $e(($basePath ?? '') . '/install') ?>">Controlla di nuovo</a></p>
<?php endif; ?>
