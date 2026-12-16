# Tappa 1 — Pacchetto base: piano di implementazione

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Costruire il pacchetto base per un salone senza sito: motore di prenotazione, percorso cliente con login Google, agenda del titolare, impostazioni, email automatiche con cron/pseudo-cron, pulsante WhatsApp manuale, pagina vetrina, procedura guidata d'installazione e pacchetto di rilascio.

**Architecture:** Applicazione PHP senza framework con front controller unico (`index.php` nella radice, `.htaccess` che nega l'accesso alle cartelle interne), così si installa caricando uno zip via FTP in qualunque cartella di un hosting condiviso. Il calcolo delle disponibilità è codice puro senza database; tutto l'accesso ai dati passa da repository; la configurazione d'installazione è un unico oggetto caricato da `data/config.php`, fuori dal codice. Pagine renderizzate dal server con template PHP; JavaScript vanilla solo per il percorso di prenotazione e l'agenda.

**Tech Stack:** PHP ≥ 8.1, MySQL 5.7+ / MariaDB 10.3+ via PDO, PHPMailer 6 (unica dipendenza runtime), PHPUnit 10 (sviluppo), JavaScript e CSS vanilla senza build, Playwright (solo smoke test end-to-end, già presente nel container).

**Spec:** `docs/superpowers/specs/2026-12-15-prenotazioni-parrucchiere-design.md`

## Global Constraints

- PHP minimo 8.1: niente funzionalità 8.2+ (readonly class, DNF types, `true` come tipo). `composer.json` fissa `"config": {"platform": {"php": "8.1.0"}}`.
- SQL compatibile con MySQL 5.7 e MariaDB 10.3: niente CTE, niente window function, niente funzioni JSON. Charset `utf8mb4`, collation `utf8mb4_unicode_ci`, motore InnoDB.
- Unica dipendenza runtime: `phpmailer/phpmailer` ^6.9. Nessun passo di build per JS/CSS. Nessuna richiesta a CDN o servizi esterni dalle pagine (niente font remoti, niente mappe incorporate, niente analytics): solo cookie tecnici, nessun banner cookie.
- Servizi esterni lato server ammessi: Google OAuth (`accounts.google.com`, `oauth2.googleapis.com`, `openidconnect.googleapis.com`) e il server SMTP configurato. Nient'altro.
- Tutte le query con parametri preparati. Ogni POST/PUT/DELETE con verifica CSRF (campo `_csrf` nei form, header `X-CSRF-Token` nelle chiamate JSON).
- Fuso orario dalla configurazione, predefinito `Europe/Rome`. Date e ore salvate in DATETIME come ora locale del salone; tutti i calcoli con `DateTimeImmutable` in quel fuso.
- Testi dell'interfaccia e delle email in italiano, raccolti in template (nessuna stringa visibile all'utente dentro le classi di dominio, a parte i messaggi di validazione elencati nei task).
- Valori predefiniti delle regole (modificabili dal titolare): griglia 15 minuti, anticipo minimo 120 minuti, finestra 60 giorni, disdetta fino a 24 ore prima, promemoria 24 ore prima.
- Cartella `data/` (config, upload, log, lock del cron) esclusa da git e dallo zip di rilascio; un aggiornamento non la tocca mai.
- Login cliente solo con Google; telefono obbligatorio per il cliente online; un solo operatore per prenotazione, durata = somma delle durate dei servizi.
- Ruoli area riservata: `owner` (titolare) e `installer` (installatore, vede tutto ciò che vede il titolare più la sezione tecnica).
- Fuori da questa tappa (non costruire): widget e plugin WordPress, vista settimanale, archivio clienti con CSV, aggiornamento dal pannello, esportazione database, aggiornamento automatico dell'agenda, SMS/WhatsApp automatici, multi-salone.

## Review Focus

1. **Orario preso da un altro mentre il cliente faceva il login Google**: alla conferma il cliente torna alla scelta dell'orario con servizi e operatore ancora selezionati e il messaggio "L'orario scelto non è più disponibile, scegline un altro." — mai un errore 500. Test in Task 12.
2. **Telefono scritto in formati diversi** ("333 123 4567", "+39 333-1234567", "0039 3331234567"): stesso cliente, stesso link WhatsApp valido. Test in Task 6 e Task 8.
3. **Giorni del cambio d'ora** (28 marzo 2027 e 31 ottobre 2027): gli orari proposti sono quelli dell'orologio a muro, senza ore doppie o mancanti. Test in Task 4.
4. **Servizio od operatore disattivato con appuntamenti esistenti**: l'agenda continua a mostrarli con il nome del servizio di allora e lo storico resta intatto. Test in Task 15.
5. **Hosting senza cron con visite simultanee o SMTP lento**: il promemoria parte una volta sola e la pagina del visitatore non aspetta l'invio. Test in Task 9.

---

## Mappa dei file

```
index.php                 front controller (anche router del server PHP integrato in sviluppo)
.htaccess                 rewrite verso index.php, HTTPS forzato, accesso negato a cartelle interne
composer.json, phpunit.xml, .gitignore, VERSION, README.md
src/
  App.php                 kernel: costruisce i servizi dalla config, registra le rotte, handle(Request)
  Clock.php               interfaccia + SystemClock; FixedClock in tests/Support
  View.php                render di template PHP + escape
  Http/                   Request, Response, Router
  Db/                     Database (PDO), Migrator
  Config/                 InstallConfig (data/config.php), Settings (tabella settings)
  Availability/           TimeRange, RangeMath, OperatorDay, DayContext, Rules, Slot, AvailabilityCalculator
  Catalog/                Service, Operator, WeeklyRange, ServiceRepository, OperatorRepository
  Schedule/               Closure, ScheduleRepository, DayContextLoader
  Customers/              PhoneNumber, Customer, CustomerRepository
  Booking/                Appointment, AppointmentService, AppointmentRepository, BookingService, BookingRequest,
                          ManualAppointment, eccezioni (SlotUnavailable, OverlapConflict, CancellationTooLate, NotFound)
  Notify/                 Kind, Notifier, Message, Recipient, NotificationChannel, EmailChannel, Mailer, SmtpMailer,
                          MessageFactory, NotificationService, NotificationLog, IcsGenerator, WhatsAppLink,
                          ReminderScheduler, PseudoCron
  Support/                ItalianDate
  Security/               Session, Csrf, AdminUser, Role, AdminAuth, TooManyAttempts
  Auth/                   HttpClient, CurlHttpClient, GoogleIdentity, GoogleOAuth, GoogleOAuthProvider, FakeGoogleOAuth, CustomerAuth
  Web/                    controller: Showcase, Booking, BookingApi, Account, Privacy, GoogleAuth, AdminAuth,
                          AdminAgenda, AdminSettings, AdminTech, Install, Media
templates/                layout/, showcase/, booking/, account/, admin/, install/, email/, privacy.php
assets/css/, assets/js/   base.css, public.css, admin.css, booking.js, agenda.js
migrations/001_schema.sql
bin/                      cron.php, dev-db.sh, dev-config.php, dev-seed.php, build-release.sh
docs/                     guida-installazione.md, modello-nomina-responsabile.md
tests/                    bootstrap.php, Support/, Unit/, Integration/, e2e/smoke.mjs
```

## Rotte

| Metodo e percorso | Controller | Accesso |
|---|---|---|
| GET `/` | Showcase | pubblico |
| GET `/prenota`, POST `/prenota/seleziona`, GET/POST `/prenota/telefono`, GET/POST `/prenota/conferma`, GET `/prenota/fatto/{id}` | Booking | pubblico / cliente loggato dove serve |
| GET `/api/catalog`, `/api/days`, `/api/slots` | BookingApi | pubblico |
| GET `/auth/google`, `/auth/google/callback`, POST `/auth/logout` | GoogleAuth | pubblico |
| GET `/account`, POST `/account/appuntamenti/{id}/disdici`, GET `/account/appuntamenti/{id}.ics`, GET/POST `/account/richiesta-cancellazione` | Account | cliente |
| GET `/privacy` | Privacy | pubblico |
| GET `/media/{name}` | Media (file da `data/uploads/`) | pubblico |
| GET/POST `/admin/login`, POST `/admin/logout`, GET/POST `/admin/password-reset`, GET/POST `/admin/reset` | AdminAuth | pubblico |
| GET `/admin`, GET `/admin/api/day`, POST `/admin/api/appointments`, PUT/DELETE `/admin/api/appointments/{id}`, POST `/admin/api/blocks`, DELETE `/admin/api/blocks/{id}`, GET `/admin/api/customers` | AdminAgenda | owner |
| GET/POST `/admin/impostazioni/{servizi,operatori,orari,chiusure,regole,vetrina}` | AdminSettings | owner |
| GET/POST `/admin/tecnico` | AdminTech | installer |
| GET/POST `/install` | Install | solo se non installato |

---

### Task 1: Scheletro del progetto e kernel HTTP

**Files:**
- Create: `composer.json`, `phpunit.xml`, `.gitignore`, `VERSION` (contenuto `0.1.0`), `README.md`, `.htaccess`, `index.php`, `src/App.php`, `src/Clock.php`, `src/View.php`, `src/Http/Request.php`, `src/Http/Response.php`, `src/Http/Router.php`, `templates/layout/public.php`, `tests/bootstrap.php`, `tests/Support/FixedClock.php`
- Test: `tests/Unit/Http/RouterTest.php`, `tests/Unit/ViewTest.php`

**Interfaces:**
- Produces:
  - `App\Http\Request` (readonly): `string $method`, `string $path`, `array $query`, `array $body`, `array $files`, `array $headers` (chiavi minuscole), `string $ip`, `array $params` (segnaposto della rotta); `static fromGlobals(): self`; `withParams(array $p): self`; `json(): array` (decodifica il body JSON); `header(string $name): ?string`.
  - `App\Http\Response`: `__construct(int $status = 200, string $body = '', array $headers = [])`; `static html(string $body, int $status = 200): self`; `static json(array $data, int $status = 200): self`; `static redirect(string $to, int $status = 302): self`; `send(): void`.
  - `App\Http\Router`: `add(string $method, string $pattern, callable $handler): void` (pattern con segnaposto `{name}`); `dispatch(Request $r): Response` (404 se nessun percorso coincide, 405 se il percorso esiste con altro metodo). L'handler riceve `Request` con `params` valorizzato.
  - `App\View`: `__construct(string $templateDir, array $globals = [])`; `render(string $template, array $data = []): string` (template = percorso relativo senza `.php`, es. `showcase/home`); `static e(?string $s): string` (htmlspecialchars ENT_QUOTES UTF-8). Dentro i template `$e` è disponibile come closure.
  - `App\Clock` interface `now(): DateTimeImmutable`; `App\SystemClock implements Clock` (fuso dal costruttore); `Tests\Support\FixedClock` (`__construct(string $isoDateTime, string $tz = 'Europe/Rome')`, `set(string $iso)`).
  - `App\App`: `__construct(App\Config\InstallConfig $config)` (la classe arriva nel Task 3: per ora accettare `array $config`, il Task 3 cambia la firma); `router(): Router`; `handle(Request $r): Response`. Ogni task successivo registra le sue rotte in `App::registerRoutes()`.

- [ ] **Step 1: Scrivi i test che falliscono**

```php
// tests/Unit/Http/RouterTest.php
public function test_matches_static_route(): void {
    $r = new Router(); $r->add('GET', '/privacy', fn() => Response::html('ok'));
    $this->assertSame('ok', $r->dispatch($this->req('GET', '/privacy'))->body);
}
public function test_extracts_placeholder_params(): void {
    $r = new Router();
    $r->add('PUT', '/admin/api/appointments/{id}', fn(Request $q) => Response::json(['id' => $q->params['id']]));
    $res = $r->dispatch($this->req('PUT', '/admin/api/appointments/42'));
    $this->assertSame('{"id":"42"}', $res->body);
}
public function test_placeholder_does_not_cross_slash(): void {
    $r = new Router(); $r->add('GET', '/media/{name}', fn() => Response::html('x'));
    $this->assertSame(404, $r->dispatch($this->req('GET', '/media/a/b'))->status);
}
public function test_returns_404_for_unknown_path(): void { /* status 404 */ }
public function test_returns_405_when_method_not_allowed(): void {
    $r = new Router(); $r->add('GET', '/prenota', fn() => Response::html('x'));
    $this->assertSame(405, $r->dispatch($this->req('POST', '/prenota'))->status);
}
public function test_ics_suffix_route(): void {
    $r = new Router(); $r->add('GET', '/account/appuntamenti/{id}.ics', fn(Request $q) => Response::html($q->params['id']));
    $this->assertSame('7', $r->dispatch($this->req('GET', '/account/appuntamenti/7.ics'))->body);
}

// tests/Unit/ViewTest.php
public function test_escapes_html(): void { $this->assertSame('&lt;b&gt;&quot;', View::e('<b>"')); }
public function test_renders_template_with_data(): void { /* template temporaneo "Ciao <?= $e($nome) ?>" con nome '<x>' → 'Ciao &lt;x&gt;' */ }
```

