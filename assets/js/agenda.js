/* Agenda del giorno del titolare. Nessuna dipendenza; il DOM si costruisce solo con createElement/textContent. */
(function () {
    'use strict';

    var root = document.getElementById('agenda');
    if (!root) {
        return;
    }

    var ROW_PX = 44; // altezza di una riga da 15 minuti: anche il bersaglio al tocco
    var STEP = 15;
    var base = root.dataset.basePath || '';
    var csrf = root.dataset.csrf || '';
    var today = root.dataset.today;
    var services = JSON.parse(root.dataset.services || '[]');
    var state = { date: root.dataset.date, day: null };

    var grid = document.getElementById('agenda-grid');
    var title = document.getElementById('agenda-title');
    var dateInput = document.getElementById('agenda-date');
    var pageError = document.getElementById('agenda-error');

    // ---------- utilità ----------

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined && text !== null) {
            node.textContent = text;
        }
        return node;
    }

    function clear(node) {
        while (node.firstChild) {
            node.removeChild(node.firstChild);
        }
    }

    function toMinutes(hhmm) {
        var p = String(hhmm).split(':');
        return parseInt(p[0], 10) * 60 + parseInt(p[1], 10);
    }

    function toHHMM(min) {
        var h = Math.floor(min / 60);
        var m = min % 60;
        return (h < 10 ? '0' : '') + h + ':' + (m < 10 ? '0' : '') + m;
    }

    function shiftDate(ymd, days) {
        var p = ymd.split('-');
        var d = new Date(Date.UTC(+p[0], +p[1] - 1, +p[2] + days));
        return d.toISOString().slice(0, 10);
    }

    function longDate(ymd) {
        var p = ymd.split('-');
        var d = new Date(Date.UTC(+p[0], +p[1] - 1, +p[2]));
        return d.toLocaleDateString('it-IT', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' });
    }

    /** "2026-12-24 09:30" → "24/12/2026 09:30". */
    function fullDate(ymdhm) {
        var p = String(ymdhm).split(' ');
        var d = p[0].split('-');
        return d[2] + '/' + d[1] + '/' + d[0] + ' ' + p[1];
    }

    function show(node, text) {
        node.textContent = text || '';
        node.hidden = !text;
    }

    function api(method, path, body) {
        var opts = {
            method: method,
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        };
        if (method !== 'GET') {
            opts.headers['Content-Type'] = 'application/json';
            opts.headers['X-CSRF-Token'] = csrf;
            opts.body = JSON.stringify(body || {});
        }
        return fetch(base + path, opts).then(function (res) {
            if (res.status === 401) {
                window.location.href = base + '/admin/login';
                return new Promise(function () {});
            }
            if (res.status === 204) {
                return { status: 204, data: null };
            }
            return res.json().then(function (data) {
                return { status: res.status, data: data };
            }, function () {
                return { status: res.status, data: null };
            });
        });
    }

    function problem(res) {
        if (res.status === 403) {
            return 'Sessione scaduta: ricarica la pagina.';
        }
        if (res.status === 409 && res.data && res.data.error) {
            return res.data.error;
        }
        if (res.status === 404) {
            return 'Non trovato: forse è già stato modificato. Ricarica l\'agenda.';
        }
        return 'Qualcosa non ha funzionato. Riprova.';
    }

    function openDialog(d) {
        if (typeof d.showModal === 'function') {
            d.showModal();
        } else {
            d.setAttribute('open', '');
        }
    }

    function closeDialog(d) {
        if (typeof d.close === 'function') {
            d.close();
        } else {
            d.removeAttribute('open');
        }
    }

    // ---------- caricamento e disegno ----------

    function load(date) {
        state.date = date;
        dateInput.value = date;
        title.textContent = longDate(date);
        if (window.history && window.history.replaceState) {
            window.history.replaceState(null, '', base + '/admin?date=' + date);
        }
        show(pageError, '');
        return api('GET', '/admin/api/day?date=' + encodeURIComponent(date)).then(function (res) {
            if (res.status !== 200) {
                show(pageError, problem(res));
                return;
            }
            state.day = res.data;
            render();
        }, function () {
            show(pageError, 'Connessione assente. Riprova.');
        });
    }

    function render() {
        var day = state.day;
        var start = toMinutes(day.range.start);
        var end = toMinutes(day.range.end);
        var rows = Math.max(1, Math.ceil((end - start) / STEP));
        clear(grid);
        grid.style.gridTemplateColumns = '4rem repeat(' + Math.max(1, day.operators.length) + ', minmax(10rem, 1fr))';

        grid.appendChild(el('div', 'agenda-corner'));
        day.operators.forEach(function (op) {
            grid.appendChild(el('div', 'agenda-head', op.name));
        });

        var times = el('div', 'agenda-times');
        times.style.height = rows * ROW_PX + 'px';
        for (var i = 0; i < rows; i++) {
            var t = el('div', 'agenda-time' + ((start + i * STEP) % 60 === 0 ? ' hour' : ''), toHHMM(start + i * STEP));
            t.style.top = i * ROW_PX + 'px';
            times.appendChild(t);
        }
        grid.appendChild(times);

        if (day.operators.length === 0) {
            grid.appendChild(el('p', 'agenda-empty', 'Nessun operatore attivo.'));
            return;
        }

        day.operators.forEach(function (op) {
            var col = el('div', 'agenda-col');
            col.style.height = rows * ROW_PX + 'px';
            (op.breaks || []).forEach(function (br) {
                var node = breakNode(br, start, end);
                if (node) {
                    col.appendChild(node);
                }
            });
            for (var r = 0; r < rows; r++) {
                col.appendChild(slotButton(op, start + r * STEP, r));
            }
            day.blocks.forEach(function (b) {
                if (b.operatorId === null || b.operatorId === op.id) {
                    var node = blockNode(b, start, end);
                    if (node) {
                        col.appendChild(node);
                    }
                }
            });
            var mine = day.appointments.filter(function (a) { return a.operatorId === op.id; });
            layoutLanes(mine).forEach(function (item) {
                var node = appointmentNode(item.a, start);
                if (item.lanes > 1) {
                    node.style.left = 'calc(4px + (100% - 8px) * ' + item.lane + ' / ' + item.lanes + ')';
                    node.style.right = 'auto';
                    node.style.width = 'calc((100% - 8px) / ' + item.lanes + ' - 2px)';
                }
                col.appendChild(node);
            });
            grid.appendChild(col);
        });
    }

    /**
     * Appuntamenti sovrapposti (inseriti comunque dal titolare) affiancati invece che uno sopra l'altro:
     * ogni gruppo di sovrapposizioni si divide la larghezza della colonna in corsie.
     */
    function layoutLanes(list) {
        var sorted = list.slice().sort(function (x, y) {
            return toMinutes(x.start) - toMinutes(y.start) || toMinutes(y.end) - toMinutes(x.end);
        });
        var out = [];
        var group = [];
        var laneEnds = [];
        var groupEnd = -1;
        function flush() {
            group.forEach(function (item) {
                item.lanes = laneEnds.length;
                out.push(item);
            });
            group = [];
            laneEnds = [];
        }
        sorted.forEach(function (a) {
            var from = toMinutes(a.start);
            var to = Math.max(toMinutes(a.end), from + STEP); // stessa altezza minima del disegno
            if (from >= groupEnd) {
                flush();
            }
            var lane = 0;
            while (lane < laneEnds.length && laneEnds[lane] > from) {
                lane++;
            }
            laneEnds[lane] = to;
            group.push({ a: a, lane: lane });
            groupEnd = Math.max(groupEnd, to);
        });
        flush();
        return out;
    }

    function place(node, from, to, start) {
        node.style.top = ((from - start) / STEP) * ROW_PX + 'px';
        node.style.height = Math.max(ROW_PX, ((to - from) / STEP) * ROW_PX) + 'px';
    }

    /** Pausa tra due fasce di lavoro (es. pranzo): solo ombreggiatura, gli spazi restano cliccabili. */
    function breakNode(br, start, end) {
        var from = Math.max(toMinutes(br.start), start);
        var to = Math.min(toMinutes(br.end), end);
        if (to <= from) {
            return null;
        }
        var node = el('div', 'off-shift');
        node.setAttribute('aria-hidden', 'true');
        node.style.top = ((from - start) / STEP) * ROW_PX + 'px';
        node.style.height = ((to - from) / STEP) * ROW_PX + 'px';
        node.appendChild(el('span', 'label', 'Pausa'));
        return node;
    }

    function slotButton(op, minute, index) {
        var b = el('button', 'slot' + (minute % 60 === 0 ? ' hour' : ''));
        b.type = 'button';
        b.style.top = index * ROW_PX + 'px';
        b.setAttribute('aria-label', 'Nuovo appuntamento ' + op.name + ' alle ' + toHHMM(minute));
        b.addEventListener('click', function () {
            openAppointment(null, { operatorId: op.id, time: toHHMM(minute) });
        });
        return b;
    }

    function blockNode(b, start, end) {
        var from = Math.max(toMinutes(b.start), start);
        var to = Math.min(toMinutes(b.end), end);
        if (to <= from) {
            return null;
        }
        var node = el('button', 'block');
        node.type = 'button';
        place(node, from, to, start);
        node.appendChild(el('span', 'time', b.start + '–' + b.end));
        node.appendChild(el('span', 'label', b.reason || (b.operatorId === null ? 'Salone chiuso' : 'Bloccato')));
        node.addEventListener('click', function () {
            openBlock(b);
        });
        return node;
    }

    function appointmentNode(a, start) {
        var node = el('button', 'appt' + (a.source === 'web' ? ' web' : '') + (a.outsideShift ? ' outside' : ''));
        node.type = 'button';
        place(node, toMinutes(a.start), toMinutes(a.end), start);
        var head = el('span', 'time', a.start + '–' + a.end);
        if (a.source === 'web') {
            head.appendChild(el('span', 'badge', 'web'));
        }
        if (a.outsideShift) {
            head.appendChild(el('span', 'badge warn', 'fuori turno'));
        }
        node.appendChild(head);
        node.appendChild(el('span', 'name', a.customerName));
        node.appendChild(el('span', 'services', a.services.map(function (s) { return s.name; }).join(', ')));
        node.addEventListener('click', function () {
            openAppointment(a, null);
        });
        return node;
    }

    // ---------- scheda appuntamento ----------

    var dialog = document.getElementById('appointment-dialog');
    var form = document.getElementById('appointment-form');
    var f = {
        title: document.getElementById('appointment-title'),
        error: document.getElementById('appointment-error'),
        operator: document.getElementById('f-operator'),
        date: document.getElementById('f-date'),
        time: document.getElementById('f-time'),
        services: document.getElementById('f-services'),
        duration: document.getElementById('f-duration'),
        name: document.getElementById('f-name'),
        suggestions: document.getElementById('f-suggestions'),
        phone: document.getElementById('f-phone'),
        email: document.getElementById('f-email'),
        contactsLocked: document.getElementById('f-contacts-locked'),
        send: document.getElementById('f-send'),
        notes: document.getElementById('f-notes'),
        whatsapp: document.getElementById('f-whatsapp'),
        cancel: document.getElementById('f-cancel'),
        save: form.querySelector('button[type=submit]')
    };
    var editing = null;      // appuntamento in modifica, null = nuovo
    var selected = [];       // id dei servizi scelti
    var originalIds = [];    // servizi salvati dell'appuntamento in modifica
    var savedDuration = 0;   // durata salvata dell'appuntamento in modifica
    var durationDirty = false;
    var sendDirty = false;
    var searchTimer = null;

    function fillOperators(select, withSalon) {
        clear(select);
        if (withSalon) {
            var all = el('option', null, 'Tutto il salone');
            all.value = '';
            select.appendChild(all);
        }
        state.day.operators.forEach(function (op) {
            var o = el('option', null, op.name);
            o.value = String(op.id);
            select.appendChild(o);
        });
    }

    function serviceById(id) {
        for (var i = 0; i < services.length; i++) {
            if (services[i].id === id) {
                return services[i];
            }
        }
        return null;
    }

    function renderServices(extra) {
        clear(f.services);
        var list = services.slice();
        // Servizi dell'appuntamento non più a catalogo: restano visibili con il nome di allora.
        (extra || []).forEach(function (s) {
            if (s.id !== null && !serviceById(s.id)) {
                list.push({ id: s.id, name: s.name, durationMinutes: 0 });
            }
        });
        list.forEach(function (s) {
            var b = el('button', 'service', s.name);
            b.type = 'button';
            b.setAttribute('aria-pressed', selected.indexOf(s.id) >= 0 ? 'true' : 'false');
            b.addEventListener('click', function () {
                var i = selected.indexOf(s.id);
                if (i >= 0) {
                    selected.splice(i, 1);
                } else {
                    selected.push(s.id);
                }
                b.setAttribute('aria-pressed', i >= 0 ? 'false' : 'true');
                if (!durationDirty) {
                    // In modifica, con gli stessi servizi di prima, resta la durata salvata (come fa il server).
                    f.duration.value = String(editing && sameSet(selected, originalIds) ? savedDuration : sumDuration());
                }
            });
            f.services.appendChild(b);
        });
    }

    function sameSet(a, b) {
        if (a.length !== b.length) {
            return false;
        }
        var x = a.slice().sort();
        var y = b.slice().sort();
        for (var i = 0; i < x.length; i++) {
            if (x[i] !== y[i]) {
                return false;
            }
        }
        return true;
    }

    function contactsLocked() {
        return !!(editing && editing.contactsLocked);
    }

    function sumDuration() {
        return selected.reduce(function (sum, id) {
            var s = serviceById(id);
            return sum + (s ? s.durationMinutes : 0);
        }, 0);
    }

    function clearErrors() {
        show(f.error, '');
        form.querySelectorAll('[data-error-for]').forEach(function (p) {
            show(p, '');
        });
    }

    function openAppointment(a, preset) {
        editing = a;
        clearErrors();
        clearSuggestions();
        fillOperators(f.operator, false);
        durationDirty = false;
        sendDirty = false;
        f.title.textContent = a ? 'Modifica appuntamento' : 'Nuovo appuntamento';
        f.operator.value = String(a ? a.operatorId : preset.operatorId);
        f.date.value = state.date;
        f.time.value = a ? a.start : preset.time;
        selected = a ? a.services.map(function (s) { return s.id; }).filter(function (id) { return id !== null; }) : [];
        originalIds = selected.slice();
        savedDuration = a ? durationOf(a) : 0;
        renderServices(a ? a.services : []);
        f.duration.value = a ? String(savedDuration) : '';
        f.name.value = a ? a.customerName : '';
        f.phone.value = a && a.phone ? a.phone : '';
        f.email.value = a && a.email ? a.email : '';
        // U1: i contatti di una prenotazione online sono del cliente Google, qui solo in lettura.
        f.phone.readOnly = contactsLocked();
        f.email.readOnly = contactsLocked();
        show(f.contactsLocked, contactsLocked() ? 'Contatti del cliente online: non modificabili.' : '');
        f.send.checked = a ? (a.sendEmails && !!a.email) : false;
        f.notes.value = a && a.notes ? a.notes : '';
        form.querySelector('.edit-only').hidden = !a;
        f.whatsapp.hidden = !(a && a.whatsappUrl);
        if (a && a.whatsappUrl) {
            f.whatsapp.href = a.whatsappUrl;
        } else {
            f.whatsapp.removeAttribute('href');
        }
        openDialog(dialog);
    }

    /** Minuti tra inizio e fine (anche oltre la mezzanotte, con from/to completi). */
    function durationOf(a) {
        var d = toMinutes(a.end) - toMinutes(a.start);
        return d > 0 ? d : d + 1440;
    }

    function appointmentBody(force) {
        var body = {
            operatorId: parseInt(f.operator.value, 10),
            serviceIds: selected.slice(),
            date: f.date.value,
            time: f.time.value,
            customerName: f.name.value,
            phone: f.phone.value,
            email: f.email.value,
            sendEmails: f.send.checked,
            notes: f.notes.value,
            force: force
        };
        if (durationDirty && f.duration.value !== '') {
            body.durationMinutes = parseInt(f.duration.value, 10);
        }
        if (contactsLocked()) {
            // chiavi assenti = contatti invariati
            delete body.phone;
            delete body.email;
        }
        return body;
    }

    function saveAppointment(force) {
        clearErrors();
        f.save.disabled = true;
        var path = editing ? '/admin/api/appointments/' + editing.id : '/admin/api/appointments';
        api(editing ? 'PUT' : 'POST', path, appointmentBody(force)).then(function (res) {
            f.save.disabled = false;
            if (res.status === 200 || res.status === 201) {
                closeDialog(dialog);
                return load(f.date.value);
            }
            if (res.status === 409 && res.data && (res.data.conflicts || res.data.blocks)) {
                if (window.confirm(conflictMessage(res.data, f.date.value))) {
                    saveAppointment(true);
                }
                return;
            }
            if (res.status === 422 && res.data && res.data.errors) {
                showFieldErrors(res.data.errors);
                return;
            }
            show(f.error, problem(res));
        }, function () {
            f.save.disabled = false;
            show(f.error, 'Connessione assente. Riprova.');
        });
    }

    /**
     * Orario di un conflitto: solo le ore se sta dentro il giorno dell'appuntamento (fine a mezzanotte compresa),
     * altrimenti date e ore complete (ferie, notte).
     */
    function span(item, date) {
        var fromDay = item.from.slice(0, 10);
        var toDay = item.to.slice(0, 10);
        var sameDay = toDay === fromDay || (item.to.slice(11) === '00:00' && toDay === shiftDate(fromDay, 1));
        if (fromDay === date && sameDay) {
            return item.start + '–' + item.end;
        }
        return fullDate(item.from) + '–' + fullDate(item.to);
    }

    /** U2: blocchi e chiusure con il loro messaggio, sovrapposizioni con il loro; entrambi se ci sono entrambi. */
    function conflictMessage(data, date) {
        var parts = [];
        (data.blocks || []).forEach(function (b) {
            parts.push('Cade in una fascia bloccata (' + (b.reason || 'senza motivo') + ') ' + span(b, date) + '.');
        });
        var conflicts = data.conflicts || [];
        if (conflicts.length) {
            parts.push('Si sovrappone a ' + conflicts.map(function (c) {
                return c.customerName + ' ' + span(c, date);
            }).join(', ') + '.');
        }
        parts.push('Inserire comunque?');
        return parts.join(' ');
    }

    function showFieldErrors(errors) {
        var unplaced = [];
        Object.keys(errors).forEach(function (field) {
            var p = form.querySelector('[data-error-for="' + field + '"]');
            if (p) {
                show(p, errors[field]);
            } else {
                unplaced.push(errors[field]);
            }
        });
        show(f.error, unplaced.length ? unplaced.join(' ') : 'Controlla i campi evidenziati.');
    }

    form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        saveAppointment(false);
    });

    f.duration.addEventListener('input', function () {
        durationDirty = true;
    });

    f.email.addEventListener('input', function () {
        if (!sendDirty) {
            f.send.checked = f.email.value.trim() !== '';
        }
    });

    f.send.addEventListener('change', function () {
        sendDirty = true;
    });

    f.cancel.addEventListener('click', function () {
        if (!editing || !window.confirm('Annullare l\'appuntamento di ' + editing.customerName + '?')) {
            return;
        }
        api('DELETE', '/admin/api/appointments/' + editing.id).then(function (res) {
            if (res.status === 204) {
                closeDialog(dialog);
                return load(state.date);
            }
            show(f.error, problem(res));
        }, function () {
            show(f.error, 'Connessione assente. Riprova.');
        });
    });

    // Suggerimenti dai clienti già noti: un tocco compila nome, telefono ed email.
    function clearSuggestions() {
        clear(f.suggestions);
        f.suggestions.hidden = true;
    }

    f.name.addEventListener('input', function () {
        window.clearTimeout(searchTimer);
        var q = f.name.value.trim();
        if (q.length < 2) {
            clearSuggestions();
            return;
        }
        searchTimer = window.setTimeout(function () {
            api('GET', '/admin/api/customers?q=' + encodeURIComponent(q)).then(function (res) {
                clearSuggestions();
                if (res.status !== 200 || !res.data || f.name.value.trim() !== q) {
                    return;
                }
                res.data.customers.forEach(function (c) {
                    var b = el('button', 'suggestion');
                    b.type = 'button';
                    b.appendChild(el('strong', null, c.name));
                    var contact = [c.phone, c.email].filter(Boolean).join(' · ');
                    if (contact) {
                        b.appendChild(el('span', null, contact));
                    }
                    b.addEventListener('click', function () {
                        f.name.value = c.name;
                        if (!contactsLocked()) {
                            f.phone.value = c.phone || '';
                            f.email.value = c.email || '';
                            if (!sendDirty) {
                                f.send.checked = !!c.email;
                            }
                        }
                        clearSuggestions();
                    });
                    f.suggestions.appendChild(b);
                });
                f.suggestions.hidden = res.data.customers.length === 0;
            }, function () {});
        }, 250);
    });

    // ---------- scheda blocco ----------

    var blockDialog = document.getElementById('block-dialog');
    var blockForm = document.getElementById('block-form');
    var bf = {
        title: document.getElementById('block-title'),
        error: document.getElementById('block-error'),
        operator: document.getElementById('b-operator'),
        date: document.getElementById('b-date'),
        start: document.getElementById('b-start'),
        end: document.getElementById('b-end'),
        reason: document.getElementById('b-reason'),
        save: document.getElementById('b-save'),
        remove: document.getElementById('b-delete'),
        times: document.getElementById('b-times'),
        note: document.getElementById('b-note'),
        midnight: document.getElementById('b-midnight')
    };
    var blockOpen = null; // blocco esistente mostrato, null = nuovo

    function openBlock(b) {
        blockOpen = b;
        show(bf.error, '');
        fillOperators(bf.operator, true);
        var multi = !!(b && b.multiDay);
        // Chiusura su più giorni (ferie): solo consultazione, toglierla qui riaprirebbe tutto il periodo.
        bf.title.textContent = multi
            ? 'Chiusura dal ' + fullDate(b.from) + ' al ' + fullDate(b.to)
            : (b ? 'Fascia bloccata' : 'Blocca fascia');
        bf.times.hidden = multi;
        show(bf.note, multi ? 'Si modifica da Impostazioni › Chiusure.' : '');
        bf.operator.value = b && b.operatorId !== null ? String(b.operatorId) : '';
        bf.date.value = state.date;
        bf.start.value = b ? b.start : '';
        bf.end.value = b ? (b.end === '24:00' ? '00:00' : b.end) : '';
        bf.reason.value = b && b.reason ? b.reason : '';
        [bf.operator, bf.date, bf.start, bf.end, bf.reason].forEach(function (input) {
            input.disabled = !!b;
        });
        bf.save.hidden = !!b;
        bf.midnight.hidden = !!b;
        bf.remove.hidden = !b || multi;
        openDialog(blockDialog);
    }

    blockForm.addEventListener('submit', function (ev) {
        ev.preventDefault();
        if (blockOpen) {
            return;
        }
        show(bf.error, '');
        bf.save.disabled = true;
        api('POST', '/admin/api/blocks', {
            operatorId: bf.operator.value === '' ? null : parseInt(bf.operator.value, 10),
            date: bf.date.value,
            start: bf.start.value,
            // 00:00 come fine = fino a mezzanotte
            end: bf.end.value === '00:00' ? '24:00' : bf.end.value,
            reason: bf.reason.value
        }).then(function (res) {
            bf.save.disabled = false;
            if (res.status === 201) {
                closeDialog(blockDialog);
                return load(bf.date.value);
            }
            if (res.status === 422 && res.data && res.data.errors) {
                show(bf.error, Object.keys(res.data.errors).map(function (k) { return res.data.errors[k]; }).join(' '));
                return;
            }
            show(bf.error, problem(res));
        }, function () {
            bf.save.disabled = false;
            show(bf.error, 'Connessione assente. Riprova.');
        });
    });

    bf.remove.addEventListener('click', function () {
        if (!blockOpen || !window.confirm('Rimuovere il blocco?')) {
            return;
        }
        api('DELETE', '/admin/api/blocks/' + blockOpen.id).then(function (res) {
            if (res.status === 204) {
                closeDialog(blockDialog);
                return load(state.date);
            }
            show(bf.error, problem(res));
        }, function () {
            show(bf.error, 'Connessione assente. Riprova.');
        });
    });

    // ---------- barra in alto ----------

    document.querySelectorAll('.agenda-dialog [data-action="close"]').forEach(function (b) {
        b.addEventListener('click', function () {
            closeDialog(b.closest('dialog'));
        });
    });

    root.querySelector('[data-action="prev"]').addEventListener('click', function () {
        load(shiftDate(state.date, -1));
    });
    root.querySelector('[data-action="next"]').addEventListener('click', function () {
        load(shiftDate(state.date, 1));
    });
    root.querySelector('[data-action="today"]').addEventListener('click', function () {
        load(today);
    });
    root.querySelector('[data-action="block"]').addEventListener('click', function () {
        if (state.day) {
            openBlock(null);
        }
    });
    dateInput.addEventListener('change', function () {
        if (/^\d{4}-\d{2}-\d{2}$/.test(dateInput.value)) {
            load(dateInput.value);
        }
    });

    load(state.date);
}());
