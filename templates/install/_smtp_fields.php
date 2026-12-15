<?php
/**
 * Campi SMTP, comuni a procedura guidata e sezione tecnica. La password non viene mai rimostrata.
 * @var array<string,string> $values @var array<string,string> $errors @var bool $hasSmtpPass
 */
$err = static fn (string $k): string => $errors[$k] ?? '';
?>
    <label>Server SMTP (esempio: smtps.aruba.it o smtp.hostinger.com)
        <input type="text" name="smtp_host" value="<?= $e($values['smtp_host']) ?>" required>
        <?php if ($m = $err('smtp_host')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
    </label>
    <label>Porta
        <input type="number" name="smtp_port" value="<?= $e($values['smtp_port']) ?>" min="1" max="65535" required>
        <?php if ($m = $err('smtp_port')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
    </label>
    <label>Sicurezza
        <select name="smtp_secure">
<?php foreach (\App\Install\ConfigForm::SECURITY as $key => $label): ?>
            <option value="<?= $e($key) ?>"<?= $values['smtp_secure'] === $key ? ' selected' : '' ?>><?= $e($label) ?></option>
<?php endforeach; ?>
        </select>
        <?php if ($m = $err('smtp_secure')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
    </label>
    <label>Utente (di solito l'indirizzo email completo)
        <input type="text" name="smtp_user" value="<?= $e($values['smtp_user']) ?>" autocomplete="off">
        <?php if ($m = $err('smtp_user')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
    </label>
    <label>Password
        <input type="password" name="smtp_pass" value="" autocomplete="new-password"<?= $hasSmtpPass ? ' placeholder="Già inserita: lascia vuoto per non cambiarla"' : '' ?>>
    </label>
    <label>Email del mittente
        <input type="email" name="smtp_from_email" value="<?= $e($values['smtp_from_email']) ?>" required>
        <?php if ($m = $err('smtp_from_email')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
    </label>
    <label>Nome del mittente
        <input type="text" name="smtp_from_name" value="<?= $e($values['smtp_from_name']) ?>" maxlength="120">
        <?php if ($m = $err('smtp_from_name')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
    </label>