- [ ] **Step 2: Esegui i test e verifica che falliscano**

Run: `composer install && vendor/bin/phpunit --testsuite unit`
Expected: FAIL, classi non trovate.

- [ ] **Step 3: Implementa** le classi sopra. `composer.json`: `"require": {"php": ">=8.1", "phpmailer/phpmailer": "^6.9"}`, `"require-dev": {"phpunit/phpunit": "^10.5"}`, autoload PSR-4 `App\\` → `src/`, `Tests\\` → `tests/`, `config.platform.php = 8.1.0`. `phpunit.xml` con due suite: `unit` (`tests/Unit`) e `integration` (`tests/Integration`). `.gitignore`: `vendor/`, `data/`, `dist/`, `node_modules/`, `tests/e2e/screenshots/`. `.htaccess`: forza HTTPS (escluso `localhost`), nega con 403 `^(src|templates|vendor|data|migrations|tests|bin|docs)/` e file nascosti, riscrive verso `index.php` tutto ciò che non è un file esistente sotto `assets/`. `index.php`: con `php_sapi_name() === 'cli-server'` restituisce `false` per i file esistenti sotto `/assets/`; altrimenti autoload, `InstallConfig` (dal Task 3), `App->handle(Request::fromGlobals())->send()`. Il router confronta i segnaposto con `[^/]+?` (non greedy, così `{id}.ics` funziona). README: requisiti, `composer install`, `bin/dev-db.sh`, `php bin/dev-config.php`, `php -S 127.0.0.1:8080 index.php`, come lanciare i test.

- [ ] **Step 4: Esegui i test e verifica che passino**

Run: `vendor/bin/phpunit --testsuite unit`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add composer.json composer.lock phpunit.xml .gitignore VERSION README.md .htaccess index.php src tests templates
git commit -m "Scheletro progetto: front controller, router, view"
```

---

### Task 2: Database e migrazioni

**Files:**
- Create: `src/Db/Database.php`, `src/Db/Migrator.php`, `migrations/001_schema.sql`, `bin/dev-db.sh`, `tests/Support/DbTestCase.php`
- Test: `tests/Integration/Db/MigratorTest.php`, `tests/Integration/Db/DatabaseTest.php`

**Interfaces:**
- Produces:
  - `App\Db\Database`: `__construct(PDO $pdo)` (ERRMODE_EXCEPTION, FETCH_ASSOC, `SET time_zone` non usato: le date sono locali); `static connect(string $dsn, string $user, string $pass): self`; `all(string $sql, array $p = []): array`; `one(string $sql, array $p = []): ?array`; `value(string $sql, array $p = []): mixed`; `exec(string $sql, array $p = []): int` (righe toccate); `insert(string $table, array $row): int` (ultimo id); `update(string $table, array $row, array $where): int`; `transaction(callable $fn): mixed` (commit, rollback e rilancio su eccezione); `pdo(): PDO`.
  - `App\Db\Migrator`: `__construct(Database $db, string $dir)`; `migrate(): array` (nomi dei file applicati, in ordine); tabella `schema_migrations(version VARCHAR(100) PK, applied_at DATETIME)`.
  - `Tests\Support\DbTestCase extends TestCase`: in `setUpBeforeClass` ricrea il database di test (`TEST_DB_NAME`, predefinito `booking_test`) e applica le migrazioni; in `setUp` svuota tutte le tabelle tranne `schema_migrations`; espone `protected static Database $db`. Variabili d'ambiente: `TEST_DB_HOST` (127.0.0.1), `TEST_DB_USER` (booking), `TEST_DB_PASS` (booking), `TEST_DB_NAME`.

Schema di `001_schema.sql` (tutte le tabelle InnoDB utf8mb4; `id` INT UNSIGNED AUTO_INCREMENT PK dove non indicato):

| Tabella | Colonne |
|---|---|
| `settings` | `name` VARCHAR(64) PK, `value` TEXT |
| `opening_hours` | id, `weekday` TINYINT (1=lun…7=dom ISO), `start_time` CHAR(5) 'HH:MM', `end_time` CHAR(5) |
| `services` | id, `category` VARCHAR(80), `name` VARCHAR(120), `duration_min` SMALLINT, `price_from_cents` INT NULL, `active` TINYINT(1) DEFAULT 1, `sort_order` INT DEFAULT 0 |
| `operators` | id, `name` VARCHAR(80), `photo` VARCHAR(255) NULL, `active` TINYINT(1) DEFAULT 1, `sort_order` INT DEFAULT 0 |
| `operator_services` | `operator_id`, `service_id` (PK composta, FK) |
| `operator_shifts` | id, `operator_id` FK, `weekday`, `start_time`, `end_time` |
| `closures` | id, `operator_id` NULL FK (NULL = tutto il salone), `start_at` DATETIME, `end_at` DATETIME, `reason` VARCHAR(160) NULL; indice (`start_at`,`end_at`) |
| `customers` | id, `name` VARCHAR(120), `email` VARCHAR(190) NULL, `phone` VARCHAR(20) NULL (formato normalizzato), `google_sub` VARCHAR(64) NULL UNIQUE, `privacy_consent_at` DATETIME NULL, `created_at` DATETIME; indice su `phone` |
| `appointments` | id, `operator_id` FK, `customer_id` NULL FK, `customer_name` VARCHAR(120), `customer_phone` VARCHAR(20) NULL, `customer_email` VARCHAR(190) NULL, `start_at` DATETIME, `end_at` DATETIME, `source` ENUM('web','manual'), `status` ENUM('confirmed','cancelled') DEFAULT 'confirmed', `send_emails` TINYINT(1), `notes` TEXT NULL, `created_at` DATETIME, `cancelled_at` DATETIME NULL; indice (`operator_id`,`start_at`) |
| `appointment_services` | id, `appointment_id` FK ON DELETE CASCADE, `service_id` NULL FK, `name` VARCHAR(120), `duration_min`, `price_from_cents` NULL (copia al momento della prenotazione) |
| `admin_users` | id, `email` VARCHAR(190) UNIQUE, `password_hash` VARCHAR(255), `role` ENUM('owner','installer'), `reset_token_hash` CHAR(64) NULL, `reset_expires_at` DATETIME NULL |
| `login_attempts` | id, `email` VARCHAR(190), `ip` VARCHAR(45), `attempted_at` DATETIME; indice (`email`,`attempted_at`) |
| `notification_log` | id, `appointment_id` NULL, `kind` VARCHAR(40), `channel` VARCHAR(20), `status` ENUM('sent','failed'), `error` TEXT NULL, `created_at` DATETIME; UNIQUE (`appointment_id`,`kind`,`channel`,`status`) |

`customer_name/phone/email` sono copiati sull'appuntamento così l'appuntamento manuale senza cliente in archivio regge da solo; per gli appuntamenti con `customer_id` restano la copia al momento della prenotazione.

- [ ] **Step 1: Scrivi i test che falliscono**

```php
// MigratorTest (estende TestCase, crea un database dedicato `booking_migrator_test`)
public function test_applies_pending_migrations_and_records_them(): void {
    $applied = (new Migrator($db, __DIR__.'/../../../migrations'))->migrate();
    $this->assertSame(['001_schema.sql'], $applied);
    $this->assertSame('001_schema.sql', $db->value('SELECT version FROM schema_migrations'));
}
public function test_second_run_applies_nothing(): void { /* migrate() due volte → secondo risultato [] */ }

