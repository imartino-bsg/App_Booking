<?php
/** @var array{key:string, errors:array<string,string>, old:array<string,mixed>} $form */
include __DIR__ . '/_head.php';
$failed = $form['key'] === 'rules';
$v = static fn (string $k): string => $failed ? (string) ($form['old'][$k] ?? '') : $values[$k];
$err = static fn (string $k): string => $failed ? ($form['errors'][$k] ?? '') : '';
$fields = [
    'min_notice_minutes' => ['Anticipo minimo di prenotazione (minuti, 0–2880)', 0, 2880],
    'max_window_days' => ['Si può prenotare fino a (giorni, 1–365)', 1, 365],
    'cancel_deadline_hours' => ['Disdetta online consentita fino a (ore prima, 0–168)', 0, 168],
    'reminder_hours' => ['Promemoria al cliente (ore prima, 1–72)', 1, 72],
];
?>
<section class="card setting-item">
    <form method="post" action="<?= $e(($basePath ?? '') . '/admin/impostazioni/regole') ?>" class="settings-form">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <label>Griglia degli orari (minuti)
            <select name="grid_minutes">
<?php foreach ($grids as $g): ?>
                <option value="<?= $g ?>"<?= $v('grid_minutes') === (string) $g ? ' selected' : '' ?>><?= $g ?></option>
<?php endforeach; ?>
<?php if (!in_array((int) $v('grid_minutes'), $grids, true)): ?>
                <option value="<?= $e($v('grid_minutes')) ?>" selected><?= $e($v('grid_minutes')) ?></option>
<?php endif; ?>
            </select>
            <?php if ($m = $err('grid_minutes')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
        </label>
<?php foreach ($fields as $name => [$label, $min, $max]): ?>
        <label><?= $e($label) ?>
            <input type="number" name="<?= $e($name) ?>" value="<?= $e($v($name)) ?>" min="<?= $min ?>" max="<?= $max ?>" inputmode="numeric" required>
            <?php if ($m = $err($name)): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
        </label>
<?php endforeach; ?>
        <button type="submit" class="primary">Salva</button>
    </form>
</section>
