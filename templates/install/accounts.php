<?php
/** @var array<string,string> $values @var array<string,string> $errors */
$err = static fn (string $k): string => $errors[$k] ?? '';
$who = ['installer' => "Installatore (accesso tecnico, vede anche la sezione Tecnico)", 'owner' => 'Titolare del salone'];
?>
<h1><?= $e($title) ?></h1>
<p>Due account per l'area riservata. Le password devono avere almeno 10 caratteri; il titolare potrà cambiarla con «Password dimenticata?».</p>
<form method="post" action="<?= $e(($basePath ?? '') . '/install') ?>" class="settings-form">
<?php include __DIR__ . '/_form_open.php'; ?>
<?php foreach ($who as $key => $heading): ?>
    <h2><?= $e($heading) ?></h2>
    <label>Email
        <input type="email" name="<?= $key ?>_email" value="<?= $e($values[$key . '_email'] ?? '') ?>" required autocomplete="off">
        <?php if ($m = $err($key . '_email')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
    </label>
    <label>Password
        <input type="password" name="<?= $key ?>_password" value="" minlength="10" required autocomplete="new-password">
        <?php if ($m = $err($key . '_password')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
    </label>
<?php endforeach; ?>
    <button type="submit" class="primary">Avanti</button>
</form>