// DatabaseTest extends DbTestCase
public function test_transaction_rolls_back_on_exception(): void {
    try { self::$db->transaction(function (Database $d) { $d->insert('settings', ['name'=>'x','value'=>'1']); throw new RuntimeException('boom'); }); }
    catch (RuntimeException) {}
    $this->assertNull(self::$db->one("SELECT * FROM settings WHERE name='x'"));
}
public function test_insert_returns_id_and_update_counts_rows(): void { /* insert operators → id > 0; update name → 1 */ }
```

- [ ] **Step 2: Prepara il database locale e verifica che i test falliscano**

Run: `bash bin/dev-db.sh && vendor/bin/phpunit --testsuite integration`
Expected: `dev-db.sh` installa (se manca) e avvia MariaDB, crea l'utente `booking`/`booking` con permessi su `booking_%`; i test falliscono per classi mancanti.

- [ ] **Step 3: Implementa** `Database`, `Migrator` (legge `migrations/*.sql` in ordine di nome, divide gli statement sul `;` a fine riga, applica ognuno in transazione e registra la versione), lo schema, `DbTestCase`, `bin/dev-db.sh` (`apt-get install -y mariadb-server` se `mariadbd` manca, avvio con `service mariadb start`, creazione utente; idempotente).

- [ ] **Step 4: Esegui i test e verifica che passino**

Run: `vendor/bin/phpunit --testsuite integration`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add src/Db migrations bin/dev-db.sh tests/Support/DbTestCase.php tests/Integration/Db
git commit -m "Database PDO, migrazioni e schema iniziale"
```

---

### Task 3: Configurazione d'installazione e impostazioni del titolare

**Files:**
- Create: `src/Config/InstallConfig.php`, `src/Config/Settings.php`
- Modify: `src/App.php` (costruttore riceve `InstallConfig`), `index.php`
- Test: `tests/Unit/Config/InstallConfigTest.php`, `tests/Integration/Config/SettingsTest.php`

**Interfaces:**
- Produces:
  - `App\Config\InstallConfig`: `static load(string $path): self` (file mancante → configurazione vuota, non installata); `isInstalled(): bool` (vero se esiste `db.dsn`); `get(string $dottedKey, mixed $default = null): mixed`; `all(): array`; `static write(string $path, array $data): void` (scrive `<?php return …;` con `var_export`, file temporaneo + `rename` atomico, `chmod 0640`); `isDev(): bool` (`app.env === 'dev'`).
  - Chiavi usate dagli altri task: `app.env` ('prod'|'dev'), `app.base_url` (senza `/` finale), `app.secret` (64 caratteri esadecimali), `app.timezone`, `db.dsn`, `db.user`, `db.pass`, `smtp.host`, `smtp.port`, `smtp.user`, `smtp.pass`, `smtp.secure` ('tls'|'ssl'|''), `smtp.from_email`, `smtp.from_name`, `google.client_id`, `google.client_secret`, `google.fake` (bool, solo dev), `branding.salon_name`, `branding.logo` (nome file in `data/uploads/`), `branding.color_primary`, `branding.color_accent` (#rrggbb), `branding.font` ('moderno'|'elegante'|'classico'), `paths.data` (predefinito `<root>/data`).
  - `App\Config\Settings`: `__construct(Database $db)`; `get(string $name): string`; `int(string $name): int`; `set(string $name, string $value): void`; `all(): array`; costante `DEFAULTS` = `['grid_minutes'=>'15','min_notice_minutes'=>'120','max_window_days'=>'60','cancel_deadline_hours'=>'24','reminder_hours'=>'24','salon_description'=>'','salon_address'=>'','salon_phone'=>'','salon_whatsapp'=>'','salon_email'=>'','instagram_url'=>'','legal_name'=>'','vat_number'=>'','hero_photo'=>'','cron_last_run'=>'']`. Nome sconosciuto → `InvalidArgumentException`.

- [ ] **Step 1: Scrivi i test che falliscono**

```php
public function test_missing_file_is_not_installed(): void { $this->assertFalse(InstallConfig::load('/tmp/nope.php')->isInstalled()); }
public function test_write_then_load_round_trip_with_quotes(): void {
    InstallConfig::write($p, ['db'=>['dsn'=>'mysql:host=x'], 'smtp'=>['pass'=>"a'b\"c\\d"]]);
    $c = InstallConfig::load($p);
    $this->assertTrue($c->isInstalled());
    $this->assertSame("a'b\"c\\d", $c->get('smtp.pass'));
    $this->assertSame('fallback', $c->get('google.client_id', 'fallback'));
}
// SettingsTest extends DbTestCase
public function test_returns_defaults(): void { $this->assertSame(15, (new Settings(self::$db))->int('grid_minutes')); }
public function test_set_overrides_default(): void { /* set('grid_minutes','30') → int = 30 */ }
public function test_unknown_name_throws(): void { $this->expectException(InvalidArgumentException::class); (new Settings(self::$db))->get('nope'); }
```

- [ ] **Step 2: Esegui e verifica che falliscano** — Run: `vendor/bin/phpunit --filter 'InstallConfigTest|SettingsTest'` — Expected: FAIL.

- [ ] **Step 3: Implementa** le due classi e aggiorna `App`/`index.php` (se non installato, ogni percorso diverso da `/install` e `/assets/*` reindirizza a `/install`).

- [ ] **Step 4: Esegui e verifica che passino** — stesso comando — Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add src/Config src/App.php index.php tests/Unit/Config tests/Integration/Config
git commit -m "Configurazione d'installazione e impostazioni del titolare"
```

---

### Task 4: Motore di disponibilità (codice puro)

**Files:**
- Create: `src/Availability/TimeRange.php`, `RangeMath.php`, `OperatorDay.php`, `DayContext.php`, `Rules.php`, `Slot.php`, `AvailabilityCalculator.php`
- Test: `tests/Unit/Availability/RangeMathTest.php`, `tests/Unit/Availability/AvailabilityCalculatorTest.php`

**Interfaces:**
- Produces:
  - `TimeRange` (readonly `DateTimeImmutable $start`, `$end`; costruttore lancia se `end <= start`): `overlaps(TimeRange $o): bool` (estremi esclusi: 10–11 e 11–12 non si sovrappongono), `contains(TimeRange $o): bool`, `minutes(): int`.
  - `RangeMath::intersect(array $a, array $b): array`, `RangeMath::subtract(array $from, array $remove): array`, `RangeMath::normalize(array $r): array` (ordina e unisce): tutti `array<TimeRange>`.
  - `OperatorDay` (readonly `int $operatorId`, `array $shifts` di TimeRange, `array $busy` di TimeRange, `int $appointmentCount`).
  - `DayContext` (readonly `DateTimeImmutable $date` a mezzanotte nel fuso del salone, `array $opening`, `array $salonClosures`, `array $operators` di OperatorDay nell'ordine di `sort_order`).
  - `Rules` (readonly `int $gridMinutes`, `int $minNoticeMinutes`, `int $maxWindowDays`); `static fromSettings(Settings $s): self`.
  - `Slot` (readonly `DateTimeImmutable $start`, `$end`, `array $operatorIds` liberi).
  - `AvailabilityCalculator::slotsFor(DayContext $day, int $durationMinutes, Rules $rules, DateTimeImmutable $now): array` (Slot in ordine di inizio, solo con almeno un operatore libero); `AvailabilityCalculator::pickOperator(Slot $slot, DayContext $day): int`.

Algoritmo (per ogni operatore): `libero = subtract(intersect(opening, shifts), salonClosures ∪ busy)`. Per ogni intervallo libero, gli inizi candidati sono i multipli di `gridMinutes` contati dalla mezzanotte, costruiti con `setTime(h, m)` sulla data (non sommando minuti dalla mezzanotte, così il cambio d'ora non sposta gli orari); un inizio vale se `inizio + durata <= fine intervallo`, `inizio >= now + minNotice` e la data non supera `oggi + maxWindowDays`. Gli slot con lo stesso inizio si uniscono sommando gli operatori. `pickOperator`: tra gli `operatorIds` dello slot sceglie chi ha `appointmentCount` minore; a parità il primo nell'ordine di `DayContext::$operators`.

- [ ] **Step 1: Scrivi i test che falliscono**

Helper nel test: `day('2026-12-16', opening: ['09:00-12:00'], ops: [1 => ['shifts'=>['09:00-12:00'], 'busy'=>[], 'count'=>0]], closures: [])`, `rules(15, 0, 60)`, `now('2026-12-15 08:00')`, `starts($slots)` → `['09:00', ...]`.

```php
public function test_grid_slots_fill_open_range(): void {
    $s = $this->calc->slotsFor($this->day(), 30, $this->rules(), $this->now());
    $this->assertCount(11, $s);
    $this->assertSame('09:00', $s[0]->start->format('H:i'));
    $this->assertSame('11:30', end($s)->start->format('H:i'));
}
public function test_busy_range_blocks_overlapping_starts(): void {
    // busy 10:00-10:45, durata 30 → c'è 09:30, non 09:45/10:00/10:15/10:30, c'è 10:45
}
public function test_long_service_must_end_within_shift(): void {
    // opening e turno 14:00-19:00, durata 90 → ultimo inizio 17:30, 17:45 assente
}
public function test_shift_narrower_than_opening_is_intersected(): void { /* opening 09-19, turno 14-19 → primo 14:00 */ }
public function test_salon_closure_removes_all_operators_and_operator_closure_only_one(): void {
    // due operatori; chiusura salone 10:00-11:00 → nessuno slot 10:00-10:45; busy op 2 11:00-12:00 → slot 11:00 ha operatorIds [1]
}
public function test_min_notice_rounds_up_to_grid(): void {
    // now 2026-12-16 09:10, minNotice 120 → primo inizio 11:15
}
public function test_beyond_max_window_returns_nothing(): void { /* now 2026-12-15, data 2027-02-14 (61 giorni), window 60 → [] */ }
public function test_past_day_returns_nothing(): void {}
public function test_slot_lists_all_free_operators(): void { /* due operatori liberi → operatorIds [1,2] */ }
public function test_pick_operator_prefers_fewer_appointments_then_order(): void {
    // ops in ordine [2,1], count 2→3, 1→1 → sceglie 1; con count uguali → sceglie 2
}
public function test_dst_spring_forward_keeps_wall_clock_slots(): void {
    // data 2027-03-28 (domenica, cambio ora legale), opening 09:00-12:00, durata 30 → 11 slot da 09:00 a 11:30,
    // e ogni slot dura 30 minuti reali: ($s->end->getTimestamp() - $s->start->getTimestamp()) === 1800
}
public function test_dst_fall_back_keeps_wall_clock_slots(): void { /* stesso controllo per 2027-10-31 */ }

// RangeMathTest
public function test_subtract_splits_range(): void { /* 09-12 meno 10-11 → [09-10, 11-12] */ }
public function test_intersect_multiple_ranges(): void { /* [09-12.30, 14.30-19] ∩ [12-16] → [12-12.30, 14.30-16] */ }
public function test_adjacent_ranges_do_not_overlap(): void {}
```

- [ ] **Step 2: Esegui e verifica che falliscano** — Run: `vendor/bin/phpunit tests/Unit/Availability` — Expected: FAIL.
- [ ] **Step 3: Implementa** le classi secondo le firme e l'algoritmo sopra.
- [ ] **Step 4: Esegui e verifica che passino** — stesso comando — Expected: PASS.
- [ ] **Step 5: Commit**

```bash
git add src/Availability tests/Unit/Availability
git commit -m "Motore di calcolo delle disponibilità"
```

---

### Task 5: Catalogo, orari e caricamento della giornata

**Files:**
- Create: `src/Catalog/Service.php`, `Operator.php`, `WeeklyRange.php`, `ServiceRepository.php`, `OperatorRepository.php`, `src/Schedule/Closure.php`, `ScheduleRepository.php`, `DayContextLoader.php`, `src/Booking/AppointmentRepository.php` (solo `busyRanges` e `countForDay` in questo task)
- Test: `tests/Integration/Catalog/CatalogTest.php`, `tests/Integration/Schedule/DayContextLoaderTest.php`

**Interfaces:**
- Produces:
  - `Service` (readonly `?int $id`, `string $category`, `string $name`, `int $durationMinutes`, `?int $priceFromCents`, `bool $active`, `int $sortOrder`).
  - `ServiceRepository`: `findActive(): array` (ordinati per categoria poi `sort_order`); `findByIds(array $ids): array` (anche disattivati, indicizzati per id); `all(): array`; `save(Service $s): int`; `setActive(int $id, bool $active): void`.
  - `Operator` (readonly `?int $id`, `string $name`, `?string $photo`, `bool $active`, `int $sortOrder`, `array $serviceIds`).
  - `WeeklyRange` (readonly `int $weekday` 1–7, `string $start` 'HH:MM', `string $end`); `toRange(DateTimeImmutable $date): TimeRange`.
  - `OperatorRepository`: `findActive(): array`; `all(): array`; `findById(int $id): ?Operator`; `findCapableOf(array $serviceIds): array` (attivi che fanno tutti i servizi indicati); `save(Operator $o): int` (salva anche `operator_services`); `setActive(int $id, bool $a): void`; `shifts(int $operatorId): array` di WeeklyRange; `saveShifts(int $operatorId, array $ranges): void`.
  - `Closure` (readonly `?int $id`, `?int $operatorId`, `DateTimeImmutable $start`, `$end`, `?string $reason`).
  - `ScheduleRepository`: `openingHours(): array` di WeeklyRange; `saveOpeningHours(array $ranges): void`; `closuresBetween(DateTimeImmutable $from, DateTimeImmutable $to): array`; `addClosure(Closure $c): int`; `deleteClosure(int $id): void`.
  - `AppointmentRepository::busyRanges(int $operatorId, DateTimeImmutable $from, DateTimeImmutable $to, ?int $excludeId = null): array` di TimeRange (solo `confirmed`); `countForDay(int $operatorId, DateTimeImmutable $date): int`.
  - `DayContextLoader`: `__construct(OperatorRepository, ScheduleRepository, AppointmentRepository, string $timezone)`; `load(DateTimeImmutable $date, array $operatorIds, ?int $excludeAppointmentId = null): DayContext` (chiusure su più giorni ritagliate sulla giornata; chiusure di operatore finiscono nel suo `busy`).

- [ ] **Step 1: Scrivi i test che falliscono**

```php
public function test_find_capable_of_requires_all_services(): void {
    // Giulia: taglio+colore; Marco: solo taglio → findCapableOf([taglio, colore]) = [Giulia]
}
public function test_inactive_service_hidden_from_active_but_found_by_id(): void {}
public function test_save_operator_replaces_service_links(): void {}
public function test_loader_maps_iso_weekday_shifts(): void { /* turno weekday 3 → presente il mercoledì 2026-12-16, assente il giovedì */ }
public function test_loader_clips_multi_day_closure_to_the_day(): void {
    // chiusura salone 2026-12-24 00:00 → 2026-12-27 00:00; load(2026-12-25) → salonClosures = [00:00-24:00 del 25]
}
public function test_loader_puts_operator_closure_in_busy(): void {}
public function test_loader_ignores_cancelled_and_excluded_appointments(): void {}
public function test_loader_counts_confirmed_appointments(): void {}
```

- [ ] **Step 2: Esegui e verifica che falliscano** — Run: `vendor/bin/phpunit tests/Integration/Catalog tests/Integration/Schedule` — Expected: FAIL.
- [ ] **Step 3: Implementa** repository e loader.
- [ ] **Step 4: Esegui e verifica che passino** — stesso comando — Expected: PASS.
- [ ] **Step 5: Commit**

```bash
git add src/Catalog src/Schedule src/Booking/AppointmentRepository.php tests/Integration/Catalog tests/Integration/Schedule
git commit -m "Catalogo servizi, operatori, orari e caricamento giornata"
```

---

### Task 6: Clienti e numeri di telefono

**Files:**
- Create: `src/Customers/PhoneNumber.php`, `Customer.php`, `CustomerRepository.php`, `src/Auth/GoogleIdentity.php`
- Test: `tests/Unit/Customers/PhoneNumberTest.php`, `tests/Integration/Customers/CustomerRepositoryTest.php`

**Interfaces:**
- Produces:
  - `PhoneNumber::normalize(string $raw): ?string` → formato `+<prefisso><numero>` senza spazi; senza prefisso internazionale si assume `+39`; `00` iniziale diventa `+`; meno di 6 o più di 15 cifre → `null`. `PhoneNumber::digits(string $normalized): string` (senza `+`, per wa.me).
  - `GoogleIdentity` (readonly `string $sub`, `string $email`, `string $name`, `bool $emailVerified`).
  - `Customer` (readonly `?int $id`, `string $name`, `?string $email`, `?string $phone`, `?string $googleSub`, `?DateTimeImmutable $privacyConsentAt`).
  - `CustomerRepository`: `findById(int $id): ?Customer`; `findByGoogleSub(string $sub): ?Customer`; `findByPhone(string $normalized): ?Customer`; `search(string $q, int $limit = 10): array` (nome che contiene `q`, oppure telefono che contiene le cifre di `q` se ne ha almeno 3); `create(Customer $c): int`; `registerGoogleCustomer(GoogleIdentity $g, string $normalizedPhone, DateTimeImmutable $consentAt): Customer`; `findOrCreateManual(string $name, ?string $normalizedPhone, ?string $email): ?Customer` (nessun telefono e nessuna email → `null`, l'appuntamento resta senza cliente in archivio).

Regola di unione di `registerGoogleCustomer`: se esiste già un cliente con quel `google_sub` lo aggiorna (telefono, consenso) e lo restituisce; altrimenti se esiste un cliente con lo stesso telefono e `google_sub` NULL gli collega `google_sub`, email e consenso mantenendo id e storico; altrimenti (telefono assente in archivio, o già collegato a un altro account Google, per esempio un numero di famiglia) crea un nuovo cliente.

- [ ] **Step 1: Scrivi i test che falliscono**

```php
/** @dataProvider phones */
public function test_normalize(string $in, ?string $out): void { $this->assertSame($out, PhoneNumber::normalize($in)); }
public static function phones(): array { return [
    ['333 123 4567', '+393331234567'], ['+39 333-1234567', '+393331234567'], ['0039 3331234567', '+393331234567'],
    ['02 1234567', '+39021234567'], ['+41 79 123 45 67', '+41791234567'], ['abc', null], ['123', null],
]; }

