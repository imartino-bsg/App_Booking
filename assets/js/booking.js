/* Percorso di prenotazione: servizi → operatore → giorno e ora, nella stessa pagina. Nessuna dipendenza. */
(function () {
    'use strict';

    var root = document.getElementById('booking');
    if (!root) {
        return;
    }

    var STRIP = 14;
    var DAY_NAMES = ['dom', 'lun', 'mar', 'mer', 'gio', 'ven', 'sab'];
    var MONTHS = ['gen', 'feb', 'mar', 'apr', 'mag', 'giu', 'lug', 'ago', 'set', 'ott', 'nov', 'dic'];

    var base = root.getAttribute('data-base') || '';
    var today = root.getAttribute('data-today');
    var maxDays = parseInt(root.getAttribute('data-max-days'), 10) || 60;
    var restore = parseRestore(root.getAttribute('data-restore'));

    var el = {
        form: root.querySelector('[data-form]'),
        hidden: root.querySelector('[data-hidden-fields]'),
        error: root.querySelector('[data-error]'),
        services: root.querySelector('[data-services]'),
        operators: root.querySelector('[data-operators]'),
        days: root.querySelector('[data-days]'),
        slots: root.querySelector('[data-slots]'),
        prev: root.querySelector('[data-prev]'),
        next: root.querySelector('[data-next]'),
        back: root.querySelector('[data-back]'),
        total: root.querySelector('[data-total]'),
        nextStep: root.querySelector('[data-next-step]'),
        submit: root.querySelector('[data-submit]'),
        steps: root.querySelectorAll('[data-step]')
    };

    var catalog = { services: [], operators: [] };
    var state = { step: 1, services: [], operator: 'any', offset: 0, date: null, time: null };
    var daysRequest = 0;
    var slotsRequest = 0;

    function parseRestore(raw) {
        if (!raw) {
            return null;
        }
        try {
            return JSON.parse(raw);
        } catch (e) {
            return null;
        }
    }

    /* ---------- date senza fusi orari: solo calendario ---------- */

    function parseDate(iso) {
        var p = iso.split('-');
        return new Date(Date.UTC(+p[0], +p[1] - 1, +p[2]));
    }

    function addDays(iso, n) {
        var d = parseDate(iso);
        d.setUTCDate(d.getUTCDate() + n);
        return d.toISOString().slice(0, 10);
    }

    /* ---------- utilità ---------- */

    function node(tag, className, text) {
        var n = document.createElement(tag);
        if (className) {
            n.className = className;
        }
        if (text !== undefined && text !== null) {
            n.textContent = text;
        }
        return n;
    }

    function getJson(path, params) {
        var query = Object.keys(params).map(function (k) {
            return encodeURIComponent(k) + '=' + encodeURIComponent(params[k]);
        }).join('&');
        return fetch(base + path + (query ? '?' + query : ''), {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin'
        }).then(function (r) {
            if (!r.ok) {
                throw new Error('HTTP ' + r.status);
            }
            return r.json();
        });
    }

    function showError(message) {
        el.error.textContent = message;
        el.error.hidden = !message;
    }

    function failed() {
        showError('Impossibile caricare i dati. Controlla la connessione e riprova.');
    }

    function serviceById(id) {
        for (var i = 0; i < catalog.services.length; i++) {
            if (catalog.services[i].id === id) {
                return catalog.services[i];
            }
        }
        return null;
    }

    function duration(minutes) {
        var h = Math.floor(minutes / 60);
        var m = minutes % 60;
        if (h === 0) {
            return m + ' min';
        }
        return m === 0 ? h + ' h' : h + ' h ' + m + ' min';
    }

    /* Come BookingController::euro (PHP): "43" o "43,50", migliaia con il punto solo se ci sono decimali. */
    function euro(cents) {
        if (cents % 100 === 0) {
            return String(cents / 100);
        }
        var whole = String(Math.floor(cents / 100)).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        var rest = cents % 100;
        return whole + ',' + (rest < 10 ? '0' : '') + rest;
    }

    function capableOperators() {
        return catalog.operators.filter(function (op) {
            return state.services.every(function (id) {
                return op.serviceIds.indexOf(id) !== -1;
            });
        });
    }

    function selectionParams() {
        return { services: state.services.join(','), operator: String(state.operator) };
    }

    /* ---------- barra in basso ---------- */

    function updateBar() {
        if (state.services.length === 0) {
            el.total.textContent = 'Nessun servizio scelto';
        } else {
            var minutes = 0;
            var price = 0;
            var hasPrice = false;
            state.services.forEach(function (id) {
                var s = serviceById(id);
                if (s) {
                    minutes += s.durationMinutes;
                    if (s.priceFromCents !== null) {
                        price += s.priceFromCents;
                        hasPrice = true;
                    }
                }
            });
            el.total.textContent = duration(minutes) + (hasPrice ? ' · da ' + euro(price) + ' €' : '');
        }

        el.back.hidden = state.step === 1;
        el.nextStep.hidden = state.step === 3;
        el.submit.hidden = state.step !== 3;
        el.nextStep.disabled = (state.step === 1 && state.services.length === 0)
            || (state.step === 2 && capableOperators().length === 0);
        el.submit.disabled = !(state.date && state.time);
    }

    function goTo(step, scroll) {
        state.step = step;
        Array.prototype.forEach.call(el.steps, function (s) {
            s.hidden = s.getAttribute('data-step') !== String(step);
        });
        showError('');
        if (step === 2) {
            renderOperators();
        } else if (step === 3) {
            state.date = null;
            state.time = null;
            el.slots.textContent = '';
            loadDays();
        }
        updateBar();
        if (scroll !== false) {
            root.scrollIntoView({ block: 'start' });
        }
    }

    /* ---------- passo 1: servizi ---------- */

    function renderServices() {
        el.services.textContent = '';
        if (catalog.services.length === 0) {
            el.services.appendChild(node('p', 'muted', 'Al momento non ci sono servizi prenotabili online.'));
            return;
        }
        var groups = {};
        var order = [];
        catalog.services.forEach(function (s) {
            if (!groups[s.category]) {
                groups[s.category] = [];
                order.push(s.category);
            }
            groups[s.category].push(s);
        });
        order.forEach(function (category) {
            var fieldset = node('fieldset', 'choice-list');
            fieldset.appendChild(node('legend', null, category));
            groups[category].forEach(function (s) {
                var label = node('label', 'choice');
                var input = node('input');
                input.type = 'checkbox';
                input.value = String(s.id);
                input.checked = state.services.indexOf(s.id) !== -1;
                input.addEventListener('change', function () {
                    toggleService(s.id, input.checked);
                });
                var text = node('span', 'choice-text');
                text.appendChild(node('span', 'choice-name', s.name));
                var meta = duration(s.durationMinutes) + (s.priceFromCents !== null ? ' · da ' + euro(s.priceFromCents) + ' €' : '');
                text.appendChild(node('span', 'choice-meta', meta));
                label.appendChild(input);
                label.appendChild(text);
                fieldset.appendChild(label);
            });
            el.services.appendChild(fieldset);
        });
    }

    function toggleService(id, on) {
        var i = state.services.indexOf(id);
        if (on && i === -1) {
            state.services.push(id);
        } else if (!on && i !== -1) {
            state.services.splice(i, 1);
        }
        updateBar();
    }

    /* ---------- passo 2: operatore ---------- */

    function renderOperators() {
        var capable = capableOperators();
        var ids = capable.map(function (op) { return op.id; });
        if (state.operator !== 'any' && ids.indexOf(state.operator) === -1) {
            state.operator = 'any';
        }
        el.operators.textContent = '';
        if (capable.length === 0) {
            el.operators.appendChild(node('p', 'muted', 'Nessuno può eseguire insieme tutti i servizi scelti: togline qualcuno.'));
            return;
        }
        el.operators.appendChild(operatorChoice('any', 'Nessuna preferenza', null));
        capable.forEach(function (op) {
            el.operators.appendChild(operatorChoice(op.id, op.name, op.photo));
        });
    }

    function operatorChoice(value, name, photo) {
        var label = node('label', 'choice');
        var input = node('input');
        input.type = 'radio';
        input.name = 'operator-choice';
        input.value = String(value);
        input.checked = state.operator === value;
        input.addEventListener('change', function () {
            if (input.checked) {
                state.operator = value;
            }
        });
        label.appendChild(input);
        if (photo) {
            var img = node('img', 'avatar');
            img.src = photo;
            img.alt = '';
            img.width = 40;
            img.height = 40;
            label.appendChild(img);
        }
        label.appendChild(node('span', 'choice-name', name));
        return label;
    }

    /* ---------- passo 3: giorni e orari ---------- */

    function stripLength() {
        return Math.max(1, Math.min(STRIP, maxDays + 1 - state.offset));
    }

    function loadDays() {
        var id = ++daysRequest;
        var from = addDays(today, state.offset);
        el.prev.disabled = state.offset === 0;
        el.next.disabled = state.offset + STRIP > maxDays;
        el.days.textContent = '';
        el.days.appendChild(node('p', 'muted', 'Caricamento…'));
        var params = selectionParams();
        params.from = from;
        params.days = String(stripLength());
        getJson('/api/days', params).then(function (data) {
            if (id !== daysRequest) {
                return;
            }
            renderDays(data.days);
        }).catch(function () {
            if (id === daysRequest) {
                el.days.textContent = '';
                failed();
            }
        });
    }

    function renderDays(days) {
        el.days.textContent = '';
        var first = null;
        days.forEach(function (d) {
            var date = parseDate(d.date);
            var b = node('button', 'day');
            b.type = 'button';
            b.disabled = !d.available;
            b.setAttribute('data-date', d.date);
            b.setAttribute('aria-pressed', d.date === state.date ? 'true' : 'false');
            b.appendChild(node('span', 'day-name', DAY_NAMES[date.getUTCDay()]));
            b.appendChild(node('span', 'day-number', String(date.getUTCDate())));
            b.appendChild(node('span', 'day-month', MONTHS[date.getUTCMonth()]));
            b.addEventListener('click', function () {
                selectDate(d.date);
            });
            el.days.appendChild(b);
            if (d.available && first === null) {
                first = d.date;
            }
        });
        // A ogni striscia si parte dal primo giorno libero.
        if (first === null) {
            state.date = null;
            state.time = null;
            updateBar();
            el.slots.textContent = '';
            el.slots.appendChild(node('p', 'muted', 'Nessun giorno libero in questo periodo: prova i giorni successivi.'));
        } else {
            selectDate(first);
        }
    }

    function selectDate(date) {
        state.date = date;
        state.time = null;
        Array.prototype.forEach.call(el.days.querySelectorAll('.day'), function (b) {
            b.setAttribute('aria-pressed', b.getAttribute('data-date') === date ? 'true' : 'false');
        });
        updateBar();
        loadSlots();
    }

    function loadSlots() {
        var id = ++slotsRequest;
        el.slots.textContent = '';
        el.slots.appendChild(node('p', 'muted', 'Caricamento…'));
        var params = selectionParams();
        params.date = state.date;
        getJson('/api/slots', params).then(function (data) {
            if (id !== slotsRequest) {
                return;
            }
            renderSlots(data.slots);
        }).catch(function () {
            if (id === slotsRequest) {
                el.slots.textContent = '';
                failed();
            }
        });
    }

    function renderSlots(slots) {
        el.slots.textContent = '';
        if (slots.length === 0) {
            el.slots.appendChild(node('p', 'muted', 'Nessun orario disponibile in questo giorno.'));
            return;
        }
        slots.forEach(function (s) {
            var b = node('button', 'slot', s.start);
            b.type = 'button';
            b.setAttribute('aria-pressed', 'false');
            b.setAttribute('aria-label', 'Dalle ' + s.start + ' alle ' + s.end);
            b.addEventListener('click', function () {
                state.time = s.start;
                Array.prototype.forEach.call(el.slots.querySelectorAll('.slot'), function (x) {
                    x.setAttribute('aria-pressed', x === b ? 'true' : 'false');
                });
                updateBar();
            });
            el.slots.appendChild(b);
        });
    }

    /* ---------- invio ---------- */

    function hidden(name, value) {
        var input = node('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        el.hidden.appendChild(input);
    }

    el.form.addEventListener('submit', function (ev) {
        if (!(state.date && state.time) || state.services.length === 0) {
            ev.preventDefault();
            return;
        }
        el.hidden.textContent = '';
        state.services.forEach(function (id) {
            hidden('services[]', String(id));
        });
        hidden('operator', String(state.operator));
        hidden('date', state.date);
        hidden('time', state.time);
        el.submit.disabled = true; // niente doppio invio
    });

    el.nextStep.addEventListener('click', function () {
        if (state.step === 1 && state.services.length > 0) {
            goTo(2);
        } else if (state.step === 2 && capableOperators().length > 0) {
            goTo(3);
        }
    });

    el.back.addEventListener('click', function () {
        if (state.step > 1) {
            goTo(state.step - 1);
        }
    });

    el.prev.addEventListener('click', function () {
        state.offset = Math.max(0, state.offset - STRIP);
        loadDays();
    });

    el.next.addEventListener('click', function () {
        if (state.offset + STRIP <= maxDays) {
            state.offset += STRIP;
            loadDays();
        }
    });

    /* ---------- avvio ---------- */

    function applyRestore() {
        if (!restore || !Array.isArray(restore.serviceIds)) {
            return false;
        }
        state.services = restore.serviceIds.filter(function (id) {
            return serviceById(id) !== null;
        });
        if (state.services.length === 0) {
            return false;
        }
        var capable = capableOperators().map(function (op) { return op.id; });
        if (capable.length === 0) {
            return false;
        }
        state.operator = restore.operatorId !== null && capable.indexOf(restore.operatorId) !== -1 ? restore.operatorId : 'any';
        return true;
    }

    getJson('/api/catalog', {}).then(function (data) {
        catalog = data;
        var restored = applyRestore();
        renderServices();
        goTo(restored ? 3 : 1, false);
    }).catch(function () {
        el.services.textContent = '';
        failed();
    });
})();
