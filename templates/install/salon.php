<h1><?= $e($title) ?></h1>
<p>Nome, colori e logo compaiono sulla vetrina, nelle pagine di prenotazione e nelle email. Si possono cambiare in seguito dalla sezione Tecnico.</p>
<form method="post" action="<?= $e(($basePath ?? '') . '/install') ?>" class="settings-form" enctype="multipart/form-data">
<?php include __DIR__ . '/_form_open.php'; ?>
<?php include __DIR__ . '/_salon_fields.php'; ?>
    <button type="submit" class="primary">Avanti</button>
</form>
