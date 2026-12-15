<h1><?= $e($title) ?></h1>
<p>La casella email del salone da cui partono conferme e promemoria. «Invia email di prova» manda un messaggio all'email dell'installatore senza passare al passo successivo.</p>
<?php if (!empty($flash)): ?><p class="notice" role="status"><?= $e($flash) ?></p><?php endif; ?>
<form method="post" action="<?= $e(($basePath ?? '') . '/install') ?>" class="settings-form">
<?php include __DIR__ . '/_form_open.php'; ?>
<?php include __DIR__ . '/_smtp_fields.php'; ?>
    <div class="form-actions">
        <button type="submit" name="action" value="test" class="secondary">Invia email di prova</button>
        <button type="submit" name="action" value="save" class="primary">Avanti</button>
    </div>
</form>
