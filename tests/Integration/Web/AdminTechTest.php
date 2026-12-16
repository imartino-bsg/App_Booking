<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\InstallConfig;
use App\Http\Response;
use App\Security\Role;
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

        $this->assertStringContainsString('Invio non riuscito', $r->body);
        $this->assertStringNotContainsString('Could not authenticate', $r->body);
    }
}
