<?php

declare(strict_types=1);

namespace App;

use App\Booking\AppointmentRepository;
use App\Config\InstallConfig;
use App\Config\Settings;
use App\Db\Database;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Notify\EmailChannel;
use App\Notify\Mailer;
use App\Notify\IcsGenerator;
use App\Notify\MessageFactory;
use App\Notify\NotificationLog;
use App\Notify\NotificationService;
use App\Notify\PseudoCron;
use App\Notify\ReminderScheduler;
use App\Notify\SmtpMailer;
use App\Security\AdminAuth;
use App\Security\Csrf;
use App\Security\Role;
use App\Security\Session;
use App\Support\Branding;
use App\Web\AdminAuthController;
use RuntimeException;

final class App
{
    private Router $router;
    private View $view;
    private ?Database $db = null;
    /** @var array<string,object> servizi costruiti alla prima richiesta */
    private array $services = [];
    private readonly string $basePath;

    public function __construct(
        private readonly InstallConfig $config,
        private readonly string $root = __DIR__ . '/..',
    ) {
        date_default_timezone_set((string) $config->get('app.timezone', 'Europe/Rome'));
        $this->basePath = Request::basePath((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
        $this->view = new View($this->root . '/templates', ['basePath' => $this->basePath]);
        $this->router = new Router();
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
        return $this->service('mailer', fn () => new SmtpMailer($this->config));
    }

    /** Sessione lazy: il cookie parte solo quando un handler la usa davvero. */
    public function session(): Session
    {
        return $this->service('session', fn () => Session::lazy(!$this->config->isDev(), $this->basePath === '' ? '/' : $this->basePath));
    }

    /** Sostituisce la sessione (test, con Session::forTesting()). */
    public function useSession(Session $s): void
    {
        unset($this->services['csrf'], $this->services['adminAuth']);
        $this->services['session'] = $s;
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
                ? Response::json(['error' => 'Non autenticato'], 401)
                : Response::redirect($this->basePath . '/admin/login');
        }
        if (!$user->role->allows($role)) {
            return $api ? Response::json(['error' => 'Non consentito'], 403) : Response::html('Accesso non consentito', 403);
        }

        return null;
    }

    public function notifier(): NotificationService
    {
        return $this->service('notifier', fn () => new NotificationService(
            [new EmailChannel($this->mailer())],
            new MessageFactory($this->view, $this->config, $this->settings(), new IcsGenerator(), $this->clock()),
            new NotificationLog($this->db()),
        ));
    }

    public function reminderScheduler(): ReminderScheduler
    {
        return $this->service('reminderScheduler', fn () => new ReminderScheduler(
            $this->appointments(),
            $this->notifier(),
            $this->settings(),
        ));
    }

    public function pseudoCron(): PseudoCron
    {
        return $this->service('pseudoCron', function () {
            $dir = (string) $this->config->get('paths.data', $this->root . '/data');
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new RuntimeException("Cartella dati non creabile: {$dir}");
            }

            return new PseudoCron($this->reminderScheduler(), $this->settings(), $dir . '/cron.lock');
        });
    }

    public function handle(Request $r): Response
    {
        if (!$this->config->isInstalled() && $r->path !== '/install' && !str_starts_with($r->path, '/assets/')) {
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
        $auth = fn (): AdminAuthController => $this->service('adminAuthController', fn () => new AdminAuthController(
            $this->adminAuth(),
            $this->csrf(),
            $this->session(),
            $this->view,
            $this->branding(),
            $this->basePath,
        ));
        $this->router->add('GET', '/admin/login', fn (Request $r) => $auth()->loginForm($r));
        $this->router->add('POST', '/admin/login', fn (Request $r) => $auth()->login($r));
        $this->router->add('POST', '/admin/logout', fn (Request $r) => $auth()->logout($r));
        $this->router->add('GET', '/admin/password-reset', fn (Request $r) => $auth()->resetRequestForm($r));
        $this->router->add('POST', '/admin/password-reset', fn (Request $r) => $auth()->resetRequest($r));
        $this->router->add('GET', '/admin/reset', fn (Request $r) => $auth()->resetForm($r));
        $this->router->add('POST', '/admin/reset', fn (Request $r) => $auth()->resetSubmit($r));
    }
}
