<section class="card auth-card">
    <h1>Area riservata</h1>
    <?php if (!empty($notice)): ?><p class="notice" role="status"><?= $e($notice) ?></p><?php endif; ?>
    <?php if (!empty($error)): ?><p class="error" role="alert"><?= $e($error) ?></p><?php endif; ?>
    <form method="post" action="<?= $e($basePath) ?>/admin/login">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <label>Email
            <input type="email" name="email" value="<?= $e($email) ?>" autocomplete="username" required autofocus>
        </label>
        <label>Password
            <input type="password" name="password" autocomplete="current-password" required>
        </label>
        <button type="submit" class="primary">Accedi</button>
    </form>
    <p><a href="<?= $e($basePath) ?>/admin/password-reset">Password dimenticata?</a></p>
</section>
