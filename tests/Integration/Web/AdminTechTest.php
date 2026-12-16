<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\InstallConfig;
use App\Http\Response;
use App\Security\Role;
use App\Web\AdminTechController;
use Tests\Support\WebTestCase;

final class AdminTechTest extends WebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildApp(['salon_name' => 'Salone Rosa', 'color_primary' => '#1f2937', 'color_accent' => '#d4a373', 'font' => 'moderno'], [], '/index.php', [
            'smtp' => ['host' => 'smtp.hostinger.com', 'port' => 465, 'secure' => 'ssl', 'user' => 'info@salone.test', 'pass' => 'smtp-segreto-1', 'from_email' => 'info@salone.test', 'from_name' => 'Salone Rosa'],
            'google' => ['client_id' => 'cid-1', 'client_secret' => 'google-segreto-1'],
            'app' => ['secret' => str_repeat('a', 64)],
        ]);
        $this->app()->useMailerFactory(fn (array $smtp) => $this->mailer());
    }

    /** @param array<string,mixed> $o */
    private function formData(array $o = []): array
    {
        return $o + [
            '_csrf' => $this->csrf(),
            'action' => 'save',
            'salon_name' => 'Salone Blu',
            'color_primary' => '#003366',
            'color_accent' => '#ffcc00',
            'font' => 'classico',
            'base_url' => 'https://salone.test/',
            'timezone' => 'Europe/Rome',
            'smtp_host' => 'smtp.hostinger.com',
            'smtp_port' => '465',
            'smtp_secure' => 'ssl',
            'smtp_user' => 'info@salone.test',
            'smtp_pass' => '',
            'smtp_from_email' => 'info@salone.test',
            'smtp_from_name' => 'Salone Blu',
            'google_client_id' => 'cid-2',
            'google_client_secret' => '',
        ];
    }

    private function savedConfig(): InstallConfig
    {
        $this->assertFileExists($this->dataDir() . '/config.php');

        return InstallConfig::load($this->dataDir() . '/config.php');
    }

    public function test_tech_page_forbidden_for_owner(): void
    {
        $this->loginAdmin(Role::Owner);

        $this->assertSame(403, $this->request('GET', '/admin/tecnico')->status);
        $this->assertSame(403, $this->request('POST', '/admin/tecnico', $this->formData())->status);
        $this->assertFileDoesNotExist($this->dataDir() . '/config.php');
    }

    public function test_tech_page_requires_login(): void
    {
        $r = $this->request('GET', '/admin/tecnico');
        $this->assertSame(302, $r->status);
        $this->assertSame('/admin/login', $r->headers['Location']);
    }

    public function test_tech_page_shows_versions_and_no_secrets(): void
    {
        $this->loginAdmin(Role::Installer);

        $r = $this->request('GET', '/admin/tecnico');

        $this->assertSame(200, $r->status);
        $this->assertStringContainsString(trim((string) file_get_contents(__DIR__ . '/../../../VERSION')), $r->body);
        $migrations = glob(__DIR__ . '/../../../migrations/*.sql') ?: [];
        $this->assertStringContainsString(basename((string) end($migrations)), $r->body); // l'ultima migrazione applicata
        $this->assertStringContainsString('Invia email di prova', $r->body);
        $this->assertStringContainsString('smtp.hostinger.com', $r->body);
        $this->assertStringContainsString('https://salone.test/auth/google/callback', $r->body);
        $this->assertStringNotContainsString('smtp-segreto-1', $r->body);
        $this->assertStringNotContainsString('google-segreto-1', $r->body);
    }

    public function test_tech_save_preserves_hidden_keys(): void
    {
        $this->loginAdmin(Role::Installer);

        $r = $this->request('POST', '/admin/tecnico', $this->formData());

        $this->assertSame(302, $r->status, $r->body);
        $this->assertSame('/admin/tecnico', $r->headers['Location']);
        $c = $this->savedConfig();
        $this->assertSame(self::env('TEST_DB_PASS', 'booking'), $c->get('db.pass'));
        $this->assertSame(self::dsn(self::databaseName()), $c->get('db.dsn'));
        $this->assertSame(str_repeat('a', 64), $c->get('app.secret'));
        $this->assertSame('dev', $c->get('app.env'));
        $this->assertTrue($c->get('google.fake'));
        $this->assertSame($this->dataDir(), $c->get('paths.data'));
        // campi modificati
        $this->assertSame('Salone Blu', $c->get('branding.salon_name'));
        $this->assertSame('#003366', $c->get('branding.color_primary'));
        $this->assertSame('classico', $c->get('branding.font'));
        $this->assertSame('https://salone.test', $c->get('app.base_url'));
        $this->assertSame('cid-2', $c->get('google.client_id'));
        // segreti lasciati vuoti: invariati
        $this->assertSame('smtp-segreto-1', $c->get('smtp.pass'));
        $this->assertSame('google-segreto-1', $c->get('google.client_secret'));
    }

    public function test_tech_save_replaces_secret_when_given(): void
    {
        $this->loginAdmin(Role::Installer);

        $this->request('POST', '/admin/tecnico', $this->formData(['smtp_pass' => 'nuovo-segreto', 'google_client_secret' => 'nuovo-google']));

        $c = $this->savedConfig();
        $this->assertSame('nuovo-segreto', $c->get('smtp.pass'));
        $this->assertSame('nuovo-google', $c->get('google.client_secret'));
    }

    public function test_tech_save_rejects_invalid_values_without_writing(): void
    {
        $this->loginAdmin(Role::Installer);

        $r = $this->request('POST', '/admin/tecnico', $this->formData(['color_accent' => 'giallo', 'smtp_port' => '99999', 'smtp_from_email' => 'x']));

        $this->assertSame(422, $r->status);
        $this->assertStringContainsString('Il colore deve essere nel formato #rrggbb.', $r->body);
        $this->assertStringContainsString('La porta deve essere un numero tra 1 e 65535.', $r->body);
        $this->assertStringContainsString('Email non valida.', $r->body);
        $this->assertFileDoesNotExist($this->dataDir() . '/config.php');
    }

    public function test_tech_post_requires_csrf(): void
    {
        $this->loginAdmin(Role::Installer);

        $r = $this->request('POST', '/admin/tecnico', ['_csrf' => 'sbagliato'] + $this->formData());

        $this->assertSame(403, $r->status);
        $this->assertFileDoesNotExist($this->dataDir() . '/config.php');
    }

    public function test_tech_test_email_goes_to_current_installer(): void
    {
        $this->loginAdmin(Role::Installer);

        $r = $this->request('POST', '/admin/tecnico', $this->formData(['action' => 'test', 'smtp_host' => 'smtp.altro.test']));

        $this->assertSame(200, $r->status, $r->body);
        $this->assertCount(1, $this->mailer()->sent);
        $this->assertSame('installer@salone.test', $this->mailer()->sent[0]['to']);
        $this->assertStringContainsString('Email di prova inviata a installer@salone.test.', $r->body);
        // i valori provati restano nel form, senza la password
        $this->assertStringContainsString('smtp.altro.test', $r->body);
        $this->assertStringNotContainsString('smtp-segreto-1', $r->body);
        $this->assertFileDoesNotExist($this->dataDir() . '/config.php');
    }

    public function test_tech_test_email_failure_is_reported(): void
    {
        $this->loginAdmin(Role::Installer);
        $this->mailer()->failWith(new \RuntimeException('SMTP Error: Could not authenticate.'));

        $r = $this->request('POST', '/admin/tecnico', $this->formData(['action' => 'test']));

        $this->assertSame(200, $r->status, 'la pagina risponde: è la prova a non essere riuscita');
        $this->assertStringContainsString('<p class="error" role="alert">Invio non riuscito', $r->body);
        $this->assertStringNotContainsString('Could not authenticate', $r->body);
    }

    public function test_test_email_with_the_dev_file_host_in_production_explains_why(): void
    {
        $this->app()->useMailerFactory(static fn (array $smtp) => new \App\Notify\SmtpMailer(
            InstallConfig::fromArray(['smtp' => $smtp, 'app' => ['env' => 'prod']])
        ));
        $this->loginAdmin(Role::Installer);
        $log = tempnam(sys_get_temp_dir(), 'log');
        $old = ini_set('error_log', $log);
        try {
            $r = $this->request('POST', '/admin/tecnico', $this->formData(['action' => 'test', 'smtp_host' => 'file']));
            $this->assertStringContainsString('Il server SMTP «file» funziona solo in sviluppo', $r->body);
            $this->assertStringContainsString('Il server SMTP «file» funziona solo in sviluppo', (string) file_get_contents($log));
        } finally {
            ini_set('error_log', (string) $old);
            unlink($log);
        }
    }

    public function test_google_credentials_can_be_removed(): void
    {
        $this->loginAdmin(Role::Installer);
        $this->assertStringContainsString('name="google_remove"', $this->request('GET', '/admin/tecnico')->body);

        $r = $this->request('POST', '/admin/tecnico', $this->formData(['google_remove' => '1']));

        $this->assertSame(302, $r->status, $r->body);
        $c = $this->savedConfig();
        $this->assertSame('', $c->get('google.client_id'));
        $this->assertSame('', $c->get('google.client_secret'));
    }

    public function test_tech_logo_upload_and_base_path(): void
    {
        $this->rebuildApp(['salon_name' => 'Salone Rosa'], [], '/sub/index.php', [
            'smtp' => ['host' => 'smtp.hostinger.com', 'port' => 465, 'secure' => 'ssl', 'user' => 'info@salone.test', 'pass' => 'smtp-segreto-1', 'from_email' => 'info@salone.test', 'from_name' => 'Salone Rosa'],
        ]);
        $this->app()->useMailerFactory(fn (array $smtp) => $this->mailer());
        $this->app()->useUploads(new \App\Support\Uploads($this->dataDir() . '/uploads', static fn (string $f, string $t): bool => rename($f, $t)));
        $this->loginAdmin(Role::Installer);
        $page = $this->request('GET', '/admin/tecnico')->body;
        $this->assertStringContainsString('action="/sub/admin/tecnico"', $page);

        $png = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($png, base64_decode(\Tests\Unit\Support\UploadsTest::PNG));
        $r = $this->request('POST', '/admin/tecnico', $this->formData(['google_client_id' => '']), [], ['logo' => ['name' => 'l.png', 'type' => 'image/png', 'tmp_name' => $png, 'error' => UPLOAD_ERR_OK, 'size' => filesize($png)]]);
        $this->assertSame(302, $r->status, $r->body);
        $this->assertSame('/sub/admin/tecnico', $r->headers['Location']);
        $logo = (string) $this->savedConfig()->get('branding.logo');
        $this->assertFileExists($this->dataDir() . '/uploads/' . $logo);
    }

    private const PENDING_BANNER = 'Aggiornamento del database in sospeso';

    /** Simula un aggiornamento caricato via FTP: l'ultima migrazione non risulta applicata. */
    private function forgetLastMigration(): string
    {
        $last = (string) self::$db->value('SELECT version FROM schema_migrations ORDER BY version DESC LIMIT 1');
        self::$db->exec('DELETE FROM schema_migrations WHERE version = ?', [$last]);

        return $last;
    }

    private function restoreMigrations(): void
    {
        (new \App\Db\Migrator(self::$db, __DIR__ . '/../../../migrations'))->migrate();
    }

    public function test_no_banner_and_no_button_when_the_database_is_up_to_date(): void
    {
        $this->loginAdmin(Role::Installer);
        $body = $this->request('GET', '/admin/tecnico')->body;
        $this->assertStringNotContainsString(self::PENDING_BANNER, $body);
        $this->assertStringNotContainsString('Aggiorna database</button>', $body);
        $this->assertStringContainsString('Il database è aggiornato.', $body);
    }

    public function test_pending_migrations_show_a_banner_on_every_admin_page_and_log_once_per_request(): void
    {
        $last = $this->forgetLastMigration();
        $log = tempnam(sys_get_temp_dir(), 'log');
        $old = ini_set('error_log', $log);
        try {
            $this->loginAdmin(Role::Installer);
            foreach (['/admin', '/admin/impostazioni/servizi', '/admin/tecnico'] as $page) {
                $r = $this->request('GET', $page);
                $this->assertSame(200, $r->status, $page);
                $this->assertStringContainsString('Aggiornamento del database in sospeso: apri Tecnico › Aggiorna database.', $r->body, $page);
            }
            $lines = array_values(array_filter(explode("\n", (string) file_get_contents($log)), static fn ($l) => str_contains($l, $last)));
            $this->assertCount(3, $lines, 'una riga per richiesta');
            $this->assertStringContainsString('Migrazioni del database in sospeso', $lines[0]);

            $this->assertStringNotContainsString(self::PENDING_BANNER, $this->request('GET', '/admin/api/day', ['date' => '2026-12-15'])->body, 'le API restano JSON');
        } finally {
            ini_set('error_log', (string) $old);
            unlink($log);
            $this->restoreMigrations();
        }
    }

    public function test_owner_sees_the_banner_with_contact_the_technician(): void
    {
        $this->forgetLastMigration();
        try {
            $this->loginAdmin(Role::Owner);
            $body = $this->request('GET', '/admin')->body;
            $this->assertStringContainsString('Aggiornamento del database in sospeso: contatta il tecnico.', $body);
            $this->assertStringNotContainsString('apri Tecnico', $body);
        } finally {
            $this->restoreMigrations();
        }
    }

    public function test_login_page_has_no_banner(): void
    {
        $this->forgetLastMigration();
        try {
            $this->assertStringNotContainsString(self::PENDING_BANNER, $this->request('GET', '/admin/login')->body);
        } finally {
            $this->restoreMigrations();
        }
    }

    public function test_update_database_button_runs_the_pending_migrations(): void
    {
        $last = $this->forgetLastMigration();
        try {
            $this->loginAdmin(Role::Installer);
            $page = $this->request('GET', '/admin/tecnico')->body;
            $this->assertStringContainsString('Aggiornamento del database disponibile', $page);
            $this->assertStringContainsString($last, $page);
            $this->assertStringContainsString('action="/admin/tecnico/aggiorna-database"', $page);
            $this->assertStringContainsString('Aggiorna database</button>', $page);

            $r = $this->request('POST', '/admin/tecnico/aggiorna-database', ['_csrf' => $this->csrf()]);
            $this->assertSame(302, $r->status);
            $this->assertSame('/admin/tecnico', $r->headers['Location']);
            $this->assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM schema_migrations WHERE version = ?', [$last]));

            $after = $this->request('GET', '/admin/tecnico')->body;
            $this->assertStringContainsString('Database aggiornato: ' . $last . '.', $after);
            $this->assertStringNotContainsString(self::PENDING_BANNER, $after);
            $this->assertStringNotContainsString('Aggiornamento del database disponibile', $after);
        } finally {
            $this->restoreMigrations();
        }
    }

    public function test_update_database_needs_installer_and_csrf(): void
    {
        $last = $this->forgetLastMigration();
        try {
            $this->loginAdmin(Role::Owner);
            $this->assertSame(403, $this->request('POST', '/admin/tecnico/aggiorna-database', ['_csrf' => $this->csrf()])->status);
            $this->request('POST', '/admin/logout', ['_csrf' => $this->csrf()]);
            $this->loginAdmin(Role::Installer);
            $this->assertSame(403, $this->request('POST', '/admin/tecnico/aggiorna-database', ['_csrf' => 'sbagliato'])->status);
            $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM schema_migrations WHERE version = ?', [$last]));
        } finally {
            $this->restoreMigrations();
        }
    }

    public function test_failed_update_reports_the_error_and_keeps_the_migration_pending(): void
    {
        // 001 rieseguita su un database esistente fallisce (tabelle già presenti).
        self::$db->exec("DELETE FROM schema_migrations WHERE version = '001_schema.sql'");
        try {
            $this->loginAdmin(Role::Installer);
            $r = $this->request('POST', '/admin/tecnico/aggiorna-database', ['_csrf' => $this->csrf()]);
            $this->assertSame(302, $r->status);
            $page = $this->request('GET', '/admin/tecnico')->body;
            $this->assertStringContainsString('Aggiornamento non riuscito', $page);
            $this->assertStringNotContainsString('SQLSTATE', $page);
            $this->assertStringContainsString('Aggiornamento del database disponibile', $page);
            $this->assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM schema_migrations WHERE version = '001_schema.sql'"));
        } finally {
            self::$db->insert('schema_migrations', ['version' => '001_schema.sql', 'applied_at' => '2026-12-01 00:00:00']);
        }
    }

    public function test_update_database_is_refused_while_another_one_holds_the_lock(): void
    {
        $last = $this->forgetLastMigration();
        $lock = AdminTechController::migrateLockName((string) self::$db->value('SELECT DATABASE()'));
        $this->assertSame(1, (int) self::$db->value('SELECT GET_LOCK(?, 0)', [$lock]));
        try {
            $this->loginAdmin(Role::Installer);
            $this->assertSame(302, $this->request('POST', '/admin/tecnico/aggiorna-database', ['_csrf' => $this->csrf()])->status);
            $this->assertStringContainsString('Aggiornamento già in corso', $this->request('GET', '/admin/tecnico')->body);
            $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM schema_migrations WHERE version = ?', [$last]));
        } finally {
            self::$db->value('SELECT RELEASE_LOCK(?)', [$lock]);
            $this->restoreMigrations();
        }
    }

    /** MySQL 5.7 accetta nomi di lock fino a 64 caratteri: il nome del database (fino a 64) entra come hash. */
    public function test_migrate_lock_name_stays_within_64_characters(): void
    {
        $long = str_repeat('d', 64);
        $this->assertLessThanOrEqual(64, strlen(AdminTechController::migrateLockName($long)));
        $this->assertStringStartsWith('migrate:', AdminTechController::migrateLockName($long));
        $this->assertNotSame(AdminTechController::migrateLockName('booking_a'), AdminTechController::migrateLockName('booking_b'));
    }
}