public function test_google_registration_merges_with_manual_customer_by_phone(): void {
    $id = $repo->create(new Customer(null, 'Sig.ra Rossi', null, '+393331234567', null, null));
    $c = $repo->registerGoogleCustomer(new GoogleIdentity('g-1', 'anna@example.com', 'Anna Rossi', true), '+393331234567', $now);
    $this->assertSame($id, $c->id);
    $this->assertSame('g-1', $c->googleSub);
    $this->assertSame('anna@example.com', $c->email);
}
public function test_phone_linked_to_other_google_account_creates_new_customer(): void {}
public function test_returning_google_customer_is_updated_not_duplicated(): void {}
public function test_search_by_name_and_phone_digits(): void { /* 'ross' trova Rossi; '1234' trova per telefono */ }
public function test_manual_without_contacts_returns_null(): void {}
```

- [ ] **Step 2: Esegui e verifica che falliscano** — Run: `vendor/bin/phpunit --filter 'PhoneNumberTest|CustomerRepositoryTest'` — Expected: FAIL.
- [ ] **Step 3: Implementa.**
- [ ] **Step 4: Esegui e verifica che passino** — Expected: PASS.
- [ ] **Step 5: Commit**

```bash
git add src/Customers src/Auth/GoogleIdentity.php tests/Unit/Customers tests/Integration/Customers
git commit -m "Clienti, normalizzazione telefono e unione per numero"
```

---

### Task 7: Servizio di prenotazione

**Files:**
- Create: `src/Booking/Appointment.php`, `AppointmentService.php`, `BookingRequest.php`, `ManualAppointment.php`, `BookingService.php`, `SlotUnavailable.php`, `OverlapConflict.php`, `CancellationTooLate.php`, `NotFound.php`, `src/Notify/Kind.php`, `src/Notify/Notifier.php`, `tests/Support/SpyNotifier.php`, `tests/Support/book-once.php`
- Modify: `src/Booking/AppointmentRepository.php`
- Test: `tests/Integration/Booking/BookingServiceTest.php`, `tests/Integration/Booking/ConcurrencyTest.php`

**Interfaces:**
- Consumes: Task 4 (`AvailabilityCalculator`, `Rules`), Task 5 (`DayContextLoader`, repository), Task 6 (`Customer`).
- Produces:
  - `enum Kind: string { BookingConfirmed='booking_confirmed'; Reminder='reminder'; CancelledByCustomer='cancelled_by_customer'; ChangedBySalon='changed_by_salon'; CancelledBySalon='cancelled_by_salon'; SalonNewBooking='salon_new_booking'; SalonCancellation='salon_cancellation'; }`
  - `interface Notifier { public function notify(Kind $kind, Appointment $a): void; }`
  - `AppointmentService` (readonly `?int $serviceId`, `string $name`, `int $durationMinutes`, `?int $priceFromCents`).
  - `Appointment` (readonly `int $id`, `int $operatorId`, `?int $customerId`, `string $customerName`, `?string $customerPhone`, `?string $customerEmail`, `DateTimeImmutable $start`, `$end`, `string $source` 'web'|'manual', `string $status`, `bool $sendEmails`, `?string $notes`, `array $services` di AppointmentService).
  - `AppointmentRepository` (in aggiunta): `findById(int $id): ?Appointment`; `forDay(DateTimeImmutable $date): array` (solo confermati); `upcomingForCustomer(int $customerId, DateTimeImmutable $now): array`; `dueForReminder(DateTimeImmutable $from, DateTimeImmutable $to): array`; `insert(array $row, array $services): int`; `update(int $id, array $row, ?array $services): void`; `cancel(int $id, DateTimeImmutable $at): void`; `overlapping(int $operatorId, TimeRange $r, ?int $excludeId): array` di Appointment.
  - `BookingRequest` (readonly `array $serviceIds`, `?int $operatorId` (null = nessuna preferenza), `DateTimeImmutable $start`).
  - `ManualAppointment` (readonly `int $operatorId`, `array $serviceIds`, `DateTimeImmutable $start`, `?int $durationOverride`, `string $customerName`, `?string $phone`, `?string $email`, `bool $sendEmails`, `?string $notes`).
  - `BookingService`: `__construct(Database, ServiceRepository, OperatorRepository, DayContextLoader, AppointmentRepository, CustomerRepository, AvailabilityCalculator, Settings, Notifier)`;
    - `bookOnline(BookingRequest $r, Customer $c, DateTimeImmutable $now): Appointment` — lancia `SlotUnavailable` se l'inizio non è tra gli slot o l'operatore non è libero/capace; notifica `BookingConfirmed` e `SalonNewBooking`.
    - `createManual(ManualAppointment $m, bool $force): Appointment` — lancia `OverlapConflict` (proprietà `array $conflicts` di Appointment) se si sovrappone e `$force` è falso; collega o crea il cliente con `findOrCreateManual`; nessuna notifica di creazione (la conferma al cliente manuale la manda il controller dell'agenda via `BookingConfirmed` se `sendEmails`: vedi Task 14).
    - `updateBySalon(int $id, ManualAppointment $m, bool $force): Appointment` — notifica `ChangedBySalon`.
    - `cancelBySalon(int $id, DateTimeImmutable $now): void` — notifica `CancelledBySalon`.
    - `cancelByCustomer(int $id, int $customerId, DateTimeImmutable $now): void` — `NotFound` se non è suo o non è confermato; `CancellationTooLate` se mancano meno di `cancel_deadline_hours`; notifica `CancelledByCustomer` e `SalonCancellation`.

Concorrenza in `bookOnline`: dentro `Database::transaction`, blocca le righe degli operatori candidati con `SELECT id FROM operators WHERE id IN (…) ORDER BY id FOR UPDATE`, poi ricarica la giornata con `DayContextLoader`, ricalcola gli slot e solo allora inserisce. Le notifiche partono dopo il commit. `createManual` e `updateBySalon` usano lo stesso blocco sull'operatore.

- [ ] **Step 1: Scrivi i test che falliscono**

Dati di prova (helper `seed()`): orari salone mar–sab 09:00–19:00; Giulia (taglio donna 45′ da 25 €, colore 90′ da 50 €, piega 30′ da 18 €), Marco (taglio donna); turni uguali agli orari; `FixedClock('2026-12-15 08:00')`.

```php
public function test_book_online_sums_durations_and_snapshots_services(): void {
    $a = $svc->bookOnline(new BookingRequest([$taglio, $piega], $giulia, dt('2026-12-16 10:00')), $cliente, $now);
    $this->assertSame('11:15', $a->end->format('H:i'));
    $this->assertSame(['Taglio donna', 'Piega'], array_map(fn($s) => $s->name, $a->services));
    $this->assertSame('web', $a->source);
    $this->assertSame([Kind::BookingConfirmed, Kind::SalonNewBooking], $spy->kinds());
}
public function test_book_online_rejects_taken_slot(): void { /* secondo bookOnline stesso orario/operatore → SlotUnavailable */ }
public function test_book_online_without_preference_picks_operator(): void { /* Giulia ha già 1 appuntamento → taglio assegnato a Marco */ }
public function test_book_online_rejects_operator_not_capable(): void { /* colore con Marco → SlotUnavailable */ }
public function test_book_online_respects_min_notice(): void { /* now 2026-12-16 09:30, inizio 10:00 → SlotUnavailable */ }
public function test_manual_overlap_requires_force(): void {
    // web 10:00-10:45 Giulia; manuale 10:30 → OverlapConflict con conflicts[0]->id = id web; con force=true → creato
}
public function test_manual_duration_override(): void { /* override 60 su taglio 45 → end 11:00 */ }
public function test_manual_with_name_only(): void { /* customerId null, customerName 'Sig.ra Rossi' */ }
public function test_customer_cancel_before_deadline(): void {}
public function test_customer_cancel_after_deadline_throws(): void { /* now = inizio - 23h → CancellationTooLate */ }
public function test_customer_cannot_cancel_others_appointment(): void { /* NotFound */ }
public function test_salon_update_and_cancel_notify_customer(): void { /* kinds ChangedBySalon, CancelledBySalon */ }

// ConcurrencyTest: lancia due processi PHP in parallelo
public function test_two_simultaneous_bookings_create_exactly_one_appointment(): void {
    // proc_open di due volte `php tests/Support/book-once.php <servizio> <operatore> "2026-12-16 10:00"`, attendi entrambi
    $this->assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM appointments WHERE status='confirmed'"));
    // uno dei due processi termina con codice 0, l'altro con codice 3 (SlotUnavailable)
}
```

- [ ] **Step 2: Esegui e verifica che falliscano** — Run: `vendor/bin/phpunit tests/Integration/Booking` — Expected: FAIL.
- [ ] **Step 3: Implementa** classi, eccezioni, `SpyNotifier` (registra i `Kind` ricevuti) e `book-once.php` (costruisce il servizio sul database di test; esce con 0 se crea, 3 su `SlotUnavailable`).
- [ ] **Step 4: Esegui e verifica che passino** — stesso comando — Expected: PASS.
- [ ] **Step 5: Commit**

```bash
git add src/Booking src/Notify/Kind.php src/Notify/Notifier.php tests/Support tests/Integration/Booking
git commit -m "Servizio di prenotazione con blocco contro le doppie prenotazioni"
```

---

### Task 8: Notifiche email, file calendario e link WhatsApp

**Files:**
- Create: `src/Notify/Recipient.php`, `Message.php`, `NotificationChannel.php`, `Mailer.php`, `SmtpMailer.php`, `EmailChannel.php`, `MessageFactory.php`, `NotificationLog.php`, `NotificationService.php`, `IcsGenerator.php`, `WhatsAppLink.php`, `src/Support/ItalianDate.php`, `templates/email/layout.php` e un template per ogni `Kind`, `tests/Support/ArrayMailer.php`
- Test: `tests/Unit/Support/ItalianDateTest.php`, `tests/Unit/Notify/IcsGeneratorTest.php`, `tests/Unit/Notify/WhatsAppLinkTest.php`, `tests/Integration/Notify/NotificationServiceTest.php`

**Interfaces:**
- Consumes: `Kind`, `Notifier`, `Appointment` (Task 7).
- Produces:
  - `ItalianDate::long(DateTimeImmutable $d): string` → `martedì 16 dicembre 2026` (nomi propri in array, senza estensione intl); `ItalianDate::time(DateTimeImmutable $d): string` → `10:00`.
  - `Recipient` (readonly `string $name`, `?string $email`, `?string $phone`); `Message` (readonly `Kind $kind`, `Recipient $to`, `string $subject`, `string $html`, `string $text`, `array $attachments` di `['name'=>…, 'content'=>…, 'mime'=>…]`).
  - `interface NotificationChannel { public function name(): string; public function canSend(Recipient $r): bool; public function send(Message $m): void; }` — interfaccia per i futuri moduli SMS/WhatsApp.
  - `interface Mailer { public function send(string $toEmail, string $toName, string $subject, string $html, string $text, array $attachments): void; }`; `SmtpMailer implements Mailer` (PHPMailer, dati `smtp.*`); `Tests\Support\ArrayMailer` (salva i messaggi in `public array $sent`, opzione `failWith(Throwable)`).
  - `EmailChannel implements NotificationChannel` (nome `email`).
  - `MessageFactory`: `__construct(View $view, InstallConfig $c, Settings $s, IcsGenerator $ics)`; `forCustomer(Kind $k, Appointment $a): ?Message` (null se `!sendEmails` o email assente, o se il Kind è per il salone); `forSalon(Kind $k, Appointment $a): ?Message` (solo `SalonNewBooking`, `SalonCancellation`; destinatario `salon_email`, se vuota `smtp.from_email`).
  - `NotificationLog`: `alreadySent(int $appointmentId, Kind $k, string $channel): bool`; `record(int $appointmentId, Kind $k, string $channel, string $status, ?string $error): void`.
  - `NotificationService implements Notifier`: `__construct(array $channels, MessageFactory $f, NotificationLog $log)`. Per ogni canale che `canSend`: salta se `alreadySent`; invia; registra `sent`. Un'eccezione del canale viene registrata come `failed` e non risale mai (la prenotazione non deve fallire se l'SMTP è giù).
  - `IcsGenerator::forAppointment(Appointment $a, string $salonName, string $address, string $domain, string $tz): string`.
  - `WhatsAppLink::reminder(Appointment $a, string $salonName): ?string` → `https://wa.me/<cifre>?text=<urlencoded>` con testo `Ciao <nome>, ti ricordiamo l'appuntamento da <salone> <data lunga> alle <ora> (<servizi>). A presto!`; null senza telefono.

