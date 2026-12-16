// Prova end-to-end dell'intero prodotto (sviluppo). Richiede: config di sviluppo (bin/dev-config.php),
// dati di esempio (bin/dev-seed.php) e il server avviato a parte su 127.0.0.1:8080.
// Uso: node tests/e2e/smoke.mjs   — esce con codice diverso da 0 al primo passo fallito.
import { createRequire } from 'module';
import { mkdirSync, readdirSync, readFileSync, statSync } from 'fs';
import { dirname, join } from 'path';
import { fileURLToPath } from 'url';

const require = createRequire(import.meta.url);
const { chromium, devices } = require('playwright');

const BASE = process.env.SMOKE_BASE_URL || 'http://127.0.0.1:8080';
const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const SHOTS = join(ROOT, 'tests', 'e2e', 'screenshots');
const MAIL_DIR = join(ROOT, 'data', 'mail');
const SUBJECT = 'Prenotazione confermata – Salone Giulia';
const TIMEOUT = 15000;
const LOCALE = { locale: 'it-IT', timezoneId: 'Europe/Rome' };

mkdirSync(SHOTS, { recursive: true });
const startedAt = Date.now();

function check(condition, message) {
    if (!condition) {
        throw new Error(message);
    }
}

async function step(name, fn) {
    try {
        const result = await fn();
        console.log(`OK   ${name}`);
        return result;
    } catch (e) {
        console.error(`FAIL ${name}\n     ${firstLine(e)}`);
        if (e && typeof e === 'object') {
            e.reported = true;
        }
        throw e;
    }
}

function firstLine(e) {
    return e && e.message ? e.message.split('\n')[0] : String(e);
}

