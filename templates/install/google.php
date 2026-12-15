<h1><?= $e($title) ?></h1>
<p>I clienti prenotano accedendo con il loro account Google. Se il progetto Google Cloud del salone non è ancora pronto puoi lasciare vuoti i campi e completarli più tardi dalla sezione Tecnico: fino ad allora le prenotazioni online non funzionano.</p>
<form method="post" action="<?= $e(($basePath ?? '') . '/install') ?>" class="settings-form">
<?php include __DIR__ . '/_form_open.php'; ?>
<?php include __DIR__ . '/_google_fields.php'; ?>
    <button type="submit" class="primary">Avanti</button>
</form>
