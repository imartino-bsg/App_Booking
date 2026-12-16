<section class="card auth-card">
    <h1>Password dimenticata</h1>
<?php if ($sent): ?>
    <p class="notice" role="status">Se l'indirizzo è registrato, riceverai un'email con le istruzioni per scegliere una nuova password. Il link vale 1 ora.</p>
    <p>Se l'email non arriva, controlla la posta indesiderata; puoi chiedere un nuovo link tra un'ora, quando questo scade.</p>
<?php else: ?>
    <?php if (!empty($error)): ?><p class="error" role="alert"><?= $e($error) ?></p><?php endif; ?>
    <form method="post" action="<?= $e($basePath) ?>/admin/password-reset">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <label>Email
            <input type="email" name="email" autocomplete="username" required autofocus>
        </label>
        <button type="submit" class="primary">Invia il link</button>
    </form>
<?php endif; ?>
    <p><a href="<?= $e($basePath) ?>/admin/login">Torna all'accesso</a></p>
</section>
