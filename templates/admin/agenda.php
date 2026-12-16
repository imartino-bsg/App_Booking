<section class="agenda" id="agenda"
    data-base-path="<?= $e($basePath) ?>"
    data-csrf="<?= $e($csrf) ?>"
    data-date="<?= $e($date) ?>"
    data-today="<?= $e($today) ?>"
    data-services="<?= $e($servicesJson) ?>">
    <div class="agenda-toolbar">
        <button type="button" class="tool" data-action="prev" aria-label="Giorno precedente">◀</button>
        <button type="button" class="tool" data-action="today">Oggi</button>
        <button type="button" class="tool" data-action="next" aria-label="Giorno successivo">▶</button>
        <label class="agenda-date">
            <span class="sr-only">Data</span>
            <input type="date" id="agenda-date" value="<?= $e($date) ?>">
        </label>
        <strong class="agenda-title" id="agenda-title"></strong>
        <button type="button" class="tool primary" data-action="block">Blocca fascia</button>
    </div>
    <p class="error" id="agenda-error" role="alert" hidden></p>
    <div class="agenda-scroll">
        <div class="agenda-grid" id="agenda-grid" aria-live="polite"></div>
    </div>
    <noscript><p class="error">Per usare l'agenda serve JavaScript attivo nel browser.</p></noscript>
</section>

<dialog class="agenda-dialog" id="appointment-dialog">
    <form method="dialog" id="appointment-form" novalidate>
        <h2 id="appointment-title">Nuovo appuntamento</h2>
        <p class="error" id="appointment-error" role="alert" hidden></p>
        <div class="row">
            <label>Operatore
                <select name="operatorId" id="f-operator"></select>
            </label>
            <label>Data
                <input type="date" name="date" id="f-date" required>
            </label>
            <label>Ora
                <input type="time" name="time" id="f-time" step="300" required>
            </label>
        </div>
        <fieldset class="services">
            <legend>Servizi</legend>
            <div class="service-buttons" id="f-services"></div>
            <p class="field-error" data-error-for="serviceIds" hidden></p>
        </fieldset>
        <label>Durata (minuti)
            <input type="number" name="durationMinutes" id="f-duration" min="5" max="600" step="5" inputmode="numeric">
        </label>
        <p class="field-error" data-error-for="durationMinutes" hidden></p>
        <label>Nome cliente
            <input type="text" name="customerName" id="f-name" autocomplete="off" maxlength="120" required>
        </label>
        <p class="field-error" data-error-for="customerName" hidden></p>
        <div class="suggestions" id="f-suggestions" hidden></div>
        <div class="row">
            <label>Telefono
                <input type="tel" name="phone" id="f-phone" autocomplete="off" inputmode="tel">
            </label>
            <label>Email
                <input type="email" name="email" id="f-email" autocomplete="off">
            </label>
        </div>
        <p class="muted" id="f-contacts-locked" role="status" hidden></p>
        <p class="field-error" data-error-for="phone" hidden></p>
        <p class="field-error" data-error-for="email" hidden></p>
        <label class="check">
            <input type="checkbox" name="sendEmails" id="f-send"> Invia email al cliente
        </label>
        <label>Note
            <textarea name="notes" id="f-notes" rows="2" maxlength="2000"></textarea>
        </label>
        <div class="dialog-actions">
            <button type="submit" class="primary" value="save">Salva</button>
            <button type="button" class="secondary" data-action="close">Chiudi</button>
        </div>
        <div class="dialog-actions edit-only">
            <a class="button whatsapp" id="f-whatsapp" target="_blank" rel="noopener" hidden>Invia promemoria WhatsApp</a>
            <button type="button" class="danger" id="f-cancel">Annulla appuntamento</button>
        </div>
    </form>
</dialog>

<dialog class="agenda-dialog" id="block-dialog">
    <form method="dialog" id="block-form" novalidate>
        <h2 id="block-title">Blocca fascia</h2>
        <p class="error" id="block-error" role="alert" hidden></p>
        <label>Chi
            <select name="operatorId" id="b-operator"></select>
        </label>
        <p class="notice" id="b-note" role="status" hidden></p>
        <div class="row" id="b-times">
            <label>Data
                <input type="date" name="date" id="b-date" required>
            </label>
            <label>Dalle
                <input type="time" name="start" id="b-start" step="300" required>
            </label>
            <label>Alle
                <input type="time" name="end" id="b-end" step="300" required>
            </label>
        </div>
        <p class="muted" id="b-midnight">Per bloccare fino a fine giornata indica 00:00 come fine.</p>
        <label>Motivo
            <input type="text" name="reason" id="b-reason" maxlength="160">
        </label>
        <div class="dialog-actions">
            <button type="submit" class="primary" id="b-save" value="save">Salva</button>
            <button type="button" class="danger" id="b-delete" hidden>Rimuovi blocco</button>
            <button type="button" class="secondary" data-action="close">Chiudi</button>
        </div>
    </form>
</dialog>

<script src="<?= $e($basePath) ?>/assets/js/agenda.js" defer></script>