/** Passo 1: un cliente prenota dal telefono, con login Google finto. */
async function customerBooks(browser) {
    const context = await browser.newContext({ ...devices['iPhone 13'], ...LOCALE });
    context.setDefaultTimeout(TIMEOUT);
    const page = await context.newPage();
    try {
        await page.goto(BASE + '/');
        await page.getByRole('link', { name: 'Prenota ora' }).click();
        await page.waitForURL(/\/prenota/);

        await page.getByLabel(/Taglio donna/).check();
        await page.getByLabel(/Piega/).check();
        await page.getByRole('button', { name: 'Avanti' }).click();

        await page.getByLabel('Nessuna preferenza').check();
        await page.getByRole('button', { name: 'Avanti' }).click();

        // Primo giorno disponibile della striscia: il widget lo seleziona da solo, lo clicchiamo comunque.
        const day = page.locator('[data-days] button.day:not([disabled])').first();
        await day.waitFor();
        const date = await day.getAttribute('data-date');
        await day.click();
        const slot = page.locator('[data-slots] button.slot').first();
        await slot.waitFor();
        const time = (await slot.textContent()).trim();
        await slot.click();

        await page.getByRole('button', { name: 'Continua con Google' }).click();

        // Login Google finto (solo sviluppo).
        await page.getByLabel('Email').fill('anna@example.test');
        await page.getByLabel('Nome').fill('Anna Bianchi');
        await page.getByRole('button', { name: 'Continua' }).click();

        // Telefono e privacy, poi conferma.
        await page.waitForURL(/\/prenota\/telefono/);
        await page.getByLabel('Telefono').fill('333 123 4567');
        await page.getByRole('checkbox').check();
        await page.getByRole('button', { name: 'Continua' }).click();
        await page.waitForURL(/\/prenota\/conferma/);
        await page.getByRole('button', { name: 'Prenota', exact: true }).click();

        await page.waitForURL(/\/prenota\/fatto\//);
        const body = await page.textContent('body');
        check(body.includes('Prenotazione confermata'), 'la pagina finale non contiene "Prenotazione confermata"');
        await page.screenshot({ path: join(SHOTS, 'prenotazione.png'), fullPage: true });

        return { date, time };
    } finally {
        await context.close();
    }
}

/** Passo 2: il titolare vede la prenotazione in agenda e inserisce a mano un appuntamento sovrapposto. */
async function ownerAgenda(browser, booked) {
    const context = await browser.newContext({ ...devices['iPad (gen 7)'], ...LOCALE });
    context.setDefaultTimeout(TIMEOUT);
    const page = await context.newPage();
    page.on('dialog', (d) => {
        console.log(`     conferma del browser: ${d.message()}`);
        d.accept();
    });
    try {
        await page.goto(BASE + '/admin/login');
        await page.getByLabel('Email').fill('titolare@example.test');
        await page.getByLabel('Password').fill('password-dev-1');
        await page.getByRole('button', { name: 'Accedi' }).click();
        await page.waitForURL((u) => u.pathname === '/admin');

        await page.goto(BASE + '/admin?date=' + booked.date);
        const web = page.locator('#agenda-grid .appt.web').filter({ hasText: 'Anna' });
        await web.first().waitFor();
        check(await web.count() === 1, 'atteso un solo appuntamento web di Anna');
        check((await web.locator('.badge').first().textContent()).trim() === 'web', 'manca l\'etichetta "web"');
        check((await web.locator('.time').textContent()).startsWith(booked.time), `l'appuntamento non inizia alle ${booked.time}`);

        // Operatore assegnato: la colonna che contiene l'appuntamento web.
        const operator = await web.evaluate((node) => {
            const col = node.closest('.agenda-col');
            const cols = Array.from(document.querySelectorAll('#agenda-grid .agenda-col'));
            return document.querySelectorAll('#agenda-grid .agenda-head')[cols.indexOf(col)].textContent;
        });

        // Lo slot è coperto dall'appuntamento: apriamo la scheda dal pulsante dello slot sottostante.
        await page.locator(`#agenda-grid button.slot[aria-label="Nuovo appuntamento ${operator} alle ${booked.time}"]`)
            .dispatchEvent('click');
        const dialog = page.locator('#appointment-dialog');
        await dialog.waitFor();
        await dialog.locator('#f-services button', { hasText: 'Piega' }).click();
        await dialog.locator('#f-name').fill('Mario Rossi');
        const conflict = page.waitForEvent('dialog');
        await dialog.getByRole('button', { name: 'Salva' }).click();
        const confirm = await conflict;
        check(confirm.message().startsWith('Si sovrappone a'), 'manca la conferma di sovrapposizione');

        const manual = page.locator('#agenda-grid .appt').filter({ hasText: 'Mario Rossi' });
        await manual.first().waitFor();
        check(await manual.count() === 1, 'l\'appuntamento manuale non compare una volta sola');

        // U2: blocco una fascia dell'operatore e ci inserisco un appuntamento: il browser chiede conferma.
        await page.getByRole('button', { name: 'Blocca fascia' }).click();
        const blockDialog = page.locator('#block-dialog');
        await blockDialog.waitFor();
        await blockDialog.locator('#b-operator').selectOption({ label: operator });
        await blockDialog.locator('#b-start').fill('18:00');
        await blockDialog.locator('#b-end').fill('18:30');
        await blockDialog.locator('#b-reason').fill('Corso');
        await blockDialog.getByRole('button', { name: 'Salva' }).click();
        await page.locator('#agenda-grid .block').filter({ hasText: 'Corso' }).first().waitFor();
        await page.locator(`#agenda-grid button.slot[aria-label="Nuovo appuntamento ${operator} alle 18:00"]`)
            .dispatchEvent('click');
        await dialog.waitFor();
        await dialog.locator('#f-services button', { hasText: 'Piega' }).click();
        await dialog.locator('#f-name').fill('Lucia Neri');
        const blocked = page.waitForEvent('dialog');
        await dialog.getByRole('button', { name: 'Salva' }).click();
        const blockConfirm = await blocked;
        check(blockConfirm.message().startsWith('Cade in una fascia bloccata (Corso) 18:00–18:30'), 'manca la conferma della fascia bloccata');
        await page.locator('#agenda-grid .appt').filter({ hasText: 'Lucia Neri' }).first().waitFor();
        await page.mouse.move(0, 0); // niente evidenziazione di uno slot sotto il puntatore nello screenshot
        await page.screenshot({ path: join(SHOTS, 'agenda.png'), fullPage: true });

        return operator;
    } finally {
        await context.close();
    }
}

/** Passo 3: l'email di conferma è stata scritta in data/mail/ (SMTP "file" di sviluppo). */
async function confirmationEmail() {
    const deadline = Date.now() + 10000;
    for (;;) {
        let files = [];
        try {
            files = readdirSync(MAIL_DIR).filter((f) => f.endsWith('.eml'));
        } catch (e) {
            files = [];
        }
        for (const f of files) {
            const path = join(MAIL_DIR, f);
            if (statSync(path).mtimeMs < startedAt - 1000) {
                continue;
            }
            const raw = readFileSync(path, 'utf8');
            if (decodedSubject(raw) === SUBJECT && /^To:.*anna@example\.test/mi.test(raw)) {
                return f;
            }
        }
        check(Date.now() < deadline, `nessuna email "${SUBJECT}" per anna@example.test in data/mail/`);
        await new Promise((r) => setTimeout(r, 500));
    }
}

/** Oggetto dell'email, con le parole codificate RFC 2047 (=?utf-8?B/Q?...?=) decodificate. */
function decodedSubject(raw) {
    const m = raw.match(/^Subject:(.*(?:\r?\n[ \t].*)*)/mi);
    if (!m) {
        return null;
    }
    return m[1].replace(/\r?\n[ \t]/g, ' ').trim()
        .replace(/\?=\s+=\?/g, '?==?')
        .replace(/=\?([^?]+)\?([BbQq])\?([^?]*)\?=/g, (_, charset, enc, text) => {
            const buf = enc.toUpperCase() === 'B'
                ? Buffer.from(text, 'base64')
                : Buffer.from(text.replace(/_/g, ' ').replace(/=([0-9A-Fa-f]{2})/g, (_m, h) => String.fromCharCode(parseInt(h, 16))), 'latin1');
            return buf.toString('utf8');
        });
}

// Errori fuori dai passi (avvio del browser, promesse non gestite): registrati anche loro, con codice d'uscita 1.
process.on('unhandledRejection', (e) => {
    console.error(`FAIL errore non gestito\n     ${firstLine(e)}`);
    process.exit(1);
});

let browser = null;
let failed = false;
try {
    browser = await chromium.launch();
    const booked = await step('1. prenotazione dal telefono', () => customerBooks(browser));
    console.log(`     prenotato il ${booked.date} alle ${booked.time}`);
    const operator = await step('2. agenda del titolare sul tablet', () => ownerAgenda(browser, booked));
    console.log(`     operatore: ${operator}`);
    const mail = await step('3. email di conferma', confirmationEmail);
    console.log(`     ${mail}`);
} catch (e) {
    failed = true;
    if (!e || !e.reported) {
        console.error(`FAIL fuori dai passi\n     ${firstLine(e)}`);
    }
} finally {
    if (browser) {
        await browser.close();
    }
}
process.exit(failed ? 1 : 0);
