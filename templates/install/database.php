<?php
/** @var array<string,string> $values @var array<string,string> $errors */
$err = static fn (string $k): string => $errors[$k] ?? '';
?>
<h1><?= $e($title) ?></h1>
<p>Inserisci i dati del database creato dal pannello dell'hosting. Al clic su «Avanti» proviamo la connessione e creiamo le tabelle.</p>
<?php if ($m = $err('db')): ?><p class="error" role="alert"><?= $e($m) ?></p><?php endif; ?>
<form method="post" action="<?= $e(($basePath ?? '') . '/install') ?>" class="settings-form">
<?php include __DIR__ . '/_form_open.php'; ?>
<?php foreach (['db_host' => 'Server del database (di solito localhost)', 'db_name' => 'Nome del database', 'db_user' => 'Utente'] as $name => $label): ?>
    <label><?= $e($label) ?>
        <input type="text" name="<?= $name ?>" value="<?= $e($values[$name] ?? '') ?>" required>
        <?php if ($m = $err($name)): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
    </label>
<?php endforeach; ?>
    <label>Password del database
        <input type="password" name="db_pass" value="" autocomplete="off">
    </label>
    <button type="submit" class="primary">Avanti</button>
</form>
