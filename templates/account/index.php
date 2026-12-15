<section class="card booking-card">
    <h1>Le mie prenotazioni</h1>
    <p>Ciao <?= $e($customerName) ?>.</p>
    <?php if (!empty($outcome)): ?><p class="<?= $outcome['type'] === 'ok' ? 'notice' : 'error' ?>" role="<?= $outcome['type'] === 'ok' ? 'status' : 'alert' ?>"><?= $e($outcome['text']) ?></p><?php endif; ?>
    <?php if ($rows === []): ?>
        <p>Non hai prenotazioni future.</p>
        <p><a class="button primary" href="<?= $e($basePath) ?>/prenota">Prenota un appuntamento</a></p>
    <?php endif; ?>
    <?php foreach ($rows as $row): ?>
        <article class="appointment">
            <h2><?= $e($row['date']) ?>, ore <?= $e($row['time']) ?></h2>
            <p><?= $e(implode(', ', $row['services'])) ?></p>
            <p><a href="<?= $e($basePath) ?>/account/appuntamenti/<?= (int) $row['id'] ?>.ics">Aggiungi al calendario</a></p>
            <?php if ($row['canCancel']): ?>
                <form method="post" action="<?= $e($basePath) ?>/account/appuntamenti/<?= (int) $row['id'] ?>/disdici">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <button type="submit" class="button">Disdici</button>
                </form>
            <?php elseif ($salonPhone !== ''): ?>
                <p>Per disdire chiama il <a href="tel:<?= $e($salonPhoneHref) ?>"><?= $e($salonPhone) ?></a></p>
            <?php else: ?>
                <p>Per disdire chiama il salone.</p>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    <hr>
    <form method="post" action="<?= $e($basePath) ?>/auth/logout">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <button type="submit" class="button">Esci</button>
    </form>
    <form method="post" action="<?= $e($basePath) ?>/account/richiesta-cancellazione">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <button type="submit" class="button link">Chiedi la cancellazione dei tuoi dati</button>
    </form>
    <p><a href="<?= $e($basePath) ?>/privacy">Informativa privacy</a></p>
</section>
