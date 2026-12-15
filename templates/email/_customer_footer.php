<p>
<strong><?= $e($salonName) ?></strong><br>
<?php if ($address !== '') : ?>Indirizzo: <?= $e($address) ?><br><?php endif; ?>
<?php if ($salonPhone !== '') : ?>Telefono: <?= $e($salonPhone) ?><br><?php endif; ?>
</p>
<p>Gestisci i tuoi appuntamenti: <a href="<?= $e($accountUrl) ?>"><?= $e($accountUrl) ?></a></p>
