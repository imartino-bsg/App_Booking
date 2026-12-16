<?php

declare(strict_types=1);

namespace Tests\Support;

use App\App;
use App\Catalog\Operator;
use App\Catalog\OperatorRepository;
use App\Catalog\Service;
use App\Catalog\ServiceRepository;
use App\Catalog\WeeklyRange;
use App\Config\InstallConfig;
use App\Customers\Customer;
use App\Http\Request;
use App\Http\Response;
use App\Schedule\ScheduleRepository;
use App\Security\Role;
use App\Security\Session;

/**
 * Test HTTP attraverso App::handle: installazione alla radice (basePath vuoto), sessione in memoria
 * condivisa tra le richieste (chiusa a fine richiesta e riaperta per la successiva, come una sessione vera), orologio fisso al 15/12/2026 08:00 e mailer in memoria.
 */
abstract class WebTestCase extends DbTestCase
{
    protected const NOW = '2026-12-15 08:00';

    private App $app;
    private Session $session;
    private FixedClock $clock;
    private ArrayMailer $mailer;
    private string|false $oldErrorLog = false;
    private string $dataDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->oldErrorLog = ini_set('error_log', '/dev/null'); // i controller registrano gli errori con error_log
        $this->session = Session::forTesting();
        $this->clock = new FixedClock(self::NOW);
        $this->mailer = new ArrayMailer();

        $this->dataDir = sys_get_temp_dir() . '/web_data_' . bin2hex(random_bytes(5));
        mkdir($this->dataDir . '/uploads', 0775, true);

        $this->buildApp([]);
    }

    /**
     * Ricostruisce l'applicazione con valori di branding diversi (stessa sessione, orologio, mailer e cartella dati).
     * @param array<string,mixed> $extra altre sezioni della config (es. smtp, google), unite in profondità
     */
    protected function rebuildApp(array $branding, array $app = [], string $scriptName = '/index.php', array $extra = []): void
    {
        $this->buildApp($branding, $app, $scriptName, $extra);
    }

    /**
     * @param array<string,string> $branding sovrascrive i valori di branding predefiniti
     * @param array<string,string> $app sovrascrive i valori della sezione app (es. base_url)
     * @param array<string,mixed> $extra altre sezioni della config, unite in profondità
     */
    private function buildApp(array $branding, array $app = [], string $scriptName = '/index.php', array $extra = []): void
    {
        $path = sys_get_temp_dir() . '/web_app_' . bin2hex(random_bytes(5)) . '.php';
        InstallConfig::write($path, array_replace_recursive([
            'db' => ['dsn' => self::dsn(self::databaseName()), 'user' => self::env('TEST_DB_USER', 'booking'), 'pass' => self::env('TEST_DB_PASS', 'booking')],
            'app' => $app + ['env' => 'dev', 'base_url' => 'https://salone.test', 'timezone' => 'Europe/Rome'],
            'paths' => ['data' => $this->dataDir],
            'google' => ['fake' => true],
            'branding' => $branding + ['salon_name' => 'Salone Rosa'],
        ], $extra));
        $_SERVER['SCRIPT_NAME'] = $scriptName;
        try {
            $this->app = new App(InstallConfig::load($path));
        } finally {
            unlink($path);
            unset($_SERVER['SCRIPT_NAME']);
        }
        $this->app->useSession($this->session);
        $this->app->useClock($this->clock);
        $this->app->useMailer($this->mailer);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->oldErrorLog);
        self::removeTree($this->dataDir);
        parent::tearDown();
    }

    /**
     * @param array<string,mixed> $data query (GET) o corpo del form (altri metodi)
     * @param array<string,string> $headers
     * @param array<string,mixed> $files come $_FILES (form multipart)
     * @param bool $runDeferred svuota la coda del dopo-risposta (email) come index.php; false per guardarla
     */
    protected function request(string $method, string $path, array $data = [], array $headers = [], array $files = [], bool $runDeferred = true): Response
    {
        $method = strtoupper($method);
        $query = [];
        $qs = parse_url($path, PHP_URL_QUERY);
        if (is_string($qs)) {
            parse_str($qs, $query);
        }
        $route = (string) parse_url($path, PHP_URL_PATH);
        $headers = array_change_key_case($headers, CASE_LOWER);
        $isJson = str_contains($headers['content-type'] ?? '', 'json');
        $body = $method === 'GET' || $isJson ? [] : $data;
        if ($method === 'GET') {
            $query = $data + $query;
        }
        $raw = $isJson ? json_encode($data, JSON_THROW_ON_ERROR) : null;

        try {
            return $this->app->handle(new Request($method, $route, $query, $body, $files, $headers, '127.0.0.1', [], $raw));
        } finally {
            // Come in produzione: a fine richiesta la sessione si chiude, la richiesta successiva la trova aperta;
            // dopo la risposta partono le email accodate.
            $this->app->closeSession();
            if ($runDeferred) {
                $this->app->afterResponse()->run();
            }
            $this->session->reopen();
        }
    }

    /** Cartella dati temporanea dell'installazione di prova (con uploads/). */
    protected function dataDir(): string
    {
        return $this->dataDir;
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                is_dir("$dir/$f") ? self::removeTree("$dir/$f") : unlink("$dir/$f");
            }
        }
        rmdir($dir);
    }

    protected function app(): App
    {
        return $this->app;
    }

    protected function session(): Session
    {
        return $this->session;
    }

    protected function clock(): FixedClock
    {
        return $this->clock;
    }

    protected function mailer(): ArrayMailer
    {
        return $this->mailer;
    }

    protected function csrf(): string
    {
        return $this->app->csrf()->token();
    }

    protected function loginCustomer(Customer $c): void
    {
        $this->app->customerAuth()->login($c);
    }

    protected function loginAdmin(Role $r): void
    {
        $email = $r->value . '@salone.test';
        $this->app->adminAuth()->createUser($email, 'password-di-prova-1', $r);
        $this->app->adminAuth()->attempt($email, 'password-di-prova-1', '127.0.0.1');
    }

    /**
     * Stesso salone dei test del Task 7: Taglio donna 45' 25 €, Colore 90' 50 €, Piega 30' 18 €;
     * Giulia (tutti i servizi) e Marco (solo taglio); aperto mar–sab 09–19 con i turni uguali all'orario.
     *
     * @return array{taglio:int, colore:int, piega:int, giulia:int, marco:int}
     */
    protected function seedSalon(): array
    {
        $services = new ServiceRepository(self::$db);
        $operators = new OperatorRepository(self::$db);
        $schedule = new ScheduleRepository(self::$db);

        $taglio = $services->save(new Service(null, 'Donna', 'Taglio donna', 45, 2500, true, 1));
        $colore = $services->save(new Service(null, 'Donna', 'Colore', 90, 5000, true, 2));
        $piega = $services->save(new Service(null, 'Donna', 'Piega', 30, 1800, true, 3));
        $giulia = $operators->save(new Operator(null, 'Giulia', null, true, 1, [$taglio, $colore, $piega]));
        $marco = $operators->save(new Operator(null, 'Marco', null, true, 2, [$taglio]));
        $hours = [];
        for ($d = 2; $d <= 6; $d++) {
            $hours[] = new WeeklyRange($d, '09:00', '19:00');
        }
        $schedule->saveOpeningHours($hours);
        $operators->saveShifts($giulia, $hours);
        $operators->saveShifts($marco, $hours);

        return ['taglio' => $taglio, 'colore' => $colore, 'piega' => $piega, 'giulia' => $giulia, 'marco' => $marco];
    }
}