Oggetti delle email (testo esatto): `Prenotazione confermata – <salone>`, `Promemoria: domani da <salone>` (se l'appuntamento non è domani: `Promemoria appuntamento – <salone>`), `Prenotazione disdetta – <salone>`, `Il tuo appuntamento è cambiato – <salone>`, `Appuntamento annullato – <salone>`, al salone `Nuova prenotazione online: <nome> <data breve gg/mm> <ora>` e `Disdetta online: <nome> <gg/mm> <ora>`. Il corpo delle email al cliente contiene sempre data lunga, ora, servizi, indirizzo e telefono del salone, e il link `<base_url>/account`. La conferma allega `appuntamento.ics`.

- [ ] **Step 1: Scrivi i test che falliscono**

```php
public function test_italian_long_date(): void { $this->assertSame('martedì 16 dicembre 2026', ItalianDate::long(dt('2026-12-16 10:00'))); }
public function test_ics_contains_local_time_and_stable_uid(): void {
    $ics = $gen->forAppointment($appt /* id 7, 16/12 10:00-11:15 */, 'Salone Giulia', 'Via Roma 1', 'salonegiulia.it', 'Europe/Rome');
    $this->assertStringContainsString('DTSTART;TZID=Europe/Rome:20261216T100000', $ics);
    $this->assertStringContainsString('DTEND;TZID=Europe/Rome:20261216T111500', $ics);
    $this->assertStringContainsString('UID:appt-7@salonegiulia.it', $ics);
    $this->assertStringContainsString("\r\n", $ics);
}
public function test_whatsapp_link_uses_normalized_digits(): void {
    $url = WhatsAppLink::reminder($appt /* phone '+393331234567' */, 'Salone Giulia');
    $this->assertStringStartsWith('https://wa.me/393331234567?text=', $url);
    $this->assertStringContainsString(rawurlencode('martedì 16 dicembre 2026'), $url);
}
public function test_whatsapp_link_null_without_phone(): void {}

// NotificationServiceTest extends DbTestCase
public function test_confirmation_mail_to_customer_with_ics(): void {
    $svc->notify(Kind::BookingConfirmed, $appt);
    $this->assertSame('Prenotazione confermata – Salone Giulia', $mailer->sent[0]['subject']);
    $this->assertSame('appuntamento.ics', $mailer->sent[0]['attachments'][0]['name']);
}
public function test_no_customer_mail_when_send_emails_false(): void {}
public function test_salon_receives_new_booking_mail(): void {}
public function test_reminder_is_sent_once(): void { /* notify(Reminder) due volte → 1 messaggio */ }
public function test_mailer_failure_is_logged_not_thrown(): void {
    $mailer->failWith(new RuntimeException('SMTP down'));
    $svc->notify(Kind::BookingConfirmed, $appt); // non lancia
    $this->assertSame('failed', self::$db->value('SELECT status FROM notification_log'));
}
```

- [ ] **Step 2: Esegui e verifica che falliscano** — Run: `vendor/bin/phpunit --filter 'ItalianDate|IcsGenerator|WhatsAppLink|NotificationService'` — Expected: FAIL.
- [ ] **Step 3: Implementa** le classi e i template email (HTML semplice con tabella, colore `branding.color_primary`, versione testo).
- [ ] **Step 4: Esegui e verifica che passino** — Expected: PASS.
- [ ] **Step 5: Commit**

```bash
git add src/Notify src/Support templates/email tests/Support/ArrayMailer.php tests/Unit/Support tests/Unit/Notify tests/Integration/Notify
git commit -m "Notifiche email, file .ics e link WhatsApp"
```

---

### Task 9: Promemoria, cron e pseudo-cron

**Files:**
- Create: `src/Notify/ReminderScheduler.php`, `src/Notify/PseudoCron.php`, `bin/cron.php`
- Modify: `index.php` (aggancio pseudo-cron dopo l'invio della risposta)
- Test: `tests/Integration/Notify/ReminderSchedulerTest.php`, `tests/Integration/Notify/PseudoCronTest.php`

**Interfaces:**
- Consumes: `AppointmentRepository::dueForReminder`, `Notifier`, `Settings`, `Clock`.
- Produces:
  - `ReminderScheduler`: `__construct(AppointmentRepository, Notifier, Settings)`; `run(DateTimeImmutable $now): int` — chiede gli appuntamenti confermati con `send_emails = 1` e inizio tra `now` e `now + reminder_hours` e chiama `notify(Kind::Reminder, …)`; la deduplica la fa `NotificationService`. Restituisce quanti ne ha passati.
  - `PseudoCron`: `__construct(ReminderScheduler, Settings, string $lockFile, int $intervalSeconds = 300)`; `maybeRun(DateTimeImmutable $now): bool` — falso se `cron_last_run` è più recente dell'intervallo o se `flock(LOCK_EX | LOCK_NB)` sul file di lock fallisce; altrimenti aggiorna `cron_last_run` e chiama `run`.
  - `bin/cron.php`: solo da CLI; carica config, esegue `ReminderScheduler::run` e aggiorna `cron_last_run`.
  - In `index.php`, dopo `send()`: se `fastcgi_finish_request` esiste la chiama (il visitatore riceve la pagina subito), poi `PseudoCron::maybeRun`. Senza `fastcgi_finish_request` usa `ignore_user_abort(true)` e invia `Connection: close` con `Content-Length`, così il browser non aspetta.

- [ ] **Step 1: Scrivi i test che falliscono**

```php
public function test_sends_reminder_for_appointment_within_window(): void { /* now 16/12 10:00; appuntamento 17/12 09:00 → 1 */ }
public function test_skips_outside_window_cancelled_and_opted_out(): void { /* 17/12 11:00 (25h), cancellato, send_emails=0 → 0 email */ }
public function test_second_run_sends_nothing_new(): void { /* run due volte con NotificationService+ArrayMailer → 1 email */ }
public function test_pseudo_cron_skips_within_interval(): void { /* cron_last_run = now-60s → maybeRun false */ }
public function test_pseudo_cron_skips_when_lock_is_held(): void {
    $h = fopen($lock, 'c'); flock($h, LOCK_EX);
    $this->assertFalse($cron->maybeRun($now));
}
public function test_pseudo_cron_runs_and_records_time(): void {}
```

- [ ] **Step 2: Esegui e verifica che falliscano** — Run: `vendor/bin/phpunit --filter 'ReminderScheduler|PseudoCron'` — Expected: FAIL.
- [ ] **Step 3: Implementa.**
- [ ] **Step 4: Esegui e verifica che passino** — Expected: PASS. Poi `php bin/cron.php` con la config di sviluppo termina con codice 0.
- [ ] **Step 5: Commit**

```bash
git add src/Notify/ReminderScheduler.php src/Notify/PseudoCron.php bin/cron.php index.php tests/Integration/Notify
git commit -m "Promemoria con cron e pseudo-cron"
```

---

### Task 10: Sessioni, CSRF e accesso all'area riservata

**Files:**
- Create: `src/Security/Session.php`, `Csrf.php`, `Role.php`, `AdminUser.php`, `AdminAuth.php`, `TooManyAttempts.php`, `src/Web/AdminAuthController.php`, `templates/layout/admin.php`, `templates/admin/login.php`, `templates/admin/password-reset.php`, `templates/admin/reset.php`, `templates/email/password-reset.php`, `assets/css/base.css`, `assets/css/admin.css`
- Modify: `src/App.php` (rotte `/admin/login`, `/admin/logout`, `/admin/password-reset`, `/admin/reset`; middleware `requireAdmin(Role)`)
- Test: `tests/Unit/Security/CsrfTest.php`, `tests/Integration/Security/AdminAuthTest.php`

**Interfaces:**
- Produces:
  - `Session`: `start(bool $secure): void` (cookie `HttpOnly`, `SameSite=Lax`, `Secure` fuori da dev, durata e `gc_maxlifetime` di 43200 secondi, perché il tablet resta collegato tutta la giornata); `get(string $k, mixed $d = null)`, `set`, `remove`, `regenerate(): void`, `flash(string $k, ?string $msg = null): ?string`. In test si usa con un array in memoria (`Session::forTesting()`).
  - `Csrf`: `__construct(Session $s)`; `token(): string`; `check(?string $t): bool` (con `hash_equals`).
  - `enum Role: string { Owner='owner'; Installer='installer'; }`; `Role::allows(Role $required): bool` (Installer consente anche Owner).
  - `AdminUser` (readonly `int $id`, `string $email`, `Role $role`).
  - `AdminAuth`: `__construct(Database, Session, Mailer, View, InstallConfig, Clock)`; `attempt(string $email, string $password, string $ip): ?AdminUser` (lancia `TooManyAttempts` dopo 5 tentativi falliti per la stessa email negli ultimi 15 minuti, anche con la password giusta); `current(): ?AdminUser`; `logout(): void`; `createUser(string $email, string $password, Role $r): int` (password di almeno 10 caratteri, altrimenti `InvalidArgumentException`); `startReset(string $email): void` (token casuale da 32 byte, salvato come sha256, valido 1 ora; email con link `<base_url>/admin/reset?token=…`; email sconosciuta → nessun errore e nessuna email); `completeReset(string $token, string $newPassword): bool` (token monouso).
  - `App::requireAdmin(Request $r, Role $role): ?Response` → `null` se ok; per le pagine redirect a `/admin/login`, per `/admin/api/*` JSON 401; ruolo insufficiente → 403.

- [ ] **Step 1: Scrivi i test che falliscono**

```php
public function test_csrf_accepts_own_token_only(): void { /* check(token()) true; check('x') false; check(null) false */ }
public function test_login_success_and_failure(): void {}
public function test_lockout_after_five_failures_even_with_right_password(): void {
    for ($i = 0; $i < 5; $i++) $auth->attempt('t@x.it', 'sbagliata', '1.2.3.4');
    $this->expectException(TooManyAttempts::class);
    $auth->attempt('t@x.it', 'passwordgiusta1', '1.2.3.4');
}
public function test_lockout_expires_after_fifteen_minutes(): void { /* clock +16 min → login riuscito */ }
public function test_installer_role_allows_owner_pages_but_not_vice_versa(): void {}
public function test_reset_flow_is_single_use_and_expires(): void {
    // startReset invia 1 email con link; completeReset(token,'nuovapassword1') true; secondo uso false; token dopo 61 min false
}
public function test_reset_for_unknown_email_sends_nothing(): void {}
public function test_short_password_rejected(): void {}
```

- [ ] **Step 2: Esegui e verifica che falliscano** — Run: `vendor/bin/phpunit --filter 'CsrfTest|AdminAuthTest'` — Expected: FAIL.
- [ ] **Step 3: Implementa** classi, controller e template (pagina di login semplice con logo e colori del salone; messaggio di blocco `Troppi tentativi. Riprova tra 15 minuti.`; credenziali errate `Email o password non corretti.`).
- [ ] **Step 4: Esegui e verifica che passino** — Expected: PASS.
- [ ] **Step 5: Commit**

```bash
git add src/Security src/Web/AdminAuthController.php src/App.php templates/layout/admin.php templates/admin templates/email/password-reset.php assets/css tests/Unit/Security tests/Integration/Security
git commit -m "Sessioni, CSRF e accesso area riservata con ruoli"
```

---

### Task 11: Login cliente con Google

**Files:**
- Create: `src/Auth/HttpClient.php`, `CurlHttpClient.php`, `GoogleOAuthProvider.php`, `GoogleOAuth.php`, `FakeGoogleOAuth.php`, `GoogleAuthError.php`, `CustomerAuth.php`, `src/Web/GoogleAuthController.php`, `templates/booking/fake-google.php`, `tests/Support/FakeHttpClient.php`
- Modify: `src/App.php`
- Test: `tests/Unit/Auth/GoogleOAuthTest.php`, `tests/Integration/Web/GoogleAuthControllerTest.php`

**Interfaces:**
- Consumes: `CustomerRepository`, `GoogleIdentity` (Task 6), `Session` (Task 10).
- Produces:
  - `interface HttpClient { public function postForm(string $url, array $fields): array; public function getJson(string $url, array $headers = []): array; }` (risposta JSON decodificata; status ≥ 400 → `RuntimeException`).
  - `interface GoogleOAuthProvider { public function authorizationUrl(string $state): string; public function identityFromCode(string $code): GoogleIdentity; }`
  - `GoogleOAuth implements GoogleOAuthProvider`: `__construct(HttpClient, string $clientId, string $clientSecret, string $redirectUri)`. URL di autorizzazione `https://accounts.google.com/o/oauth2/v2/auth` con `client_id`, `redirect_uri`, `response_type=code`, `scope=openid email profile`, `state`, `prompt=select_account`. `identityFromCode`: POST `https://oauth2.googleapis.com/token` (`code`, `client_id`, `client_secret`, `redirect_uri`, `grant_type=authorization_code`), poi GET `https://openidconnect.googleapis.com/v1/userinfo` con `Authorization: Bearer <access_token>`; `email_verified` falso → `GoogleAuthError`.
  - `FakeGoogleOAuth implements GoogleOAuthProvider`: l'URL di autorizzazione punta a `/auth/google/callback?fake=1&state=…`, che mostra un modulo con email e nome; usato solo se `InstallConfig::isDev()` e `google.fake` sono entrambi veri.
  - `CustomerAuth`: `__construct(Session, CustomerRepository)`; `login(Customer $c): void` (rigenera la sessione); `current(): ?Customer`; `logout(): void`.
  - Rotte: GET `/auth/google?return=<percorso interno>` salva `state` (16 byte casuali) e percorso di ritorno, poi redirect a Google; GET `/auth/google/callback` verifica lo `state` (diverso → 400 con pagina `Accesso non riuscito, riprova.`), ottiene l'identità; cliente esistente con telefono → login e redirect al percorso di ritorno (predefinito `/account`); altrimenti salva l'identità in sessione (`pending_google`) e redirect a `/prenota/telefono`. POST `/auth/logout`. Il redirect URI registrato è `<base_url>/auth/google/callback`.

- [ ] **Step 1: Scrivi i test che falliscono**

```php
public function test_authorization_url_parameters(): void {
    parse_str(parse_url($g->authorizationUrl('st4te'), PHP_URL_QUERY), $q);
    $this->assertSame('openid email profile', $q['scope']);
    $this->assertSame('st4te', $q['state']);
    $this->assertSame('https://salone.test/auth/google/callback', $q['redirect_uri']);
}
public function test_identity_from_code_exchanges_and_reads_userinfo(): void {
    $http->queue(['access_token' => 'AT'], ['sub' => 'g-1', 'email' => 'a@b.it', 'name' => 'Anna', 'email_verified' => true]);
    $id = $g->identityFromCode('CODE');
    $this->assertSame('g-1', $id->sub);
    $this->assertSame('Bearer AT', $http->requests[1]['headers']['Authorization']);
}
public function test_unverified_email_rejected(): void { $this->expectException(GoogleAuthError::class); /* email_verified false */ }
public function test_callback_rejects_wrong_state(): void { /* status 400 */ }
public function test_callback_new_customer_goes_to_phone_step(): void { /* redirect /prenota/telefono */ }
public function test_callback_known_customer_is_logged_in(): void { /* redirect al return salvato */ }
public function test_fake_provider_ignored_in_production(): void { /* env prod + google.fake true → App usa GoogleOAuth */ }
```

- [ ] **Step 2: Esegui e verifica che falliscano** — Run: `vendor/bin/phpunit --filter 'GoogleOAuth|GoogleAuthController'` — Expected: FAIL.
- [ ] **Step 3: Implementa.**
- [ ] **Step 4: Esegui e verifica che passino** — Expected: PASS.
- [ ] **Step 5: Commit**

```bash
git add src/Auth src/Web/GoogleAuthController.php src/App.php templates/booking/fake-google.php tests/Support/FakeHttpClient.php tests/Unit/Auth tests/Integration/Web
git commit -m "Login cliente con Google"
```

---

### Task 12: Percorso di prenotazione (API e pagine)

**Files:**
- Create: `src/Web/BookingApiController.php`, `src/Web/BookingController.php`, `templates/layout/public.php` (completare: variabili CSS del brand), `templates/booking/page.php`, `phone.php`, `confirm.php`, `done.php`, `assets/js/booking.js`, `assets/css/public.css`, `tests/Support/WebTestCase.php`
- Modify: `src/App.php`
- Test: `tests/Integration/Web/BookingApiTest.php`, `tests/Integration/Web/BookingFlowTest.php`

**Interfaces:**
- Consumes: `BookingService`, `AvailabilityCalculator`, `DayContextLoader`, `CustomerAuth`, `CustomerRepository::registerGoogleCustomer`, `Csrf`.
- Produces:
  - `Tests\Support\WebTestCase extends DbTestCase`: `request(string $method, string $path, array $data = [], array $headers = []): Response` (passa da `App::handle` con sessione in memoria condivisa tra chiamate e `FixedClock`); `loginCustomer(Customer $c)`; `loginAdmin(Role $r)`; `csrf(): string`; `seedSalon(): array` (gli stessi dati del Task 7, restituisce gli id).
  - GET `/api/catalog` → `{"services":[{"id","category","name","durationMinutes","priceFrom","priceFromCents"}],"operators":[{"id","name","photo","serviceIds"}]}` (`priceFrom` in euro intero o null, `priceFromCents` in centesimi o null per il totale del widget; solo attivi).
  - GET `/api/days?services=1,2&operator=any|<id>&from=YYYY-MM-DD&days=14` → `{"days":[{"date":"2026-12-16","available":true}, …]}` (`days` massimo 31).
  - GET `/api/slots?services=1,2&operator=any|<id>&date=YYYY-MM-DD` → `{"slots":[{"start":"10:00","end":"11:15"}]}` (gli id degli operatori non sono esposti).
  - Parametri mancanti o servizi inesistenti/disattivati → 422 `{"error":"…"}`.
  - POST `/prenota/seleziona` (`services[]`, `operator`, `date`, `time`, `_csrf`) salva in sessione `pending_booking` = `['serviceIds'=>[…], 'operatorId'=>?int, 'start'=>'Y-m-d H:i']`; poi redirect: non loggato → `/auth/google?return=/prenota/conferma`; loggato senza telefono → `/prenota/telefono`; altrimenti `/prenota/conferma`.
  - GET/POST `/prenota/telefono`: campi `phone` e `privacy` (checkbox con link a `/privacy`); errori `Inserisci un numero di telefono valido.` e `Per prenotare devi accettare l'informativa privacy.`; al successo `registerGoogleCustomer`, login, redirect `/prenota/conferma`.
  - GET `/prenota/conferma`: riepilogo (servizi, durata totale, prezzo indicativo totale "da X €", operatore o "Nessuna preferenza", data lunga e ora); POST prenota con `BookingService::bookOnline` e redirect `/prenota/fatto/<id>`; su `SlotUnavailable` redirect `/prenota?ripristina=1` con flash `L'orario scelto non è più disponibile, scegline un altro.` mantenendo servizi e operatore in `pending_booking` (senza data e ora).
  - GET `/prenota/fatto/{id}` (solo il proprietario): messaggio `Prenotazione confermata`, riepilogo, pulsante `Aggiungi al calendario` (link `.ics` del Task 13), link `Le mie prenotazioni`.
  - `booking.js`: tre passi nella stessa pagina. 1) servizi a scelta multipla raggruppati per categoria, barra fissa in basso con durata e prezzo totali e pulsante `Avanti`; 2) operatori capaci di tutti i servizi scelti (calcolati in JS da `serviceIds`) più `Nessuna preferenza`; 3) striscia di 14 giorni (giorni non disponibili disattivati, frecce per i 14 successivi fino alla finestra massima) e pulsanti degli orari. Il pulsante finale `Continua con Google` (o `Conferma` se già loggato) invia il form a `/prenota/seleziona`. Con `?ripristina=1` la pagina riparte dal passo 3 con la selezione salvata. Bersagli al tocco di almeno 44 px, pensata per larghezza 360 px.

