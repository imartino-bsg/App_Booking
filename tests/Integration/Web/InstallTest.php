<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\App;
use App\Config\InstallConfig;
use App\Http\Request;
use App\Http\Response;
use App\Install\RequirementsChecker;
use App\Security\Role;
use App\Security\Session;
use App\Web\InstallController;
use Tests\Support\ArrayMailer;
use Tests\Support\DbTestCase;

final class InstallTest extends DbTestCase
{
    private Session $session;
    private ArrayMailer $mailer;
    private string $dataDir = '';
    private App $app;
    /** @var list<array<string,mixed>> configurazioni SMTP passate alla fabbrica dei mailer */
    private array $mailerConfigs = [];
    private string|false $oldErrorLog = false;

    protected function setUp(): void
    {
        parent::setUp();
        unset($_SERVER['SCRIPT_NAME']); // sotto PHPUnit vale vendor/bin/phpunit: il percorso base deve essere vuoto
        $this->oldErrorLog = ini_set('error_log', '/dev/null');
        $this->session = Session::forTesting();
        $this->mailer = new ArrayMailer();
        $this->dataDir = sys_get_temp_dir() . '/install_data_' . bin2hex(random_bytes(5));
        mkdir($this->dataDir, 0775, true);
        $this->app = $this->notInstalledApp();
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->oldErrorLog);
        self::removeTree($this->dataDir);
    }

    /** App non installata: la config contiene solo la cartella dati di prova. */
    private function notInstalledApp(?RequirementsChecker $checker = null): App
    {
        $path = sys_get_temp_dir() . '/install_app_' . bin2hex(random_bytes(5)) . '.php';
        InstallConfig::write($path, ['paths' => ['data' => $this->dataDir]]);
        try {
            $app = new App(InstallConfig::load($path));
        } finally {
            unlink($path);
        }
        $this->assertFalse($app->config()->isInstalled());
        $app->useSession($this->session);
        $app->useMailerFactory(function (array $smtp) {
            $this->mailerConfigs[] = $smtp;

            return $this->mailer;
        });
        $app->useRequirementsChecker($checker ?? new RequirementsChecker($this->dataDir, static fn (): bool => true));

        return $app;
    }

    private function installedApp(): App
    {
        $path = sys_get_temp_dir() . '/install_app_' . bin2hex(random_bytes(5)) . '.php';
        InstallConfig::write($path, [
            'db' => ['dsn' => self::dsn(self::databaseName()), 'user' => self::env('TEST_DB_USER', 'booking'), 'pass' => self::env('TEST_DB_PASS', 'booking')],
            'app' => ['env' => 'prod', 'base_url' => 'https://salone.test', 'timezone' => 'Europe/Rome'],
            'paths' => ['data' => $this->dataDir],
        ]);
        try {
            $app = new App(InstallConfig::load($path));
        } finally {
            unlink($path);
        }
        $app->useSession($this->session);

        return $app;
    }

    private function get(string $path = '/install', array $query = []): Response
    {
        return $this->app->handle(new Request('GET', $path, $query));
    }

    /** @param array<string,mixed> $data */
    private function post(array $data, array $files = []): Response
    {
        return $this->app->handle(new Request('POST', '/install', [], ['_csrf' => $this->app->csrf()->token()] + $data, $files));
    }

    private function dbData(array $o = []): array
    {
        return $o + [
            'step' => '2',
            'db_host' => self::env('TEST_DB_HOST', '127.0.0.1'),
            'db_name' => self::databaseName(),
            'db_user' => self::env('TEST_DB_USER', 'booking'),
            'db_pass' => self::env('TEST_DB_PASS', 'booking'),
        ];
    }

    private function accountsData(): array
    {
        return [
            'step' => '3',
            'installer_email' => 'Tecnico@Esempio.test',
            'installer_password' => 'password-tecnico-1',
            'owner_email' => 'titolare@salone.test',
            'owner_password' => 'password-titolare-1',
        ];
    }

    private function salonData(array $o = []): array
    {
        return $o + [
            'step' => '4',
            'salon_name' => 'Salone Rosa',
            'color_primary' => '#112233',
            'color_accent' => '#aabbcc',
            'font' => 'elegante',
            'base_url' => 'https://salone.example/prenota/',
            'timezone' => 'Europe/Rome',
        ];
    }

    private function smtpData(array $o = []): array
    {
        return $o + [
            'step' => '5',
            'action' => 'save',
            'smtp_host' => 'smtps.aruba.it',
            'smtp_port' => '465',
            'smtp_secure' => 'ssl',
            'smtp_user' => 'info@salone.example',
            'smtp_pass' => 'segreto-smtp-123',
            'smtp_from_email' => 'info@salone.example',
            'smtp_from_name' => 'Salone Rosa',
        ];
    }

    private function useRenamingUploads(): void
    {
        $this->app->useUploads(new \App\Support\Uploads($this->dataDir . '/uploads', static fn (string $f, string $t): bool => rename($f, $t)));
    }

    private function pngUpload(): array
    {
        $path = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, base64_decode(\Tests\Unit\Support\UploadsTest::PNG));

        return ['name' => 'logo.png', 'type' => 'image/png', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path)];
    }

    /** Passi 1–6 con i dati di prova: resta da fare il 7. */
    private function upToSummary(): void
    {
        $this->passRequirements();
        $this->assertNextStep($this->post($this->dbData()), 3);
        $this->assertNextStep($this->post($this->accountsData()), 4);
        $this->assertNextStep($this->post($this->salonData()), 5);
        $this->assertNextStep($this->post($this->smtpData()), 6);
        $this->assertNextStep($this->post(['step' => '6', 'google_client_id' => '', 'google_client_secret' => '']), 7);
    }

    private function assertNextStep(Response $r, int $step): void
    {
        $this->assertSame(302, $r->status, $r->body);
        $this->assertSame('/install', $r->headers['Location']);
        $page = $this->get();
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('data-step="' . $step . '"', $page->body);
    }

    private function passRequirements(): void
    {
        $this->assertNextStep($this->post(['step' => '1']), 2);
    }

    public function test_install_unavailable_once_installed(): void
    {
        $this->app = $this->installedApp();

        $page = $this->get();
        $this->assertSame(404, $page->status);
        $this->assertStringContainsString('<html lang="it">', $page->body);
        $this->assertStringContainsString('Pagina non trovata', $page->body);
        $this->assertSame(404, $this->post(['step' => '1'])->status);
        $this->assertSame(404, $this->get('/install/rewrite-check')->status);
    }

    public function test_not_installed_redirects_everything_to_install_and_rewrite_check_answers_ok(): void
    {
        $r = $this->get('/');
        $this->assertSame(302, $r->status);
        $this->assertSame('/install', $r->headers['Location']);

        $check = $this->get('/install/rewrite-check');
        $this->assertSame(200, $check->status);
        $this->assertSame('ok', $check->body);
    }

    public function test_requirements_block_when_extension_missing(): void
    {
        $this->app = $this->notInstalledApp(new RequirementsChecker(
            $this->dataDir,
            static fn (): bool => true,
            static fn (string $ext): bool => $ext !== 'pdo_mysql',
        ));

        $page = $this->get();
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('data-step="1"', $page->body);
        $this->assertStringContainsString('pdo_mysql', $page->body);
        $this->assertStringNotContainsString('Avanti', $page->body);

        $r = $this->post(['step' => '1']);
        $this->assertSame(422, $r->status);
        $this->assertStringContainsString('data-step="1"', $this->get()->body);
        // non si salta avanti dall'indirizzo
        $this->assertStringContainsString('data-step="1"', $this->get('/install', ['passo' => '2'])->body);
    }

    public function test_requirements_checker_reports_each_requirement(): void
    {
        $checker = new RequirementsChecker($this->dataDir . '/manca', static fn (): bool => false, static fn (): bool => true);
        $results = $checker->check();

        $labels = array_column($results, 'label');
        foreach (['PHP', 'pdo_mysql', 'openssl', 'mbstring', 'curl', 'fileinfo', 'data/', 'mod_rewrite'] as $needle) {
            $this->assertNotEmpty(array_filter($labels, static fn (string $l): bool => str_contains($l, $needle)), $needle);
        }
        $failed = array_values(array_filter($results, static fn (array $r): bool => !$r['ok']));
        $this->assertCount(1, $failed); // la cartella mancante viene creata; resta solo mod_rewrite
        $this->assertStringContainsString('mod_rewrite', $failed[0]['label']);
        $this->assertNotSame('', $failed[0]['hint']);
        $this->assertFalse(RequirementsChecker::allOk($results));
    }

    public function test_post_without_csrf_is_rejected(): void
    {
        $r = $this->app->handle(new Request('POST', '/install', [], ['step' => '1']));
        $this->assertSame(403, $r->status);
        $this->assertStringContainsString('data-step="1"', $this->get()->body);
    }

    public function test_bad_database_credentials_show_error(): void
    {
        $this->passRequirements();

        $r = $this->post($this->dbData(['db_pass' => 'password-sbagliata<b>']));

        $this->assertSame(422, $r->status);
        $this->assertStringContainsString('Connessione al database non riuscita: ', $r->body);
        $this->assertStringNotContainsString('password-sbagliata', $r->body);
        $this->assertStringContainsString('data-step="2"', $this->get()->body);
    }

    public function test_session_id_is_regenerated_after_database_step(): void
    {
        $this->passRequirements();
        $before = $this->session->id();

        $this->post($this->dbData(['db_pass' => 'password-sbagliata']));
        $this->assertSame($before, $this->session->id(), 'un passo 2 fallito non rigenera');

        $this->assertNextStep($this->post($this->dbData()), 3);
        $this->assertNotSame($before, $this->session->id());
    }

    public function test_step_validation_messages(): void
    {
        $this->passRequirements();
        $this->assertNextStep($this->post($this->dbData()), 3);

        $r = $this->post(['installer_password' => 'corta'] + $this->accountsData());
        $this->assertSame(422, $r->status);
        $this->assertStringContainsString('La password deve avere almeno 10 caratteri.', $r->body);
        $this->assertStringNotContainsString('password-titolare-1', $r->body);

        $r = $this->post(['owner_email' => 'non-una-email'] + $this->accountsData());
        $this->assertSame(422, $r->status);
        $this->assertStringContainsString('Email non valida.', $r->body);

        $this->assertNextStep($this->post($this->accountsData()), 4);
        $r = $this->post($this->salonData(['color_primary' => 'rosso', 'base_url' => 'ftp://x', 'timezone' => 'Europe/Atlantide', 'font' => 'comic']));
        $this->assertSame(422, $r->status);
        foreach (['Il colore deve essere nel formato #rrggbb.', "L'indirizzo deve iniziare con http:// o https://.", 'Fuso orario non valido.', 'Scegli uno dei font proposti.'] as $msg) {
            $this->assertStringContainsString(htmlspecialchars($msg, ENT_QUOTES), $r->body);
        }
    }

    public function test_full_wizard_writes_config_and_creates_users(): void
    {
        // 1. requisiti
        $page = $this->get();
        $this->assertStringContainsString('data-step="1"', $page->body);
        $this->assertStringContainsString('Avanti', $page->body);
        $this->passRequirements();

        // 2. database + migrazioni
        $this->assertNextStep($this->post($this->dbData()), 3);
        $this->assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM schema_migrations WHERE version = '001_schema.sql'"));

        // 3. account
        $this->assertNextStep($this->post($this->accountsData()), 4);

        // 4. salone
        $this->assertNextStep($this->post($this->salonData()), 5);

        // 5. email, con invio di prova all'installatore
        $page = $this->get();
        $this->assertStringContainsString('Invia email di prova', $page->body);
        $r = $this->post($this->smtpData(['action' => 'test']));
        $this->assertSame(302, $r->status);
        $this->assertCount(1, $this->mailer->sent);
        $this->assertSame('tecnico@esempio.test', $this->mailer->sent[0]['to']);
        $this->assertSame('smtps.aruba.it', $this->mailerConfigs[0]['host']);
        $this->assertSame(465, $this->mailerConfigs[0]['port']);
        $page = $this->get();
        $this->assertStringContainsString('Email di prova inviata a tecnico@esempio.test.', $page->body);
        $this->assertStringNotContainsString('segreto-smtp-123', $page->body);
        // password lasciata vuota: resta quella già inserita
        $this->assertNextStep($this->post($this->smtpData(['smtp_pass' => ''])), 6);

        // 6. Google
        $page = $this->get();
        $this->assertStringContainsString('https://salone.example/prenota/auth/google/callback', $page->body);
        $this->assertStringContainsString('guida-installazione', $page->body);
        $this->assertNextStep($this->post(['step' => '6', 'google_client_id' => 'cid.apps.googleusercontent.com', 'google_client_secret' => 'segreto-google']), 7);

        // 7. riepilogo e cron
        $page = $this->get();
        $this->assertStringContainsString('/bin/cron.php', $page->body);
        $this->assertStringContainsString('15 minuti', $page->body);
        $this->assertStringContainsString('Completa installazione', $page->body);
        $this->assertStringNotContainsString('segreto-google', $page->body);
        $this->assertStringNotContainsString('password-tecnico-1', $page->body);
        $this->assertFileDoesNotExist($this->dataDir . '/config.php');

        $r = $this->post(['step' => '7']);
        $this->assertSame(302, $r->status, $r->body);
        $this->assertSame('/admin/login', $r->headers['Location']);

        $c = InstallConfig::load($this->dataDir . '/config.php');
        $this->assertTrue($c->isInstalled());
        $this->assertSame(64, strlen($c->get('app.secret')));
        $this->assertSame('prod', $c->get('app.env'));
        $this->assertSame('https://salone.example/prenota', $c->get('app.base_url'));
        $this->assertSame('Europe/Rome', $c->get('app.timezone'));
        $this->assertSame(self::env('TEST_DB_PASS', 'booking'), $c->get('db.pass'));
        $this->assertSame('segreto-smtp-123', $c->get('smtp.pass'));
        $this->assertSame('ssl', $c->get('smtp.secure'));
        $this->assertSame('segreto-google', $c->get('google.client_secret'));
        $this->assertSame('#112233', $c->get('branding.color_primary'));
        $this->assertSame('elegante', $c->get('branding.font'));
        $this->assertSame($this->dataDir, $c->get('paths.data'));
        $this->assertSame(['installer', 'owner'], array_column(self::$db->all('SELECT role FROM admin_users ORDER BY CAST(role AS CHAR)'), 'role'));
        $this->assertSame('tecnico@esempio.test', self::$db->value("SELECT email FROM admin_users WHERE role = 'installer'"));
        $this->assertNull($this->session->get('install'));
    }

    public function test_complete_refuses_when_admin_users_already_exist(): void
    {
        $this->passRequirements();
        $this->assertNextStep($this->post($this->dbData()), 3);
        $this->assertNextStep($this->post($this->accountsData()), 4);
        $this->assertNextStep($this->post($this->salonData()), 5);
        $this->assertNextStep($this->post($this->smtpData()), 6);
        $this->assertNextStep($this->post(['step' => '6', 'google_client_id' => '', 'google_client_secret' => '']), 7);
        self::$db->insert('admin_users', ['email' => 'vecchio@salone.test', 'password_hash' => 'x', 'role' => Role::Owner->value]);

        $r = $this->post(['step' => '7']);

        $this->assertSame(422, $r->status);
        $this->assertStringContainsString('Nel database ci sono già account', $r->body);
        $this->assertFileDoesNotExist($this->dataDir . '/config.php');
        $this->assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM admin_users'));
    }

    public function test_passwords_are_kept_in_the_session_only_as_hashes(): void
    {
        $this->passRequirements();
        $this->assertNextStep($this->post($this->dbData()), 3);
        $this->assertNextStep($this->post($this->accountsData()), 4);

        $accounts = $this->session->get('install')['accounts'];
        $this->assertArrayNotHasKey('installer_password', $accounts);
        $this->assertArrayNotHasKey('owner_password', $accounts);
        $this->assertStringNotContainsString('password-tecnico-1', serialize($this->session->get('install')));
        $this->assertTrue(password_verify('password-tecnico-1', $accounts['installer_password_hash']));
        $this->assertTrue(password_verify('password-titolare-1', $accounts['owner_password_hash']));

        $this->assertNextStep($this->post($this->salonData()), 5);
        $this->assertNextStep($this->post($this->smtpData()), 6);
        $this->assertNextStep($this->post(['step' => '6', 'google_client_id' => '', 'google_client_secret' => '']), 7);
        $this->assertSame(302, $this->post(['step' => '7'])->status);
        $hash = (string) self::$db->value("SELECT password_hash FROM admin_users WHERE role = 'owner'");
        $this->assertTrue(password_verify('password-titolare-1', $hash));
    }

    public function test_complete_does_not_overwrite_a_config_written_meanwhile(): void
    {
        $this->upToSummary();
        // Un'altra installazione (altra scheda) ha appena finito.
        $other = "<?php return ['db' => ['dsn' => 'mysql:host=altro;dbname=altro']];\n";
        file_put_contents($this->dataDir . '/config.php', $other);

        $r = $this->post(['step' => '7']);

        $this->assertSame(422, $r->status);
        $this->assertStringContainsString('installazione è già stata completata', $r->body);
        $this->assertSame($other, file_get_contents($this->dataDir . '/config.php'));
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM admin_users'), 'account annullati con la transazione');
    }

    /** @return array<string, array{string}> */
    public static function notInstalledConfigs(): array
    {
        return [
            'file vuoto (installazione interrotta dopo la riserva del nome)' => [''],
            'file che non restituisce un array' => ["<?php return 1;\n"],
            'array senza database' => ["<?php return ['app' => ['env' => 'prod']];\n"],
        ];
    }

    /**
     * Una config che l'applicazione considera "non installata" (vuota, non un array, senza db.dsn) non blocca
     * l'ultimo passo: la stessa regola di App, index.php e cron (InstallConfig::isInstalled).
     * @dataProvider notInstalledConfigs
     */
    public function test_a_config_that_counts_as_not_installed_does_not_block_completion(string $content): void
    {
        $this->upToSummary();
        file_put_contents($this->dataDir . '/config.php', $content);
        $this->assertFalse(InstallConfig::load($this->dataDir . '/config.php')->isInstalled());

        $r = $this->post(['step' => '7']);

        $this->assertSame(302, $r->status, $r->body);
        $this->assertSame('/admin/login', $r->headers['Location']);
        $this->assertTrue(InstallConfig::load($this->dataDir . '/config.php')->isInstalled());
        $this->assertSame(2, (int) self::$db->value('SELECT COUNT(*) FROM admin_users'));
    }

    /** Doppio invio dell'ultimo passo: le due richieste sono messe in fila con un lock MySQL legato alla cartella dati. */
    public function test_complete_while_another_completion_holds_the_lock_gives_a_clear_message(): void
    {
        $this->upToSummary();
        $this->app->useInstallLockWait(0);
        $lock = InstallController::lockName($this->dataDir);
        $this->assertLessThanOrEqual(64, strlen($lock));
        $this->assertSame(1, (int) self::$db->value('SELECT GET_LOCK(?, 0)', [$lock]));
        try {
            $r = $this->post(['step' => '7']);
        } finally {
            self::$db->value('SELECT RELEASE_LOCK(?)', [$lock]);
        }

        $this->assertSame(422, $r->status);
        $this->assertStringContainsString('Installazione già in corso o completata', $r->body);
        $this->assertFileDoesNotExist($this->dataDir . '/config.php');
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM admin_users'));

        // Finita l'altra richiesta (lock libero) si può completare.
        $this->assertSame(302, $this->post(['step' => '7'])->status);
    }

    public function test_logo_upload_is_previewed_during_the_wizard_and_saved(): void
    {
        $this->useRenamingUploads();
        $this->passRequirements();
        $this->assertNextStep($this->post($this->dbData()), 3);
        $this->assertNextStep($this->post($this->accountsData()), 4);
        $this->assertNextStep($this->post($this->salonData(), ['logo' => $this->pngUpload()]), 5);

        $logo = $this->session->get('install')['logo'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.png$/', $logo);
        $page = $this->get('/install', ['passo' => '4']);
        // ?v= cambia a ogni nuovo caricamento e no-store evita che browser o cache intermedie tengano l'anteprima
        $this->assertStringContainsString('src="/install/logo?v=' . $logo . '"', $page->body);
        $preview = $this->get('/install/logo');
        $this->assertSame(200, $preview->status);
        $this->assertSame('image/png', $preview->headers['Content-Type']);
        $this->assertSame('no-store', $preview->headers['Cache-Control']);
        $this->assertSame(base64_decode(\Tests\Unit\Support\UploadsTest::PNG), $preview->body);

        $this->assertNextStep($this->post($this->smtpData()), 6);
        $this->assertNextStep($this->post(['step' => '6', 'google_client_id' => '', 'google_client_secret' => '']), 7);
        $this->assertSame(302, $this->post(['step' => '7'])->status);
        $this->assertSame($logo, InstallConfig::load($this->dataDir . '/config.php')->get('branding.logo'));

        $this->app = $this->installedApp();
        $this->assertSame(404, $this->get('/install/logo')->status);
        $this->assertSame(200, $this->get('/media/' . $logo)->status);
    }

    public function test_logo_preview_is_404_without_a_logo(): void
    {
        $this->assertSame(404, $this->get('/install/logo')->status);
    }

    public function test_wizard_uses_a_non_empty_base_path(): void
    {
        $_SERVER['SCRIPT_NAME'] = '/sub/index.php';
        try {
            $this->app = $this->notInstalledApp();
        } finally {
            unset($_SERVER['SCRIPT_NAME']);
        }
        $r = $this->get('/');
        $this->assertSame('/sub/install', $r->headers['Location']);
        $page = $this->get();
        $this->assertStringContainsString('action="/sub/install"', $page->body);
        $this->assertStringContainsString('href="/sub/assets/css/admin.css"', $page->body);
        $r = $this->post(['step' => '1']);
        $this->assertSame('/sub/install', $r->headers['Location']);
    }

    public function test_any_install_path_is_404_once_installed(): void
    {
        $this->app = $this->installedApp();
        foreach (['GET', 'POST'] as $method) {
            foreach (['/install/qualcosa', '/install/logo', '/install/rewrite-check'] as $path) {
                $this->assertSame(404, $this->app->handle(new Request($method, $path, [], ['_csrf' => 'x']))->status, "$method $path");
            }
        }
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
}
