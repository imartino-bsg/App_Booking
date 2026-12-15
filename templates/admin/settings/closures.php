<?php
/** @var array{key:string, errors:array<string,string>, old:array<string,mixed>} $form */
include __DIR__ . '/_head.php';
$action = ($basePath ?? '') . '/admin/impostazioni/chiusure';
$old = $form['key'] === 'new' ? $form['old'] : [];
$errors = $form['key'] === 'new' ? $form['errors'] : [];
?>
<section class="card setting-item">
    <h2>Nuova chiusura</h2>
    <form method="post" action="<?= $e($action) ?>" class="settings-form">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="add">
        <label>Chi
            <select name="operator_id">
                <option value="">Tutto il salone</option>
<?php foreach ($operatorNames as $id => $name): ?>
                <option value="<?= $id ?>"<?= (string) ($old['operator_id'] ?? '') === (string) $id ? ' selected' : '' ?>><?= $e($name) ?></option>
<?php endforeach; ?>
            </select>
            <?php if (!empty($errors['operator_id'])): ?><span class="error" role="alert"><?= $e($errors['operator_id']) ?></span><?php endif; ?>
        </label>
        <label>Dal giorno e ora
            <input type="datetime-local" name="start" value="<?= $e((string) ($old['start'] ?? '')) ?>" required>
            <?php if (!empty($errors['start'])): ?><span class="error" role="alert"><?= $e($errors['start']) ?></span><?php endif; ?>
        </label>
        <label>Al giorno e ora
            <input type="datetime-local" name="end" value="<?= $e((string) ($old['end'] ?? '')) ?>" required>
            <?php if (!empty($errors['end'])): ?><span class="error" role="alert"><?= $e($errors['end']) ?></span><?php endif; ?>
        </label>
        <label>Motivo (facoltativo)
            <input type="text" name="reason" value="<?= $e((string) ($old['reason'] ?? '')) ?>" maxlength="160">
            <?php if (!empty($errors['reason'])): ?><span class="error" role="alert"><?= $e($errors['reason']) ?></span><?php endif; ?>
        </label>
        <button type="submit" class="primary">Aggiungi chiusura</button>
    </form>
</section>

<section class="card setting-item">
    <h2>Chiusure in corso e future</h2>
<?php if ($closures === []): ?>
    <p class="muted">Nessuna chiusura in programma.</p>
<?php else: ?>
    <ul class="closure-list">
<?php foreach ($closures as $c): ?>
        <li>
            <div>
                <strong><?= $c->operatorId === null ? 'Tutto il salone' : $e($operatorNames[$c->operatorId] ?? 'Operatore') ?></strong>
                <span>dal <?= $e($c->start->format('d/m/Y H:i')) ?> al <?= $e($c->end->format('d/m/Y H:i')) ?></span>
                <?php if ($c->reason !== null && $c->reason !== ''): ?><span class="muted"><?= $e($c->reason) ?></span><?php endif; ?>
            </div>
            <form method="post" action="<?= $e($action) ?>">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int) $c->id ?>">
                <button type="submit" class="secondary">Elimina</button>
            </form>
        </li>
<?php endforeach; ?>
    </ul>
<?php endif; ?>
</section>
