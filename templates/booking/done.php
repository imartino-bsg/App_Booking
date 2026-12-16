<section class="card booking-card">
    <h1>Prenotazione confermata</h1>
    <p>Ti abbiamo inviato i dettagli per email.</p>
    <?php include __DIR__ . '/_summary.php'; ?>
    <p><a class="button primary wide" href="<?= $e($icsUrl) ?>">Aggiungi al calendario</a></p>
    <p><a class="text-link" href="<?= $e($basePath) ?>/account">Le mie prenotazioni</a></p>
</section>
