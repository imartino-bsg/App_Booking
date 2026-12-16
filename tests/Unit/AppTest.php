<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\App;
use App\Config\InstallConfig;
use App\Http\Request;
use App\Http\Response;
use PHPUnit\Framework\TestCase;
use Tests\Support\DbTestCase;

final class AppTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/app_cfg_' . bin2hex(random_bytes(5)) . '.php';
        unset($_SERVER['SCRIPT_NAME']);
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        unset($_SERVER['SCRIPT_NAME']);
    }

    private function installed(): App
    {
        InstallConfig::write($this->path, ['db' => ['dsn' => 'mysql:host=127.0.0.1']]);

        return new App(InstallConfig::load($this->path));
    }

    private function notInstalled(): App
    {
        return new App(InstallConfig::load('/tmp/nope.php'));
    }

    public function test_sessions_are_stored_under_the_data_folder(): void
    {
        InstallConfig::write($this->path, ['db' => ['dsn' => 'mysql:host=127.0.0.1'], 'paths' => ['data' => '/srv/salone/data']]);
        $app = new App(InstallConfig::load($this->path));

        $this->assertSame('/srv/salone/data/sessions', $app->session()->savePath());
    }

    public function test_unknown_route_returns_404_when_installed(): void
    {
        $this->assertSame(404, $this->installed()->handle(new Request('GET', '/nope'))->status);
    }

    public function test_every_response_has_security_headers(): void
    {
        $app = $this->notInstalled();
        $app->router()->add('GET', '/install', fn () => Response::html('<p>ok</p>'));
        $app->router()->add('GET', '/install/dati', fn () => Response::json(['ok' => true]));
        $app->router()->add('GET', '/install/vecchia', fn () => new Response(200, 'x', ['X-Frame-Options' => 'DENY']));
        foreach ([
            $app->handle(new Request('GET', '/install')),
            $app->handle(new Request('GET', '/install/dati')),
            $app->handle(new Request('GET', '/prenota')), // redirect alla procedura guidata
            $this->installed()->handle(new Request('GET', '/nope')),
        ] as $res) {
            $this->assertSame('SAMEORIGIN', $res->headers['X-Frame-Options'] ?? null);
            $this->assertSame('nosniff', $res->headers['X-Content-Type-Options'] ?? null);
            $this->assertSame('same-origin', $res->headers['Referrer-Policy'] ?? null);
        }
        $this->assertSame('DENY', $app->handle(new Request('GET', '/install/vecchia'))->headers['X-Frame-Options'], 'un valore più restrittivo del controller resta');
    }

    public function test_router_404_and_405_are_full_pages_or_json_for_api(): void
    {
        $app = $this->installed();
        $page = $app->handle(new Request('GET', '/nope'));
        $this->assertSame(404, $page->status);
        $this->assertStringContainsString('<html lang="it">', $page->body);
        $this->assertStringContainsString('Pagina non trovata', $page->body);

        $method = $app->handle(new Request('PUT', '/privacy'));
        $this->assertSame(405, $method->status);
        $this->assertStringContainsString('<html lang="it">', $method->body);
        $this->assertStringContainsString('Richiesta non consentita', $method->body);

        $api = $app->handle(new Request('GET', '/api/nope'));
        $this->assertSame(404, $api->status);
        $this->assertSame(['error' => 'Non trovato'], json_decode($api->body, true));
        $apiMethod = $app->handle(new Request('DELETE', '/admin/api/day'));
        $this->assertSame(405, $apiMethod->status);
        $this->assertSame(['error' => 'Metodo non consentito'], json_decode($apiMethod->body, true));
    }

    public function test_head_on_google_routes_is_405_and_leaves_oauth_state_alone(): void
    {
        $app = $this->installed();
        $session = \App\Security\Session::forTesting();
        $session->set('google_state', 'stato-in-corso');
        $app->useSession($session);
        $this->assertSame(405, $app->handle(new Request('HEAD', '/auth/google/callback', ['state' => 'x', 'code' => 'y']))->status);
        $this->assertSame(405, $app->handle(new Request('HEAD', '/auth/google'))->status);
        $this->assertSame('stato-in-corso', $session->get('google_state'));
    }

    public function test_not_installed_redirects_to_install(): void
    {
        $res = $this->notInstalled()->handle(new Request('GET', '/prenota'));
        $this->assertSame(302, $res->status);
        $this->assertSame('/install', $res->headers['Location']);
    }

    public function test_not_installed_redirect_uses_base_path(): void
    {
        $_SERVER['SCRIPT_NAME'] = '/sub/index.php';
        $res = $this->notInstalled()->handle(new Request('GET', '/'));
        $this->assertSame('/sub/install', $res->headers['Location']);
    }

    public function test_not_installed_lets_install_and_assets_through(): void
    {
        $app = $this->notInstalled();
        $app->useSession(\App\Security\Session::forTesting()); // la pagina della procedura guidata scrive il token CSRF
        $app->router()->add('GET', '/install', fn () => Response::html('ok'));
        $this->assertSame(200, $app->handle(new Request('GET', '/install'))->status);
        $this->assertSame(404, $app->handle(new Request('GET', '/assets/css/x.css'))->status);
    }

    public function test_view_has_base_path_global(): void
    {
        $_SERVER['SCRIPT_NAME'] = '/sub/index.php';
        $app = $this->notInstalled();
        $this->assertSame('/sub', $app->basePath());
        // Il layout costruisce gli indirizzi degli asset dal global basePath, senza che il controller lo passi.
        $html = $app->view()->render('layout/public', ['title' => 'T']);
        $this->assertStringContainsString('href="/sub/assets/css/base.css"', $html);
    }

    public function test_not_installed_has_no_db(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->notInstalled()->db();
    }

    public function test_db_connects_once_with_configured_credentials(): void
    {
        InstallConfig::write($this->path, ['db' => [
            'dsn' => DbTestCase::dsn(DbTestCase::databaseName()),
            'user' => DbTestCase::env('TEST_DB_USER', 'booking'),
            'pass' => DbTestCase::env('TEST_DB_PASS', 'booking'),
        ]]);
        $app = new App(InstallConfig::load($this->path));

        $db = $app->db();
        $this->assertSame(DbTestCase::databaseName(), $db->value('SELECT DATABASE()'));
        $this->assertSame($db, $app->db(), 'una sola connessione per richiesta');
    }

    public function test_use_session_rebuilds_controllers_holding_the_old_session(): void
    {
        $app = $this->notInstalled();
        $app->useRequirementsChecker(new \App\Install\RequirementsChecker(sys_get_temp_dir(), static fn (): bool => true));
        $first = \App\Security\Session::forTesting();
        $app->useSession($first);
        $this->assertSame(200, $app->handle(new Request('GET', '/install'))->status);
        $this->assertIsString($first->get('_csrf'));

        $second = \App\Security\Session::forTesting();
        $app->useSession($second);
        $this->assertSame(200, $app->handle(new Request('GET', '/install'))->status);
        $this->assertIsString($second->get('_csrf'), 'la procedura guidata usa la nuova sessione');
    }

    public function test_constructor_sets_default_timezone_from_config(): void
    {
        $previous = date_default_timezone_get();
        try {
            InstallConfig::write($this->path, ['app' => ['timezone' => 'America/New_York']]);
            new App(InstallConfig::load($this->path));
            $this->assertSame('America/New_York', date_default_timezone_get());

            new App(InstallConfig::load('/tmp/nope.php'));
            $this->assertSame('Europe/Rome', date_default_timezone_get());
        } finally {
            date_default_timezone_set($previous);
        }
    }
}
