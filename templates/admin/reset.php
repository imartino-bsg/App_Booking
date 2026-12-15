<section class="card auth-card">
    <h1>Nuova password</h1>
<?php if (!$valid): ?>
    <p class="error" role="alert">Il link non è valido o è scaduto.</p>
    <p><a href="<?= $e($basePath) ?>/admin/password-reset">Richiedi un nuovo link</a></p>
<?php else: ?>
    <?php if (!empty($error)): ?><p class="error" role="alert"><?= $e($error) ?></p><?php endif; ?>
    <form method="post" action="<?= $e($basePath) ?>/admin/reset">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="token" value="<?= $e($token) ?>">
        <label>Nuova password (almeno 10 caratteri)
            <input type="password" name="password" autocomplete="new-password" minlength="10" required autofocus>
        </label>
        <label>Ripeti la password
            <input type="password" name="password2" autocomplete="new-password" minlength="10" required>
        </label>
        <button type="submit" class="primary">Salva la password</button>
    </form>
<?php endif; ?>
</section>
