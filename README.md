# Prenotazioni parrucchiere

Applicazione PHP per le prenotazioni online di un salone: percorso cliente con login Google, agenda del titolare, impostazioni, email automatiche.

## Requisiti

- PHP 8.1 o superiore (estensioni `pdo_mysql`, `curl`, `mbstring`)
- MySQL 5.7+ o MariaDB 10.3+
- Composer (solo in sviluppo)

## Sviluppo locale

Database MariaDB locale `booking_dev`, login Google simulato e email salvate in `data/mail/*.eml` invece che inviate.

```bash
composer install
bash bin/dev-db.sh && php bin/dev-config.php && php bin/dev-seed.php
php -S 127.0.0.1:8080 index.php &   # in background
node tests/e2e/smoke.mjs
vendor/bin/phpunit
```

- `bin/dev-config.php` scrive `data/config.php` (ambiente `dev`); `bin/dev-seed.php` ricrea da zero i dati di esempio
  ed è rilanciabile. Attenzione: **cancella tutti i dati di `booking_dev`** (tutte le tabelle) e svuota `data/mail/`;
  rifiuta di partire se la config non è di sviluppo o se il nome del database non inizia con `booking_`.
- Area riservata su http://127.0.0.1:8080/admin: `titolare@example.test` o `installer@example.test`, password `password-dev-1`.
- Al login Google basta scrivere un'email qualsiasi (es. `anna@example.test`).
- `tests/e2e/smoke.mjs` prova prenotazione dal telefono, agenda sul tablet ed email di conferma; gli screenshot
  finiscono in `tests/e2e/screenshots/`.

## Test

```bash
vendor/bin/phpunit --testsuite unit
vendor/bin/phpunit --testsuite integration
```
