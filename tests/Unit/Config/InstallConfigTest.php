<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\InstallConfig;
use PHPUnit\Framework\TestCase;

final class InstallConfigTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/cfg_' . bin2hex(random_bytes(5)) . '.php';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function test_missing_file_is_not_installed(): void
    {
        $c = InstallConfig::load('/tmp/nope.php');
        $this->assertFalse($c->isInstalled());
        $this->assertSame([], $c->all());
    }

    public function test_write_then_load_round_trip_with_quotes(): void
    {
        InstallConfig::write($this->path, ['db' => ['dsn' => 'mysql:host=x'], 'smtp' => ['pass' => "a'b\"c\\d"]]);
        $c = InstallConfig::load($this->path);
        $this->assertTrue($c->isInstalled());
        $this->assertSame("a'b\"c\\d", $c->get('smtp.pass'));
        $this->assertSame('fallback', $c->get('google.client_id', 'fallback'));
        $this->assertSame('0640', substr(sprintf('%o', fileperms($this->path)), -4));
        $this->assertSame([], glob($this->path . '.*.tmp'));
    }

    public function test_is_dev(): void
    {
        InstallConfig::write($this->path, ['app' => ['env' => 'dev']]);
        $this->assertTrue(InstallConfig::load($this->path)->isDev());
        $this->assertFalse(InstallConfig::load('/tmp/nope.php')->isDev());
    }
}
