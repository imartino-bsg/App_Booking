<?php

declare(strict_types=1);

namespace App;

use App\Auth\CurlHttpClient;
use App\Auth\CustomerAuth;
use App\Auth\FakeGoogleOAuth;
use App\Auth\GoogleOAuth;
use App\Auth\GoogleOAuthProvider;
use App\Auth\HttpClient;
use App\Availability\AvailabilityCalculator;
use App\Booking\AppointmentRepository;
use App\Booking\BookingService;
use App\Catalog\OperatorRepository;
use App\Catalog\ServiceRepository;
use App\Customers\CustomerRepository;
use App\Config\InstallConfig;
use App\Config\Settings;
use App\Db\Database;
use App\Db\Migrator;
use App\Http\ErrorPage;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Install\RequirementsChecker;
use App\Notify\DeferredNotifier;
use App\Notify\EmailChannel;
use App\Notify\Mailer;
use App\Notify\IcsGenerator;
use App\Notify\MessageFactory;
use App\Notify\NotificationLog;
use App\Notify\NotificationService;
use App\Notify\Notifier;
use App\Notify\PseudoCron;
use App\Notify\ReminderScheduler;
use App\Notify\SmtpMailer;
use App\Schedule\DayContextLoader;
use App\Schedule\ScheduleRepository;
use App\Security\AdminAuth;
use App\Security\Csrf;
use App\Security\Role;
use App\Security\Session;
use App\Support\AfterResponse;
use App\Support\Branding;
use App\Support\Uploads;
use App\Web\AccountController;
use App\Web\AdminAgendaController;
use App\Web\AdminAuthController;
use App\Web\AdminSettingsController;
use App\Web\AdminTechController;
use App\Web\BookingApiController;
use App\Web\BookingController;
use App\Web\CatalogSelection;
use App\Web\ErrorResponses;
use App\Web\GoogleAuthController;
use App\Web\InstallController;
use App\Web\MediaController;
use App\Web\PrivacyController;
use App\Web\ShowcaseController;
use Closure;
use RuntimeException;

final class App
{
    private Router $router;
    private View $view;
    private ?Database $db = null;
    /** @var array<string,object> servizi costruiti alla prima richiesta */
    private array $services = [];
    private readonly string $basePath;
    /** @var list<string>|null migrazioni in sospeso, calcolate al massimo una volta per richiesta */
    private ?array $pendingMigrations = null;