- [ ] **Step 1: Scrivi i test che falliscono**

```php
public function test_catalog_lists_active_only(): void {}
public function test_slots_for_specific_operator(): void {
    $r = $this->request('GET', "/api/slots?services=$taglio&operator=$giulia&date=2026-12-16");
    $this->assertSame('09:00', json_decode($r->body, true)['slots'][0]['start']);
}
public function test_slots_any_operator_merges(): void {}
public function test_days_marks_closed_weekday_unavailable(): void { /* lunedì 2026-12-21 available false */ }
public function test_invalid_services_return_422(): void {}
public function test_selection_without_login_redirects_to_google(): void {
    $r = $this->request('POST', '/prenota/seleziona', [...sel, '_csrf' => $this->csrf()]);
    $this->assertSame('/auth/google?return=/prenota/conferma', $r->headers['Location']);
}
public function test_selection_without_csrf_is_rejected(): void { /* 403 */ }
public function test_phone_step_validation_messages(): void {}
public function test_confirm_creates_appointment_and_clears_pending(): void {}
public function test_confirm_when_slot_taken_returns_to_choice_with_selection_kept(): void {
    // tra seleziona e conferma un altro prenota lo stesso slot
    $r = $this->request('POST', '/prenota/conferma', ['_csrf' => $this->csrf()]);
    $this->assertSame('/prenota?ripristina=1', $r->headers['Location']);
    $page = $this->request('GET', '/prenota?ripristina=1');
    $this->assertStringContainsString("L'orario scelto non è più disponibile, scegline un altro.", $page->body);
    $this->assertSame([$taglio], $this->session()->get('pending_booking')['serviceIds']);
}
public function test_done_page_only_for_owner_customer(): void { /* altro cliente → 404 */ }
```

- [ ] **Step 2: Esegui e verifica che falliscano** — Run: `vendor/bin/phpunit --filter 'BookingApiTest|BookingFlowTest'` — Expected: FAIL.
- [ ] **Step 3: Implementa** controller, template, JS e CSS.
- [ ] **Step 4: Esegui e verifica che passino** — Expected: PASS. Poi verifica manuale: `php bin/dev-config.php && php bin/dev-seed.php && php -S 127.0.0.1:8080 index.php` (gli script arrivano nel Task 18; se non ci sono ancora, rimanda questa verifica al Task 18), apri `/prenota` a 360 px di larghezza e prenota con il login finto.
- [ ] **Step 5: Commit**

```bash
git add src/Web/BookingApiController.php src/Web/BookingController.php src/App.php templates/layout/public.php templates/booking assets/js/booking.js assets/css/public.css tests/Support/WebTestCase.php tests/Integration/Web
git commit -m "Percorso di prenotazione cliente"
```

---

### Task 13: Area cliente e informativa privacy

**Files:**
- Create: `src/Web/AccountController.php`, `src/Web/PrivacyController.php`, `templates/account/index.php`, `templates/privacy.php`, `templates/email/data-deletion-request.php`
- Modify: `src/App.php`
- Test: `tests/Integration/Web/AccountTest.php`

**Interfaces:**
- Consumes: `CustomerAuth`, `AppointmentRepository::upcomingForCustomer`, `BookingService::cancelByCustomer`, `IcsGenerator`, `Mailer`.
- Produces:
  - GET `/account`: non loggato → redirect `/auth/google?return=/account`. Elenco degli appuntamenti futuri con data lunga, ora, servizi, link `Aggiungi al calendario`; pulsante `Disdici` se mancano almeno `cancel_deadline_hours` ore, altrimenti il testo `Per disdire chiama il <salon_phone>` con link `tel:`. In fondo: `Esci` e `Chiedi la cancellazione dei tuoi dati`.
  - POST `/account/appuntamenti/{id}/disdici` → flash `Prenotazione disdetta.` oppure, su `CancellationTooLate`, `Mancano meno di <N> ore: per disdire chiama il salone.`; su `NotFound` 404.
  - GET `/account/appuntamenti/{id}.ics` → `Content-Type: text/calendar; charset=utf-8`, `Content-Disposition: attachment; filename="appuntamento.ics"`; solo il proprietario, altrimenti 404.
  - POST `/account/richiesta-cancellazione` → email al salone (oggetto `Richiesta cancellazione dati: <nome>`, con nome, email, telefono del cliente) e flash `Richiesta inviata al salone. Ti contatterà per conferma.`
  - GET `/privacy`: informativa modello con titolare = `legal_name`, `vat_number`, `salon_address`, `salon_email`; dati trattati (nome, email, telefono, appuntamenti), finalità (gestione appuntamenti e promemoria), base giuridica (esecuzione del servizio richiesto), conservazione, diritti dell'interessato, servizi esterni (Google per l'accesso). Il testo porta in testa un commento HTML `<!-- Modello da far verificare a un consulente privacy -->`.

