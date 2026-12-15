<?php
/** @var array{key:string, errors:array<string,string>, old:array<string,mixed>} $form */
include __DIR__ . '/_head.php';
$action = ($basePath ?? '') . '/admin/impostazioni/servizi';
$price = static fn (?int $c): string => $c === null ? '' : number_format($c / 100, 2, ',', '');
// Valori del form: quelli inviati se è il form con errori, altrimenti quelli salvati.
$val = static fn (string $key, string $field, string $saved) => $form['key'] === $key ? (string) ($form['old'][$field] ?? '') : $saved;
$err = static fn (string $key, string $field): string => $form['key'] === $key ? ($form['errors'][$field] ?? '') : '';
$fields = static function (string $key, string $category, string $name, string $duration, string $priceText) use ($e, $val, $err): void { ?>
        <label>Categoria
            <input type="text" name="category" value="<?= $e($val($key, 'category', $category)) ?>" maxlength="80" list="categories">
            <?php if ($m = $err($key, 'category')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
        </label>
        <label>Nome
            <input type="text" name="name" value="<?= $e($val($key, 'name', $name)) ?>" maxlength="120" required>
            <?php if ($m = $err($key, 'name')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
        </label>
        <label>Durata (minuti)
            <input type="number" name="duration" value="<?= $e($val($key, 'duration', $duration)) ?>" min="5" max="480" step="5" inputmode="numeric" required>
            <?php if ($m = $err($key, 'duration')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
        </label>
        <label>Prezzo da (€, facoltativo)
            <input type="text" name="price" value="<?= $e($val($key, 'price', $priceText)) ?>" inputmode="decimal">
            <?php if ($m = $err($key, 'price')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
        </label>
<?php };
?>
<datalist id="categories">
<?php foreach (array_unique(array_map(static fn ($s) => $s->category, $services)) as $c): ?><option value="<?= $e($c) ?>"><?php endforeach; ?>
</datalist>

<?php foreach ($services as $s): ?>
<section class="card setting-item<?= $s->active ? '' : ' inactive' ?>">
    <form method="post" action="<?= $e($action) ?>" class="settings-form">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= (int) $s->id ?>">
        <?php $fields((string) $s->id, $s->category, $s->name, (string) $s->durationMinutes, $price($s->priceFromCents)); ?>
        <button type="submit" class="primary">Salva</button>
    </form>
    <form method="post" action="<?= $e($action) ?>" class="inline-form">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="<?= $s->active ? 'deactivate' : 'activate' ?>">
        <input type="hidden" name="id" value="<?= (int) $s->id ?>">
        <button type="submit" class="secondary"><?= $s->active ? 'Disattiva' : 'Riattiva' ?></button>
        <?php if (!$s->active): ?><span class="muted">Disattivato: non si prenota online, gli appuntamenti esistenti restano.</span><?php endif; ?>
    </form>
</section>
<?php endforeach; ?>

<section class="card setting-item">
    <h2>Nuovo servizio</h2>
    <form method="post" action="<?= $e($action) ?>" class="settings-form">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="save">
        <?php $fields('new', '', '', '30', ''); ?>
        <button type="submit" class="primary">Aggiungi servizio</button>
    </form>
</section>
