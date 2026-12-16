<section class="card auth-card">
    <h1>Cancellazione dei dati</h1>
<?php if ($alreadySent): ?>
    <p class="notice" role="status"><?= $e($alreadySentText) ?></p>
<?php else: ?>
    <p>Invieremo al salone la richiesta di cancellare i tuoi dati (nome, email, telefono e prenotazioni). Il salone ti contatterà per conferma.</p>
    <p><strong>Confermi la richiesta?</strong></p>
    <form method="post" action="<?= $e($basePath) ?>/account/richiesta-cancellazione">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="conferma" value="1">
        <button type="submit" class="primary wide">Sì, invia la richiesta</button>
    </form>
<?php endif; ?>
    <p><a class="text-link" href="<?= $e($basePath) ?>/account">Torna alle mie prenotazioni</a></p>
</section>