- [ ] **Step 1: Scrivi i test che falliscono**

```php
public function test_account_requires_login(): void {}
public function test_lists_only_own_future_appointments(): void {}
public function test_cancel_button_hidden_inside_deadline(): void { /* appuntamento tra 23h → testo "Per disdire chiama il" */ }
public function test_cancel_inside_deadline_is_rejected(): void {}
public function test_ics_download_headers_and_ownership(): void {}
public function test_deletion_request_emails_salon(): void {}
public function test_privacy_page_shows_salon_legal_data(): void {}
```

- [ ] **Step 2: Esegui e verifica che falliscano** — Run: `vendor/bin/phpunit --filter AccountTest` — Expected: FAIL.
- [ ] **Step 3: Implementa.**
- [ ] **Step 4: Esegui e verifica che passino** — Expected: PASS.
- [ ] **Step 5: Commit**

```bash
git add src/Web/AccountController.php src/Web/PrivacyController.php src/App.php templates/account templates/privacy.php templates/email/data-deletion-request.php tests/Integration/Web/AccountTest.php
git commit -m "Area cliente, disdetta, file calendario e informativa privacy"
```

---

### Task 14: Agenda del titolare

**Files:**
- Create: `src/Web/AdminAgendaController.php`, `templates/admin/agenda.php`, `assets/js/agenda.js`
- Modify: `src/App.php`, `assets/css/admin.css`
- Test: `tests/Integration/Web/AdminAgendaTest.php`

**Interfaces:**
- Consumes: `BookingService` (`createManual`, `updateBySalon`, `cancelBySalon`), `AppointmentRepository::forDay`, `ScheduleRepository` (chiusure come blocchi), `OperatorRepository`, `CustomerRepository::search`, `WhatsAppLink`, `Notifier`, `App::requireAdmin(…, Role::Owner)`.
- Produces:
  - GET `/admin` → pagina agenda (giorno da `?date=`, predefinito oggi).
  - GET `/admin/api/day?date=YYYY-MM-DD` → `{"date","operators":[{"id","name"}],"range":{"start":"09:00","end":"19:00"} (minimo e massimo degli orari del giorno, 09:00–19:00 se chiuso),"appointments":[{"id","operatorId","start":"10:00","end":"10:45","customerName","phone","email","services":[{"id","name"}],"source","notes","sendEmails","whatsappUrl","outsideShift"}],"blocks":[{"id","operatorId","start","end","reason"}]}`. `outsideShift` è vero se l'appuntamento esce dal turno attuale dell'operatore (per esempio dopo una modifica dei turni): l'appuntamento resta visibile e segnalato.
  - POST `/admin/api/appointments` (JSON: `operatorId`, `serviceIds`, `date`, `time`, `durationMinutes` opzionale, `customerName`, `phone`, `email`, `sendEmails`, `notes`, `force`; header `X-CSRF-Token`) → 201 con l'appuntamento; 409 `{"conflicts":[{"id","customerName","start","end"}]}`; 422 `{"errors":{"campo":"messaggio"}}` (`customerName` obbligatorio: `Inserisci il nome del cliente.`; almeno un servizio: `Scegli almeno un servizio.`; telefono non valido: `Numero di telefono non valido.`). Se `sendEmails` e c'è un'email, notifica `BookingConfirmed`.
  - PUT `/admin/api/appointments/{id}` (stesso corpo) → 200 / 409 / 422; DELETE `/admin/api/appointments/{id}` → 204.
  - POST `/admin/api/blocks` (`operatorId` o null, `date`, `start`, `end`, `reason`) → 201; DELETE `/admin/api/blocks/{id}` → 204. I blocchi sono righe di `closures`.
  - GET `/admin/api/customers?q=` → `{"customers":[{"id","name","phone","email"}]}` (massimo 10, `q` di almeno 2 caratteri).
  - Senza login → 401 JSON; senza CSRF → 403.
  - `agenda.js`: colonne per operatore, righe da 15 minuti tra `range.start` e `range.end`, appuntamenti posizionati per orario con etichetta `web` se `source = web`, blocchi in grigio. Barra in alto: `◀`, `Oggi`, `▶`, selettore data. Tocco su spazio libero → scheda modale (servizi come pulsanti multi-selezione, durata calcolata e modificabile, nome con suggerimenti da `/admin/api/customers` che compilano telefono ed email, telefono, email, casella `Invia email al cliente` spuntata quando c'è un'email, note, `Salva`). Tocco su appuntamento → stessa scheda in modifica, con `Annulla appuntamento` e `Invia promemoria WhatsApp` (apre `whatsappUrl` in una nuova scheda) se c'è un telefono. Risposta 409 → conferma `Si sovrappone a <nome> <inizio>–<fine>. Inserire comunque?` e, se confermato, rinvio con `force: true`. Pulsante `Blocca fascia` nella barra. Bersagli al tocco di almeno 44 px, nessun menu nascosto.

- [ ] **Step 1: Scrivi i test che falliscono**

```php
public function test_day_requires_owner_login(): void { /* 401 */ }
public function test_day_lists_appointments_and_blocks(): void { /* esclude i cancellati; web ha source "web" */ }
public function test_day_flags_appointment_outside_current_shift(): void { /* turno ridotto dopo la prenotazione → outsideShift true */ }
public function test_create_overlap_returns_409_then_force_creates(): void {}
public function test_create_validation_errors(): void {}
public function test_create_without_csrf_is_forbidden(): void {}
public function test_create_with_email_sends_confirmation(): void { /* SpyNotifier riceve BookingConfirmed */ }
public function test_update_web_appointment_notifies_customer(): void {}
public function test_whatsapp_url_present_with_phone(): void {}
public function test_customer_search_suggests_by_name(): void {}
public function test_block_creation_hides_slots_from_public_api(): void { /* blocco 10-11 → /api/slots non offre 10:00 */ }
```

- [ ] **Step 2: Esegui e verifica che falliscano** — Run: `vendor/bin/phpunit --filter AdminAgendaTest` — Expected: FAIL.
- [ ] **Step 3: Implementa** controller, template, JS e CSS.
- [ ] **Step 4: Esegui e verifica che passino** — Expected: PASS.
- [ ] **Step 5: Commit**

```bash
git add src/Web/AdminAgendaController.php src/App.php templates/admin/agenda.php assets/js/agenda.js assets/css/admin.css tests/Integration/Web/AdminAgendaTest.php
git commit -m "Agenda del titolare con inserimento manuale e blocchi"
```

---

### Task 15: Impostazioni del titolare

**Files:**
- Create: `src/Web/AdminSettingsController.php`, `src/Web/MediaController.php`, `src/Support/Uploads.php`, `templates/admin/settings/services.php`, `operators.php`, `hours.php`, `closures.php`, `rules.php`, `showcase.php`
- Modify: `src/App.php`, `templates/layout/admin.php` (menu: Agenda, Servizi, Operatori, Orari, Chiusure, Regole, Vetrina, e Tecnico solo per installer)
- Test: `tests/Integration/Web/AdminSettingsTest.php`, `tests/Unit/Support/UploadsTest.php`

**Interfaces:**
- Consumes: repository dei Task 3 e 5.
- Produces:
  - Pagine GET/POST `/admin/impostazioni/{servizi,operatori,orari,chiusure,regole,vetrina}` (ruolo owner), form classici con `_csrf`, flash `Modifiche salvate.` al successo, errori accanto ai campi.
  - Regole di validazione (messaggi esatti):
    - servizio: nome obbligatorio (`Inserisci il nome.`); durata multiplo di 5 tra 5 e 480 (`La durata deve essere tra 5 e 480 minuti, a passi di 5.`); prezzo vuoto o ≥ 0. Nessuna cancellazione: solo `Disattiva`/`Riattiva`.
    - operatore: nome obbligatorio; almeno un servizio (`Scegli almeno un servizio.`); turni con inizio < fine (`L'orario di fine deve essere dopo l'inizio.`), senza sovrapposizioni nello stesso giorno (`Le fasce dello stesso giorno si sovrappongono.`), dentro gli orari del salone (`Il turno deve stare dentro gli orari del salone.`). Foto facoltativa. Solo `Disattiva`/`Riattiva`.
    - orari del salone: fino a 3 fasce per giorno, stesse regole su inizio/fine e sovrapposizioni.
    - chiusure: dal giorno/ora al giorno/ora, tutto il salone o un operatore, motivo facoltativo; fine dopo inizio. Elenco delle chiusure future con `Elimina`.
    - regole: griglia in {5, 10, 15, 20, 30, 60}; anticipo minimo 0–2880 minuti; finestra 1–365 giorni; disdetta 0–168 ore; promemoria 1–72 ore.
    - vetrina: descrizione (massimo 1000 caratteri), indirizzo, telefono, WhatsApp, email del salone, link Instagram (deve iniziare con `https://`), ragione sociale, partita IVA, foto principale.
  - `Uploads::store(array $file, string $dir, array $allowedMime = ['image/jpeg','image/png','image/webp'], int $maxBytes = 5242880): string` → nome file casuale (`bin2hex(random_bytes(16))` + estensione dal MIME reale letto con `finfo`); MIME non ammesso → `Formato non supportato: usa JPG, PNG o WebP.`; troppo grande → `Il file supera 5 MB.`
  - GET `/media/{name}` → serve il file da `data/uploads/` solo se il nome è esadecimale con estensione ammessa, con `Content-Type` corretto e `Cache-Control: public, max-age=604800`.

- [ ] **Step 1: Scrivi i test che falliscono**

```php
public function test_service_validation_messages(): void {}
public function test_deactivated_service_keeps_existing_appointments_visible(): void {
    // appuntamento con "Colore"; disattiva Colore; /admin/api/day mostra ancora services[0].name === 'Colore'
    // e /api/catalog non lo elenca più
}
public function test_deactivated_operator_keeps_appointments_and_leaves_public_catalog(): void {}
public function test_shift_outside_opening_rejected(): void {}
public function test_overlapping_ranges_rejected(): void {}
public function test_rules_bounds(): void { /* griglia 7 rifiutata; 15 salvata */ }
public function test_showcase_texts_saved(): void {}
public function test_media_serves_only_safe_names(): void { /* '../config.php' → 404 */ }
// UploadsTest
public function test_rejects_non_image(): void {}
public function test_rejects_oversized(): void {}
public function test_stores_with_random_name(): void {}
```

- [ ] **Step 2: Esegui e verifica che falliscano** — Run: `vendor/bin/phpunit --filter 'AdminSettingsTest|UploadsTest'` — Expected: FAIL.
- [ ] **Step 3: Implementa.**
- [ ] **Step 4: Esegui e verifica che passino** — Expected: PASS.
- [ ] **Step 5: Commit**

```bash
git add src/Web/AdminSettingsController.php src/Web/MediaController.php src/Support/Uploads.php src/App.php templates/admin tests/Integration/Web/AdminSettingsTest.php tests/Unit/Support/UploadsTest.php
git commit -m "Impostazioni del titolare: servizi, operatori, orari, chiusure, regole, vetrina"
```

---

### Task 16: Pagina vetrina

**Files:**
- Create: `src/Web/ShowcaseController.php`, `templates/showcase/home.php`, `templates/partials/theme.php`
- Modify: `src/App.php`, `assets/css/public.css`, `templates/layout/public.php`
- Test: `tests/Integration/Web/ShowcaseTest.php`

