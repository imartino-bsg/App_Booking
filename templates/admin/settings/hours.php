<?php
/** @var array{key:string, errors:array<string,string>, old:array<string,mixed>} $form */
include __DIR__ . '/_head.php';
?>
<p class="muted">Fino a 3 fasce per giorno (HH:MM); lascia vuoto il giorno di chiusura. Cambiare gli orari non sposta gli appuntamenti già presi.</p>
<?php foreach ($weekdays as $wd => $label):
    $failed = $form['key'] === (string) $wd;
    $rows = $failed ? (array) ($form['old']['ranges'] ?? []) : ($opening[$wd] ?? []);
?>
<section class="card setting-item">
    <form method="post" action="<?= $e(($basePath ?? '') . '/admin/impostazioni/orari') ?>" class="settings-form hours-form">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="weekday" value="<?= $wd ?>">
        <h2><?= $e($label) ?></h2>
        <?php $namePrefix = 'ranges'; include __DIR__ . '/_ranges.php'; ?>
        <?php if ($failed && !empty($form['errors']['ranges'])): ?><p class="error" role="alert"><?= $e($form['errors']['ranges']) ?></p><?php endif; ?>
        <button type="submit" class="primary">Salva <?= $e(mb_strtolower($label)) ?></button>
    </form>
</section>
<?php endforeach; ?>
