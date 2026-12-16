<section class="card booking-card">
    <h1>Conferma la prenotazione</h1>
    <?php include __DIR__ . '/_summary.php'; ?>
    <form method="post" action="<?= $e($basePath) ?>/prenota/conferma">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <button type="submit" class="primary wide">Prenota</button>
    </form>
    <p><a class="text-link" href="<?= $e($basePath) ?>/prenota">Cambia scelta</a></p>
</section>
