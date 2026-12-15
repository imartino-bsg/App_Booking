<section class="card booking-card">
    <h1>Il tuo numero di telefono</h1>
    <p>Ci serve per avvisarti in caso di imprevisti con il tuo appuntamento.</p>
    <?php foreach ($errors as $error): ?><p class="error" role="alert"><?= $e($error) ?></p><?php endforeach; ?>
    <form method="post" action="<?= $e($basePath) ?>/prenota/telefono">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <label>Telefono
            <input type="tel" name="phone" value="<?= $e($phone) ?>" autocomplete="tel" inputmode="tel" required autofocus>
        </label>
        <label class="check">
            <input type="checkbox" name="privacy" value="1" required>
            <span>Ho letto e accetto l'<a href="<?= $e($basePath) ?>/privacy" target="_blank" rel="noopener">informativa privacy</a></span>
        </label>
        <button type="submit" class="primary wide">Continua</button>
    </form>
</section>