    public function __construct(
        private readonly InstallConfig $config,
        private readonly string $root = __DIR__ . '/..',
    ) {
        date_default_timezone_set((string) $config->get('app.timezone', 'Europe/Rome'));
        $this->basePath = Request::basePath((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
        $this->view = new View($this->root . '/templates', [
            'basePath' => $this->basePath,
            // letto da layout/admin per l'avviso "aggiornamento del database in sospeso"
            'pendingMigrations' => fn (): array => $this->pendingMigrations(),
        ]);
        $this->router = new Router(
            fn (Request $r): Response => $this->errors()->notFound(ErrorPage::isApi($r->path)),
            fn (Request $r): Response => $this->errors()->methodNotAllowed(ErrorPage::isApi($r->path)),
        );
        $this->registerRoutes();
    }

    public function router(): Router
    {
        return $this->router;
    }

    public function config(): InstallConfig
    {
        return $this->config;
    }

    public function view(): View
    {
        return $this->view;
    }

    public function basePath(): string
    {
        return $this->basePath;
    }

    /** Connessione al database, aperta solo alla prima richiesta; richiede l'app installata. */
    public function db(): Database
    {
        if (!$this->config->isInstalled()) {
            throw new RuntimeException('Applicazione non installata: database non disponibile.');
        }

        return $this->db ??= Database::connect(
            (string) $this->config->get('db.dsn'),
            (string) $this->config->get('db.user', ''),
            (string) $this->config->get('db.pass', ''),
        );
    }

    public function settings(): Settings
    {
        return $this->service('settings', fn () => new Settings($this->db()));
    }

    public function clock(): Clock
    {
        return $this->service('clock', fn () => new SystemClock((string) $this->config->get('app.timezone', 'Europe/Rome')));
    }

    public function appointments(): AppointmentRepository
    {
        return $this->service('appointments', fn () => new AppointmentRepository($this->db()));
    }

    public function branding(): Branding
    {
        return $this->service('branding', fn () => new Branding($this->config));
    }

    public function mailer(): Mailer
    {
        return $this->service('mailer', fn () => new SmtpMailer($this->config, $this->dataDir() . '/mail'));
    }

    /**
     * Mailer costruito da una configurazione SMTP qualsiasi (non quella salvata): serve all'email di prova
     * della procedura guidata e della sezione tecnica, prima che i valori siano salvati.
     * @return Closure(array<string,mixed>):Mailer
     */
    public function mailerFactory(): Closure
    {
        return $this->service('mailerFactory', fn () => fn (array $smtp): Mailer => new SmtpMailer(
            InstallConfig::fromArray(['smtp' => $smtp, 'app' => ['env' => $this->config->get('app.env')]]),
            $this->dataDir() . '/mail',
        ));
    }

    /** Sostituisce la fabbrica dei mailer di prova (test). @param Closure(array<string,mixed>):Mailer $factory */
    public function useMailerFactory(Closure $factory): void
    {
        $this->services['mailerFactory'] = $factory;
    }

    public function requirementsChecker(): RequirementsChecker
    {
        return $this->service('requirementsChecker', fn () => new RequirementsChecker(
            $this->dataDir(),
            fn (): bool => $this->probeRewrite(),
        ));
    }

    /** Sostituisce il controllo dei requisiti (test, con estensioni e mod_rewrite simulati). */
    public function useRequirementsChecker(RequirementsChecker $c): void
    {
        $this->services['requirementsChecker'] = $c;
    }

    /**
     * Sessione lazy: il cookie parte solo quando un handler la usa davvero. Prima dell'installazione il cookie
     * è "secure" solo se la richiesta arriva già in HTTPS, così la procedura guidata funziona anche in locale.
     */
    public function session(): Session
    {
        return $this->service('session', function () {
            $secure = $this->config->isInstalled() ? !$this->config->isDev() : self::requestIsHttps();

            return Session::lazy($secure, $this->basePath === '' ? '/' : $this->basePath, $this->dataDir() . '/sessions');
        });
    }

    /**
     * Sostituisce la sessione (test, con Session::forTesting()). I servizi e i controller già costruiti con la
     * sessione precedente vengono scartati e ricostruiti alla prossima richiesta.
     */
    public function useSession(Session $s): void
    {
        unset($this->services['csrf'], $this->services['adminAuth'], $this->services['customerAuth']);
        foreach (array_keys($this->services) as $name) {
            if (str_ends_with($name, 'Controller')) {
                unset($this->services[$name]);
            }
        }
        $this->services['session'] = $s;
    }

    /** Sostituisce l'orologio (test, con FixedClock); da chiamare prima di usare i servizi che lo leggono. */
    public function useClock(Clock $c): void
    {
        $this->services['clock'] = $c;
    }

    /** Sostituisce il mailer (test, con un mailer in memoria); da chiamare prima di usare notifiche e reset. */
    public function useMailer(Mailer $m): void
    {
        $this->services['mailer'] = $m;
    }

    /**
     * Sostituisce il notificatore che invia davvero (test, con SpyNotifier); le notifiche della richiesta passano
     * comunque dalla coda del dopo-risposta. Da chiamare prima di usare BookingService e agenda.
     */
    public function useNotifier(Notifier $n): void
    {
        $this->services['notificationService'] = $n;
    }

    /** Immagini caricate (data/uploads): logo, foto degli operatori e della vetrina. */
    public function uploads(): Uploads
    {
        return $this->services['uploads'] ??= new Uploads($this->dataDir() . '/uploads');
    }

    /**
     * Sostituisce le immagini caricate (test, con un passo di spostamento che accetta file non arrivati via HTTP).
     * I controller già costruiti vengono ricostruiti alla prossima richiesta.
     */
    public function useUploads(Uploads $u): void
    {
        foreach (array_keys($this->services) as $name) {
            if (str_ends_with($name, 'Controller')) {
                unset($this->services[$name]);
            }
        }
        $this->services['uploads'] = $u;
    }

    /** Coda del lavoro da fare dopo l'invio della risposta (email); la svuota index.php, o chi usa l'app da CLI. */
    public function afterResponse(): AfterResponse
    {
        return $this->service('afterResponse', fn () => new AfterResponse());
    }

    /** Rilascia il lock di sessione prima dell'invio della risposta; no-op se non è mai stata usata. */
    public function closeSession(): void
    {
        $s = $this->services['session'] ?? null;
        if ($s instanceof Session) {
            $s->close();
        }
    }

    public function csrf(): Csrf
    {
        return $this->service('csrf', fn () => new Csrf($this->session()));
    }

    public function adminAuth(): AdminAuth
    {
        return $this->service('adminAuth', fn () => new AdminAuth(
            $this->db(),
            $this->session(),
            $this->mailer(),
            $this->view,
            $this->config,
            $this->clock(),
        ));
    }

    /**
     * Middleware area riservata: null se l'accesso è consentito, altrimenti la risposta da inviare
     * (login o 401 JSON se non autenticato, 403 se il ruolo non basta).
     */
    public function requireAdmin(Request $r, Role $role): ?Response
    {
        $api = str_starts_with($r->path, '/admin/api/');
        $user = $this->adminAuth()->current();
        if ($user === null) {
            return $api
                ? $this->errors()->unauthenticatedJson()
                : Response::redirect($this->basePath . '/admin/login');
        }
        if (!$user->role->allows($role)) {
            return $this->errors()->forbidden($api);
        }

        return null;
    }

    public function errors(): ErrorResponses
    {
        return $this->service('errors', fn () => new ErrorResponses($this->view, $this->branding(), $this->basePath));
    }

    public function customers(): CustomerRepository
    {
        return $this->service('customers', fn () => new CustomerRepository($this->db()));
    }

    public function customerAuth(): CustomerAuth
    {
        return $this->service('customerAuth', fn () => new CustomerAuth($this->session(), $this->customers()));
    }

    public function httpClient(): HttpClient
    {
        return $this->service('httpClient', fn () => new CurlHttpClient());
    }

    /**
     * Solo per i test: sostituisce l'archivio clienti (per esempio con un PDO che simula una corsa tra due richieste).
     * Vengono scartati e ricostruiti alla prossima richiesta CustomerAuth, BookingService e tutti i controller
     * (servizi il cui nome finisce per "Controller"); gli altri servizi non usano l'archivio clienti.
     */
    public function useCustomers(CustomerRepository $c): void
    {
        unset($this->services['customerAuth'], $this->services['bookingService']);
        foreach (array_keys($this->services) as $name) {
            if (str_ends_with($name, 'Controller')) {
                unset($this->services[$name]);
            }
        }
        $this->services['customers'] = $c;
    }

    /** Sostituisce il client HTTP verso Google (test); provider e controller già costruiti vengono rifatti. */
    public function useHttpClient(HttpClient $c): void
    {
        unset($this->services['googleOAuth'], $this->services['googleAuthController']);
        $this->services['httpClient'] = $c;
    }

    /** Il provider finto esiste solo in sviluppo e solo se google.fake è true: in produzione la config viene ignorata. */
    public function googleOAuth(): GoogleOAuthProvider
    {
        return $this->service('googleOAuth', function () {
            $redirectUri = rtrim((string) $this->config->get('app.base_url', ''), '/') . '/auth/google/callback';
            if ($this->config->isDev() && $this->config->get('google.fake') === true) {
                return new FakeGoogleOAuth($redirectUri);
            }

            return new GoogleOAuth(
                $this->httpClient(),
                (string) $this->config->get('google.client_id', ''),
                (string) $this->config->get('google.client_secret', ''),
                $redirectUri,
            );
        });
    }

    /** Notifiche della richiesta: accodate e inviate dopo la risposta (vedi afterResponse()). */
    public function notifier(): Notifier
    {
        return $this->service('notifier', fn () => new DeferredNotifier($this->notificationService(), $this->afterResponse()));
    }

    /** Invio immediato: per i promemoria, che girano già dopo la risposta (pseudo-cron) o da CLI. */
    public function notificationService(): Notifier
    {
        return $this->service('notificationService', fn () => new NotificationService(
            [new EmailChannel($this->mailer())],
            new MessageFactory($this->view, $this->config, $this->settings(), new IcsGenerator(), $this->clock()),
            new NotificationLog(
                $this->db(),
                $this->clock(),
                (string) $this->config->get('smtp.user', ''),
                (string) $this->config->get('smtp.pass', ''),
            ),
        ));
    }

    public function bookingService(): BookingService
    {
        return $this->service('bookingService', function () {
            return new BookingService(
                $this->db(),
                $this->services(),
                $this->operators(),
                $this->dayContextLoader(),
                $this->appointments(),
                $this->customers(),
                new AvailabilityCalculator(),
                $this->settings(),
                $this->notifier(),
                $this->clock(),
                $this->schedule(),
            );
        });
    }

    public function services(): ServiceRepository
    {
        return $this->service('services', fn () => new ServiceRepository($this->db()));
    }

    public function operators(): OperatorRepository
    {
        return $this->service('operators', fn () => new OperatorRepository($this->db()));
    }

    public function schedule(): ScheduleRepository
    {
        return $this->service('schedule', fn () => new ScheduleRepository($this->db()));
    }

    public function dayContextLoader(): DayContextLoader
    {
        return $this->service('dayContextLoader', fn () => new DayContextLoader(
            $this->operators(),
            $this->schedule(),
            $this->appointments(),
            (string) $this->config->get('app.timezone', 'Europe/Rome'),
        ));
    }

    public function reminderScheduler(): ReminderScheduler
    {
        return $this->service('reminderScheduler', fn () => new ReminderScheduler(
            $this->appointments(),
            $this->notificationService(),
            $this->settings(),
        ));
    }

    public function pseudoCron(): PseudoCron
    {
        return $this->service('pseudoCron', function () {
            $dir = $this->dataDir();
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new RuntimeException("Cartella dati non creabile: {$dir}");
            }

            return new PseudoCron($this->reminderScheduler(), $this->settings(), $dir . '/cron.lock', 300, [
                fn (\DateTimeImmutable $now) => $this->adminAuth()->purgeAttempts($now), // tentativi di accesso scaduti
            ]);
        });
    }

    private function dataDir(): string
    {
        return (string) $this->config->get('paths.data', $this->root . '/data');
    }

    /** File di configurazione scritto dalla procedura guidata e dalla sezione tecnica. */
    private function configPath(): string
    {
        return $this->dataDir() . '/config.php';
    }

    private static function requestIsHttps(): bool
    {
        return !in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['', 'off'], true)
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    /** mod_rewrite: chiede /install/rewrite-check allo stesso host, come farebbe un visitatore. */
    private function probeRewrite(): bool
    {
        if (PHP_SAPI === 'cli-server') {
            return true; // il server integrato di PHP passa già ogni indirizzo a index.php (e servirebbe una sola richiesta per volta)
        }
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if (preg_match('/^[A-Za-z0-9.-]+(:\d{1,5})?$/', $host) !== 1) {
            return false;
        }

        // Ci si collega all'indirizzo del server stesso (SERVER_ADDR, porta SERVER_PORT): l'header Host viene dal
        // visitatore e serve solo come nome del sito. Senza SERVER_ADDR valido si usa il nome (come prima).
        $addr = (string) ($_SERVER['SERVER_ADDR'] ?? '');
        $port = (string) ($_SERVER['SERVER_PORT'] ?? '');
        if (filter_var($addr, FILTER_VALIDATE_IP) === false || preg_match('/^\d{1,5}$/', $port) !== 1) {
            $addr = null;
        } else {
            $host = preg_replace('/:\d+$/', '', $host) . ':' . $port;
        }

        return RequirementsChecker::probeUrl(
            (self::requestIsHttps() ? 'https' : 'http') . '://' . $host . $this->basePath . '/install/rewrite-check',
            $addr,
        );
    }

    public function handle(Request $r): Response
    {
        $this->pendingMigrations = null;

        return $this->route($r)->withSecurityHeaders();
    }

    /**
     * File di migrations/ non ancora applicati (aggiornamento caricato via FTP senza "Aggiorna database"). Calcolato
     * al primo uso nella richiesta; se ce ne sono, una riga nel registro degli errori. Un errore nel controllo non
     * deve bloccare l'area riservata: viene registrato e l'avviso non compare.
     * @return list<string>
     */
    public function pendingMigrations(): array
    {
        if ($this->pendingMigrations !== null) {
            return $this->pendingMigrations;
        }
        try {
            $this->pendingMigrations = (new Migrator($this->db(), $this->root . '/migrations'))->pending();
        } catch (\Throwable $e) {
            error_log('Controllo delle migrazioni non riuscito: ' . $e->getMessage());
            $this->pendingMigrations = [];
        }
        if ($this->pendingMigrations !== []) {
            error_log('Migrazioni del database in sospeso: ' . implode(', ', $this->pendingMigrations)
                . ' (sezione Tecnico, pulsante Aggiorna database)');
        }

        return $this->pendingMigrations;
    }

    private function route(Request $r): Response
    {
        $isInstall = $r->path === '/install' || str_starts_with($r->path, '/install/');
        if ($this->config->isInstalled() && $isInstall) {
            return $this->errors()->notFound();
        }
        if (!$this->config->isInstalled() && !$isInstall && !str_starts_with($r->path, '/assets/')) {
            return Response::redirect($this->basePath . '/install');
        }

        return $this->router->dispatch($r);
    }

    /**
     * Costruisce un servizio una sola volta; richiede l'app installata (lo garantisce db()).
     * @template T of object
     * @param callable():T $build
     * @return T
     */
    private function service(string $name, callable $build): object
    {
        return $this->services[$name] ??= $build();
    }

    /** Ogni task successivo registra qui le sue rotte. */
    private function registerRoutes(): void
    {
        // Procedura guidata: nessun servizio legato al database o alla config salvata.
        $install = fn (): InstallController => $this->service('installController', fn () => new InstallController(
            $this->config,
            $this->requirementsChecker(),
            $this->mailerFactory(),
            fn (Database $db): AdminAuth => new AdminAuth($db, $this->session(), $this->mailer(), $this->view, $this->config, $this->clock()),
            $this->session(),
            $this->csrf(),
            $this->view,
            $this->root,
            $this->dataDir(),
            $this->uploads(),
            $this->basePath,
        ));
        $this->router->add('GET', '/install', fn (Request $r) => $install()->page($r));
        $this->router->add('POST', '/install', fn (Request $r) => $install()->submit($r));
        $this->router->add('GET', '/install/rewrite-check', fn (Request $r) => $install()->rewriteCheck($r));
        $this->router->add('GET', '/install/logo', fn (Request $r) => $install()->logo($r));

        $auth = fn (): AdminAuthController => $this->service('adminAuthController', fn () => new AdminAuthController(
            $this->adminAuth(),
            $this->csrf(),
            $this->session(),
            $this->view,
            $this->branding(),
            $this->afterResponse(),
            $this->basePath,
        ));
        $this->router->add('GET', '/admin/login', fn (Request $r) => $auth()->loginForm($r));
        $this->router->add('POST', '/admin/login', fn (Request $r) => $auth()->login($r));
        $this->router->add('POST', '/admin/logout', fn (Request $r) => $auth()->logout($r));
        $this->router->add('GET', '/admin/password-reset', fn (Request $r) => $auth()->resetRequestForm($r));
        $this->router->add('POST', '/admin/password-reset', fn (Request $r) => $auth()->resetRequest($r));
        $this->router->add('GET', '/admin/reset', fn (Request $r) => $auth()->resetForm($r));
        $this->router->add('POST', '/admin/reset', fn (Request $r) => $auth()->resetSubmit($r));

        $google = fn (): GoogleAuthController => $this->service('googleAuthController', fn () => new GoogleAuthController(
            $this->googleOAuth(),
            $this->customerAuth(),
            $this->customers(),
            $this->session(),
            $this->csrf(),
            $this->view,
            $this->branding(),
            $this->basePath,
            (string) $this->config->get('app.base_url', ''),
        ));
        // Avvio e ritorno da Google scrivono e consumano lo "state" OAuth: niente HEAD.
        $this->router->add('GET', '/auth/google', fn (Request $r) => $google()->start($r), noHead: true);
        $this->router->add('GET', '/auth/google/callback', fn (Request $r) => $google()->callback($r), noHead: true);
        $this->router->add('POST', '/auth/logout', fn (Request $r) => $google()->logout($r));

        $selection = fn (): CatalogSelection => $this->service('catalogSelection', fn () => new CatalogSelection($this->services(), $this->operators()));
        $api = fn (): BookingApiController => $this->service('bookingApiController', fn () => new BookingApiController(
            $this->services(),
            $this->operators(),
            $selection(),
            $this->dayContextLoader(),
            new AvailabilityCalculator(),
            $this->settings(),
            $this->clock(),
            $this->basePath,
        ));
        $this->router->add('GET', '/api/catalog', fn (Request $r) => $api()->catalog($r));
        $this->router->add('GET', '/api/days', fn (Request $r) => $api()->days($r));
        $this->router->add('GET', '/api/slots', fn (Request $r) => $api()->slots($r));

        $booking = fn (): BookingController => $this->service('bookingController', fn () => new BookingController(
            $selection(),
            $this->services(),
            $this->operators(),
            $this->appointments(),
            $this->bookingService(),
            $this->customerAuth(),
            $this->customers(),
            $this->session(),
            $this->csrf(),
            $this->view,
            $this->branding(),
            $this->settings(),
            $this->clock(),
            $this->basePath,
            fn () => $this->closeSession(),
        ));
        $this->router->add('GET', '/prenota', fn (Request $r) => $booking()->page($r));
        $this->router->add('POST', '/prenota/seleziona', fn (Request $r) => $booking()->select($r));
        $this->router->add('GET', '/prenota/telefono', fn (Request $r) => $booking()->phoneForm($r));
        $this->router->add('POST', '/prenota/telefono', fn (Request $r) => $booking()->phone($r));
        $this->router->add('GET', '/prenota/conferma', fn (Request $r) => $booking()->confirmForm($r));
        $this->router->add('POST', '/prenota/conferma', fn (Request $r) => $booking()->confirm($r));
        $this->router->add('GET', '/prenota/fatto/{id}', fn (Request $r) => $booking()->done($r));

        $account = fn (): AccountController => $this->service('accountController', fn () => new AccountController(
            $this->customerAuth(),
            $this->appointments(),
            $this->customers(),
            $this->bookingService(),
            $this->db(),
            $this->mailer(),
            new IcsGenerator(),
            $this->csrf(),
            $this->session(),
            $this->view,
            $this->branding(),
            $this->settings(),
            $this->config,
            $this->clock(),
            $this->basePath,
            fn () => $this->closeSession(),
        ));
        $this->router->add('GET', '/account', fn (Request $r) => $account()->index($r));
        $this->router->add('POST', '/account/appuntamenti/{id}/disdici', fn (Request $r) => $account()->cancel($r));
        $this->router->add('GET', '/account/appuntamenti/{id}.ics', fn (Request $r) => $account()->ics($r));
        $this->router->add('GET', '/account/richiesta-cancellazione', fn (Request $r) => $account()->confirmDeletion($r));
        $this->router->add('POST', '/account/richiesta-cancellazione', fn (Request $r) => $account()->requestDeletion($r));

        $agenda = fn (): AdminAgendaController => $this->service('adminAgendaController', fn () => new AdminAgendaController(
            fn (Request $r): ?Response => $this->requireAdmin($r, Role::Owner),
            $this->adminAuth(),
            $this->bookingService(),
            $this->appointments(),
            $this->schedule(),
            $this->operators(),
            $this->services(),
            $this->customers(),
            $this->dayContextLoader(),
            $this->notifier(),
            $this->csrf(),
            $this->view,
            $this->branding(),
            $this->clock(),
            $this->basePath,
            fn () => $this->closeSession(),
        ));
        $this->router->add('GET', '/admin', fn (Request $r) => $agenda()->page($r));
        $this->router->add('GET', '/admin/api/day', fn (Request $r) => $agenda()->day($r));
        $this->router->add('POST', '/admin/api/appointments', fn (Request $r) => $agenda()->create($r));
        $this->router->add('PUT', '/admin/api/appointments/{id}', fn (Request $r) => $agenda()->update($r));
        $this->router->add('DELETE', '/admin/api/appointments/{id}', fn (Request $r) => $agenda()->cancel($r));
        $this->router->add('POST', '/admin/api/blocks', fn (Request $r) => $agenda()->createBlock($r));
        $this->router->add('DELETE', '/admin/api/blocks/{id}', fn (Request $r) => $agenda()->deleteBlock($r));
        $this->router->add('GET', '/admin/api/customers', fn (Request $r) => $agenda()->customers($r));

        $settings = fn (): AdminSettingsController => $this->service('adminSettingsController', fn () => new AdminSettingsController(
            fn (Request $r): ?Response => $this->requireAdmin($r, Role::Owner),
            $this->adminAuth(),
            $this->csrf(),
            $this->session(),
            $this->view,
            $this->branding(),
            $this->settings(),
            $this->services(),
            $this->operators(),
            $this->schedule(),
            $this->db(),
            $this->clock(),
            $this->uploads(),
            (string) $this->config->get('app.timezone', 'Europe/Rome'),
            $this->basePath,
        ));
        foreach (['servizi', 'operatori', 'orari', 'chiusure', 'regole', 'vetrina'] as $section) {
            $this->router->add('GET', '/admin/impostazioni/' . $section, fn (Request $r) => $settings()->show($r, $section));
            $this->router->add('POST', '/admin/impostazioni/' . $section, fn (Request $r) => $settings()->save($r, $section));
        }

        $tech = fn (): AdminTechController => $this->service('adminTechController', fn () => new AdminTechController(
            fn (Request $r): ?Response => $this->requireAdmin($r, Role::Installer),
            $this->adminAuth(),
            $this->csrf(),
            $this->session(),
            $this->view,
            $this->branding(),
            $this->config,
            $this->db(),
            $this->mailerFactory(),
            $this->configPath(),
            $this->uploads(),
            $this->root,
            $this->basePath,
        ));
        $this->router->add('GET', '/admin/tecnico', fn (Request $r) => $tech()->show($r));
        $this->router->add('POST', '/admin/tecnico', fn (Request $r) => $tech()->save($r));
        $this->router->add('POST', '/admin/tecnico/aggiorna-database', fn (Request $r) => $tech()->migrate($r));

        $media = fn (): MediaController => $this->service('mediaController', fn () => new MediaController($this->dataDir() . '/uploads'));
        $this->router->add('GET', '/media/{name}', fn (Request $r) => $media()->serve($r));

        $privacy = fn (): PrivacyController => $this->service('privacyController', fn () => new PrivacyController(
            $this->settings(),
            $this->view,
            $this->branding(),
        ));
        $this->router->add('GET', '/privacy', fn (Request $r) => $privacy()->page($r));

        $showcase = fn (): ShowcaseController => $this->service('showcaseController', fn () => new ShowcaseController(
            $this->services(),
            $this->operators(),
            $this->schedule(),
            $this->settings(),
            $this->config,
            $this->view,
            $this->branding(),
            $this->clock(),
            $this->basePath,
        ));
        $this->router->add('GET', '/', fn (Request $r) => $showcase()->home($r));
    }
}