**Interfaces:**
- Consumes: `ServiceRepository::findActive`, `OperatorRepository::findActive`, `ScheduleRepository`, `Settings`, `InstallConfig` (branding).
- Produces:
  - GET `/` con, nell'ordine: intestazione (logo da `/media/<branding.logo>`, nome); foto principale; pulsante `Prenota ora` verso `/prenota`, fisso in basso su telefono; descrizione; servizi per categoria con `da <N> €` (senza prezzo se null) e durata; team (solo se ci sono operatori con foto); orari da lunedì a domenica (`Chiuso` per i giorni senza fasce, più fasce separate da ` · `); avviso delle chiusure del salone nei prossimi 30 giorni (`Chiuso dal <data lunga> al <data lunga>` o `Chiuso <data lunga>` per un giorno solo, con il motivo se c'è); indirizzo con link `https://www.google.com/maps/search/?api=1&query=<indirizzo urlencoded>` (`Apri in Google Maps`); link `tel:`, WhatsApp (`https://wa.me/<cifre>`), Instagram; piè di pagina con ragione sociale, partita IVA, `Privacy`, `Area riservata` (`/admin`).
  - `templates/partials/theme.php` stampa `<style>:root{--color-primary:…;--color-accent:…;--font-body:…}</style>` usato dalla vetrina, dalle pagine di prenotazione, dall'area cliente e dal login; i colori vengono validati come `#rrggbb` (altrimenti valori predefiniti `#1f2937` e `#d4a373`). Font: `moderno` = `system-ui, -apple-system, "Segoe UI", Roboto, sans-serif`; `elegante` = `Georgia, "Times New Roman", serif`; `classico` = `"Palatino Linotype", Palatino, "Book Antiqua", serif` (solo font di sistema, nessun font remoto).
  - Meta: `<title><salone> – Prenota online</title>`, `meta description` dalla descrizione (primi 155 caratteri), Open Graph `og:title`, `og:description`, `og:image` (foto principale).

- [ ] **Step 1: Scrivi i test che falliscono**

```php
public function test_lists_services_with_prices(): void { /* contiene 'Taglio donna' e 'da 25 €' */ }
public function test_hours_show_closed_days(): void { /* 'Lunedì' seguito da 'Chiuso' */ }
public function test_closure_banner_within_30_days_only(): void { /* chiusura tra 10 giorni visibile, tra 40 no */ }
public function test_theme_uses_configured_color_and_rejects_invalid(): void {
    // branding.color_primary '#aa0000' → '--color-primary:#aa0000'; 'red;}' → '--color-primary:#1f2937'
}
public function test_no_third_party_embeds(): void {
    $html = $this->request('GET', '/')->body;
    $this->assertStringNotContainsString('<iframe', $html);
    $this->assertDoesNotMatchRegularExpression('#<(script|link)[^>]+(src|href)="https?://#', $html);
}
public function test_book_now_links_to_booking(): void {}
```

- [ ] **Step 2: Esegui e verifica che falliscano** — Run: `vendor/bin/phpunit --filter ShowcaseTest` — Expected: FAIL.
- [ ] **Step 3: Implementa.**
- [ ] **Step 4: Esegui e verifica che passino** — Expected: PASS.
- [ ] **Step 5: Commit**

```bash
git add src/Web/ShowcaseController.php src/App.php templates/showcase templates/partials templates/layout/public.php assets/css/public.css tests/Integration/Web/ShowcaseTest.php
git commit -m "Pagina vetrina brandizzata"
```

---

### Task 17: Installazione guidata, sezione tecnica, pacchetto di rilascio e guide

**Files:**
- Create: `src/Web/InstallController.php`, `src/Install/RequirementsChecker.php`, `src/Web/AdminTechController.php`, `templates/install/*.php`, `templates/admin/tech.php`, `bin/build-release.sh`, `docs/guida-installazione.md`, `docs/modello-nomina-responsabile.md`
- Modify: `src/App.php`
- Test: `tests/Integration/Web/InstallTest.php`, `tests/Integration/Web/AdminTechTest.php`

**Interfaces:**
- Consumes: `InstallConfig::write`, `Migrator`, `AdminAuth::createUser`, `Uploads`, `SmtpMailer`.
- Produces:
  - `RequirementsChecker::check(): array` di `['label'=>…, 'ok'=>bool, 'hint'=>…]`: PHP ≥ 8.1, estensioni `pdo_mysql`, `openssl`, `mbstring`, `curl`, `fileinfo`, cartella `data/` scrivibile, `mod_rewrite` attivo (verificato con una richiesta a `/install/rewrite-check`). Iniettabile per i test.
  - `/install` (solo se `!isInstalled()`, altrimenti 404), passi con stato in sessione e la scrittura di `data/config.php` solo all'ultimo:
    1. requisiti (blocca se qualcosa manca);
    2. database: host, nome, utente, password → prova di connessione (`Connessione al database non riuscita: <messaggio>`), poi migrazioni;
    3. account: email e password dell'installatore e del titolare (almeno 10 caratteri);
    4. salone: nome, colore principale, colore d'accento, font (Moderno, Elegante, Classico), logo, indirizzo del sito (`app.base_url`), fuso orario (predefinito `Europe/Rome`);
    5. email: host, porta, sicurezza, utente, password, mittente; pulsante `Invia email di prova` (all'email dell'installatore);
    6. Google: `client_id` e `client_secret`, con il redirect URI da copiare `<base_url>/auth/google/callback` e il rimando alla guida;
    7. riepilogo e cron: mostra il comando `php <percorso>/bin/cron.php` da pianificare ogni 15 minuti e spiega che senza cron i promemoria partono comunque con le visite al sito; `Completa installazione` scrive la config (genera `app.secret` con `bin2hex(random_bytes(32))`, `app.env = 'prod'`) e porta a `/admin/login`.
  - `/admin/tecnico` (ruolo installer; owner → 403): stessi campi dei passi 4–6 modificabili, `Invia email di prova`, versione installata (da `VERSION`) e versione del database (ultima riga di `schema_migrations`). Al salvataggio riscrive `data/config.php` preservando le chiavi non mostrate.
  - `bin/build-release.sh`: copia il progetto in una cartella temporanea, `composer install --no-dev --optimize-autoloader`, crea `dist/app-booking-<VERSION>.zip` escludendo `tests/`, `docs/superpowers/`, `data/`, `dist/`, `.git*`, `bin/dev-*`, `phpunit.xml`, `node_modules/`; include una cartella `data/` vuota con un `.htaccess` `Require all denied`.
  - `docs/guida-installazione.md` (per l'installatore, in italiano, passo passo): acquisto di dominio e hosting a nome del salone su Aruba o Hostinger (piano Linux con PHP e MySQL), creazione del database dal pannello, SSL gratuito, DNS (sottodominio o cartella), caricamento dello zip via FTP o file manager, procedura `/install`, creazione del progetto Google Cloud a nome del salone (schermata di consenso esterna, nome e logo del salone, dominio autorizzato, solo `openid email profile`, client OAuth "Applicazione web" con il redirect URI, pubblicazione dell'app), casella email del salone per l'SMTP con i parametri tipici di Aruba e Hostinger, pianificazione del cron dal pannello (con la nota che su alcuni piani Aruba può mancare e allora basta lo pseudo-cron), primi passi del titolare (servizi, operatori, orari), aggiornamento a una nuova versione.
  - `docs/modello-nomina-responsabile.md`: bozza di nomina a responsabile del trattamento (art. 28 GDPR) tra salone (titolare) e installatore (responsabile), con oggetto, durata, natura e finalità, tipi di dati, obblighi del responsabile, sub-responsabili (fornitore di hosting), misure di sicurezza, fine del trattamento. In testa: `Bozza da far verificare a un consulente legale prima dell'uso.`

- [ ] **Step 1: Scrivi i test che falliscono**

```php
public function test_install_unavailable_once_installed(): void { /* 404 */ }
public function test_requirements_block_when_extension_missing(): void { /* checker finto con pdo_mysql ko → niente pulsante Avanti */ }
public function test_bad_database_credentials_show_error(): void {}
public function test_full_wizard_writes_config_and_creates_users(): void {
    // percorre i 7 passi con il database di test e un mailer finto
    $c = InstallConfig::load($tmpConfig);
    $this->assertTrue($c->isInstalled());
    $this->assertSame(64, strlen($c->get('app.secret')));
    $this->assertSame('prod', $c->get('app.env'));
    $this->assertSame(['installer', 'owner'], array_column(self::$db->all('SELECT role FROM admin_users ORDER BY role'), 'role'));
}
public function test_tech_page_forbidden_for_owner(): void { /* 403 */ }
public function test_tech_save_preserves_hidden_keys(): void { /* db.pass invariato dopo il salvataggio del branding */ }
```

- [ ] **Step 2: Esegui e verifica che falliscano** — Run: `vendor/bin/phpunit --filter 'InstallTest|AdminTechTest'` — Expected: FAIL.
- [ ] **Step 3: Implementa** controller, template, script e i due documenti.
- [ ] **Step 4: Esegui e verifica che passino** — Expected: PASS. Poi `bash bin/build-release.sh && unzip -l dist/app-booking-0.1.0.zip | grep -E 'vendor/phpmailer|tests/|phpunit'`: compare `vendor/phpmailer`, non compaiono `tests/` né `phpunit`.
- [ ] **Step 5: Commit**

```bash
git add src/Web/InstallController.php src/Install src/Web/AdminTechController.php src/App.php templates/install templates/admin/tech.php bin/build-release.sh docs/guida-installazione.md docs/modello-nomina-responsabile.md tests/Integration/Web/InstallTest.php tests/Integration/Web/AdminTechTest.php
git commit -m "Installazione guidata, sezione tecnica, pacchetto di rilascio e guide"
```

---

### Task 18: Ambiente di sviluppo e prova end-to-end

**Files:**
- Create: `bin/dev-config.php`, `bin/dev-seed.php`, `tests/e2e/smoke.mjs`
- Modify: `README.md`
- Test: `tests/e2e/smoke.mjs`

**Interfaces:**
- Consumes: tutto il resto.
- Produces:
  - `bin/dev-config.php`: scrive `data/config.php` con `app.env = 'dev'`, `google.fake = true`, database `booking_dev` locale, SMTP che scrive su file (`smtp.host = 'file'` → `SmtpMailer` salva le email in `data/mail/*.eml` quando l'host è `file`, solo in dev), `app.base_url = 'http://127.0.0.1:8080'`, branding di esempio `Salone Giulia`.
  - `bin/dev-seed.php`: migra `booking_dev`, crea `installer@example.test` e `titolare@example.test` con password `password-dev-1`, gli orari mar–sab 09:00–12:30 e 14:30–19:00, i servizi (Taglio donna 45′ da 25 €, Taglio uomo 30′ da 18 €, Piega 30′ da 18 €, Colore 90′ da 50 €, Meches 120′ da 70 €), gli operatori Giulia (tutti) e Marco (tagli e piega) con i turni uguali agli orari, e i testi della vetrina.
  - `tests/e2e/smoke.mjs` (Node con `require('playwright')` già presente; server avviato a parte su 127.0.0.1:8080):
    1. viewport telefono (iPhone 13): `/` → `Prenota ora` → `Taglio donna` + `Piega` → `Avanti` → `Nessuna preferenza` → primo giorno disponibile → primo orario → `Continua con Google` → login finto con `anna@example.test` → telefono `333 123 4567` + privacy → `Conferma` → la pagina contiene `Prenotazione confermata`; screenshot `tests/e2e/screenshots/prenotazione.png`.
    2. viewport tablet (iPad gen 7): login `titolare@example.test` → l'agenda del giorno prenotato mostra `Anna` con l'etichetta `web` → inserimento manuale sullo stesso operatore e orario → compare la conferma di sovrapposizione → `OK` → l'appuntamento compare; screenshot `tests/e2e/screenshots/agenda.png`.
    3. in `data/mail/` c'è una email con oggetto `Prenotazione confermata – Salone Giulia`.
    Esce con codice diverso da 0 al primo passo fallito.

- [ ] **Step 1: Scrivi lo script end-to-end** con i passi sopra.
- [ ] **Step 2: Eseguilo e verifica che fallisca** prima di avere gli script di sviluppo — Run: `node tests/e2e/smoke.mjs` — Expected: FAIL (server non raggiungibile o dati mancanti).
- [ ] **Step 3: Implementa** `dev-config.php`, `dev-seed.php`, la modalità `file` di `SmtpMailer` (solo con `app.env = 'dev'`) e aggiorna il README con la sequenza di avvio.
- [ ] **Step 4: Esegui l'intera verifica**

Run:
```bash
bash bin/dev-db.sh && php bin/dev-config.php && php bin/dev-seed.php
php -S 127.0.0.1:8080 index.php &   # in background
node tests/e2e/smoke.mjs
vendor/bin/phpunit
```
Expected: lo smoke test stampa `OK` per i tre passi ed esce con 0; PHPUnit tutto verde. Guarda i due screenshot per un controllo visivo su telefono e tablet.

- [ ] **Step 5: Commit**

```bash
git add bin/dev-config.php bin/dev-seed.php tests/e2e/smoke.mjs README.md src/Notify/SmtpMailer.php
git commit -m "Ambiente di sviluppo, dati di esempio e prova end-to-end"
```
