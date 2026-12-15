<section class="booking" id="booking"
    data-base="<?= $e($basePath) ?>"
    data-today="<?= $e($today) ?>"
    data-max-days="<?= (int) $maxDays ?>"
    data-logged-in="<?= $loggedIn ? '1' : '0' ?>"
<?php if ($restore !== null): ?>
    data-restore="<?= $e(json_encode($restore, JSON_THROW_ON_ERROR)) ?>"
<?php endif; ?>
>
    <h1>Prenota un appuntamento</h1>
    <?php if (!empty($flash)): ?><p class="error" role="alert"><?= $e($flash) ?></p><?php endif; ?>
    <noscript><p class="error">Per prenotare online attiva JavaScript nel browser.</p></noscript>
    <p class="error" role="alert" data-error hidden></p>

    <form method="post" action="<?= $e($basePath) ?>/prenota/seleziona" data-form>
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div data-hidden-fields></div>

        <div class="booking-step" data-step="1">
            <h2>1. Scegli i servizi</h2>
            <div data-services><p class="muted">Caricamento…</p></div>
        </div>

        <div class="booking-step" data-step="2" hidden>
            <h2>2. Con chi?</h2>
            <div class="choice-list" data-operators></div>
        </div>

        <div class="booking-step" data-step="3" hidden>
            <h2>3. Scegli giorno e ora</h2>
            <div class="day-strip">
                <button type="button" class="arrow" data-prev aria-label="Giorni precedenti">&lsaquo;</button>
                <div class="days" data-days></div>
                <button type="button" class="arrow" data-next aria-label="Giorni successivi">&rsaquo;</button>
            </div>
            <div class="slots" data-slots aria-live="polite"></div>
        </div>

        <div class="booking-bar">
            <button type="button" class="secondary" data-back hidden>Indietro</button>
            <p class="booking-total" data-total aria-live="polite">Nessun servizio scelto</p>
            <button type="button" class="primary" data-next-step disabled>Avanti</button>
            <button type="submit" class="primary" data-submit hidden disabled><?= $loggedIn ? 'Conferma' : 'Continua con Google' ?></button>
        </div>
    </form>
</section>
<script src="<?= $e($basePath) ?>/assets/js/booking.js" defer></script>
