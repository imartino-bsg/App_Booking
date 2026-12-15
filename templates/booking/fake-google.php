<section class="card auth-card">
    <h1>Accesso con Google (solo sviluppo)</h1>
    <p class="subtitle">Simulazione: nessun dato viene inviato a Google.</p>
    <form method="get" action="<?= $e($basePath) ?>/auth/google/callback">
        <input type="hidden" name="fake" value="1">
        <input type="hidden" name="state" value="<?= $e($state) ?>">
        <label>Email
            <input type="email" name="email" autocomplete="off" required autofocus>
        </label>
        <label>Nome
            <input type="text" name="name" autocomplete="off" required>
        </label>
        <button type="submit" class="primary">Continua</button>
    </form>
</section>
