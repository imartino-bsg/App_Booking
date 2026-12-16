<?php
/** @var array{key:string, errors:array<string,string>, old:array<string,mixed>} $form */
include __DIR__ . '/_head.php';
$action = ($basePath ?? '') . '/admin/impostazioni/operatori';
$basePathValue = $basePath ?? '';
$operatorForm = static function (string $key, ?object $op) use ($e, $csrf, $action, $form, $services, $weekdays, $maxRanges, $shifts, $basePathValue): void {
    $failed = $form['key'] === $key;
    $old = $failed ? $form['old'] : [];
    $errors = $failed ? $form['errors'] : [];
    $name = $failed ? (string) ($old['name'] ?? '') : ($op->name ?? '');
    $chosen = $failed ? (array) ($old['services'] ?? []) : ($op->serviceIds ?? []);
    ?>
    <form method="post" action="<?= $e($action) ?>" class="settings-form" enctype="multipart/form-data">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="save">
<?php if ($op !== null): ?>        <input type="hidden" name="id" value="<?= (int) $op->id ?>">
<?php endif; ?>
        <label>Nome
            <input type="text" name="name" value="<?= $e($name) ?>" maxlength="80" required>
            <?php if (!empty($errors['name'])): ?><span class="error" role="alert"><?= $e($errors['name']) ?></span><?php endif; ?>
        </label>
        <fieldset>
            <legend>Servizi che esegue</legend>
<?php foreach ($services as $s): ?>
            <label class="check"><input type="checkbox" name="services[]" value="<?= (int) $s->id ?>"<?= in_array((int) $s->id, array_map('intval', $chosen), true) ? ' checked' : '' ?>> <?= $e($s->name) ?><?= $s->active ? '' : ' (disattivato)' ?></label>
<?php endforeach; ?>
            <?php if (!empty($errors['services'])): ?><span class="error" role="alert"><?= $e($errors['services']) ?></span><?php endif; ?>
        </fieldset>
        <label>Foto (facoltativa, JPG, PNG o WebP, massimo 5 MB)
            <?php if (!empty($op->photo)): ?><img class="thumb" src="<?= $e($basePathValue . '/media/' . $op->photo) ?>" alt="" height="64"><?php endif; ?>
            <input type="file" name="photo" accept="image/jpeg,image/png,image/webp">
            <?php if (!empty($errors['photo'])): ?><span class="error" role="alert"><?= $e($errors['photo']) ?></span><?php endif; ?>
            <?php if (!empty($old['photoLost'])): ?><span class="muted">Dopo aver corretto gli errori, scegli di nuovo la foto.</span><?php endif; ?>
        </label>
        <fieldset>
            <legend>Turni settimanali (HH:MM, fino a 3 fasce al giorno)</legend>
<?php foreach ($weekdays as $wd => $label):
        $rows = $failed ? (array) ($old['shifts'][$wd] ?? []) : ($shifts[(int) ($op->id ?? 0)][$wd] ?? []);
?>
            <div class="shift-day">
                <strong><?= $e($label) ?></strong>
                <?php $namePrefix = 'shifts[' . $wd . ']'; include __DIR__ . '/_ranges.php'; ?>
                <?php if (!empty($errors['shift' . $wd])): ?><span class="error" role="alert"><?= $e($errors['shift' . $wd]) ?></span><?php endif; ?>
            </div>
<?php endforeach; ?>
        </fieldset>
        <button type="submit" class="primary"><?= $op === null ? 'Aggiungi operatore' : 'Salva' ?></button>
    </form>
<?php };
?>
<?php foreach ($operators as $op): ?>
<section class="card setting-item<?= $op->active ? '' : ' inactive' ?>">
    <h2><?= $e($op->name) ?></h2>
    <?php $operatorForm((string) $op->id, $op); ?>
<?php if (!empty($op->photo)): ?>
    <form method="post" action="<?= $e($action) ?>" class="inline-form">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="remove_photo">
        <input type="hidden" name="id" value="<?= (int) $op->id ?>">
        <button type="submit" class="secondary">Rimuovi foto</button>
    </form>
<?php endif; ?>
    <form method="post" action="<?= $e($action) ?>" class="inline-form">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="<?= $op->active ? 'deactivate' : 'activate' ?>">
        <input type="hidden" name="id" value="<?= (int) $op->id ?>">
        <button type="submit" class="secondary"><?= $op->active ? 'Disattiva' : 'Riattiva' ?></button>
        <?php if (!$op->active): ?><span class="muted">Disattivato: non si prenota online, gli appuntamenti esistenti restano.</span><?php endif; ?>
    </form>
</section>
<?php endforeach; ?>

<section class="card setting-item">
    <h2>Nuovo operatore</h2>
    <?php $operatorForm('new', null); ?>
</section>
