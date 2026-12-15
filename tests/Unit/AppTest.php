<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\App;
use App\Config\InstallConfig;
use App\Http\Request;
use App\Http\Response;
use PHPUnit\Framework\TestCase;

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

    public function test_view_has_base_path_global_and_not_installed_has_no_db(): void
    {
        $_SERVER['SCRIPT_NAME'] = '/sub/index.php';
        $app = $this->notInstalled();
        $this->assertSame('/sub/index.php', $_SERVER['SCRIPT_NAME']);
        $this->assertSame('/sub', $app->basePath());
        $this->assertInstanceOf(\App\View::class, $app->view());
        $this->expectException(\RuntimeException::class);
        $app->db();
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
