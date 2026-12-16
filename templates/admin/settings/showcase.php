<?php
/** @var array{key:string, errors:array<string,string>, old:array<string,mixed>} $form */
include __DIR__ . '/_head.php';
$failed = $form['key'] === 'showcase';
$v = static fn (string $k): string => $failed && isset($form['old'][$k]) ? (string) $form['old'][$k] : (string) $values[$k];
$err = static fn (string $k): string => $failed ? ($form['errors'][$k] ?? '') : '';
$lines = [
    'salon_address' => ['Indirizzo', 'text'], 'salon_phone' => ['Telefono', 'tel'], 'salon_whatsapp' => ['WhatsApp', 'tel'],
    'salon_email' => ['Email del salone', 'email'], 'instagram_url' => ['Link Instagram (https://…)', 'text'],
    'legal_name' => ['Ragione sociale', 'text'], 'vat_number' => ['Partita IVA', 'text'],
];
?>
<section class="card setting-item">
    <form method="post" action="<?= $e(($basePath ?? '') . '/admin/impostazioni/vetrina') ?>" class="settings-form" enctype="multipart/form-data">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <label>Descrizione del salone (massimo 1000 caratteri)
            <textarea name="salon_description" rows="6" maxlength="1000"><?= $e($v('salon_description')) ?></textarea>
            <?php if ($m = $err('salon_description')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
        </label>
<?php foreach ($lines as $name => [$label, $type]): ?>
        <label><?= $e($label) ?>
            <input type="<?= $type ?>" name="<?= $e($name) ?>" value="<?= $e($v($name)) ?>">
            <?php if ($m = $err($name)): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
        </label>
<?php endforeach; ?>
        <label>Foto principale (JPG, PNG o WebP, massimo 5 MB)
            <?php if ($values['hero_photo'] !== ''): ?><img class="thumb" src="<?= $e(($basePath ?? '') . '/media/' . $values['hero_photo']) ?>" alt="" height="96"><?php endif; ?>
            <input type="file" name="hero_photo" accept="image/jpeg,image/png,image/webp">
            <?php if ($m = $err('hero_photo')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
        </label>
        <button type="submit" class="primary">Salva</button>
    </form>
<?php if ($values['hero_photo'] !== ''): ?>
    <form method="post" action="<?= $e(($basePath ?? '') . '/admin/impostazioni/vetrina') ?>" class="inline-form">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="remove_photo">
        <button type="submit" class="secondary">Rimuovi foto</button>
    </form>
<?php endif; ?>
</section>
