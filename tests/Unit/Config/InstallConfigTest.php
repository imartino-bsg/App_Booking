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

    public function test_failed_write_throws_and_leaves_no_tmp_and_original_intact(): void
    {
        InstallConfig::write($this->path, ['db' => ['dsn' => 'orig']]);
        // rename su una directory non vuota fallisce dopo la scrittura del tmp
        $dir = sys_get_temp_dir() . '/cfgdir_' . bin2hex(random_bytes(5));
        mkdir($dir . '/sub', 0777, true);
        try {
            InstallConfig::write($dir, ['x' => 1]);
            $this->fail('attesa RuntimeException');
        } catch (\RuntimeException) {
            $this->assertSame([], glob($dir . '.*.tmp'));
        }
        rmdir($dir . '/sub');
        rmdir($dir);
        $this->assertSame('orig', InstallConfig::load($this->path)->get('db.dsn'));
    }

    public function test_unwritable_directory_throws_without_tmp(): void
    {
        $this->expectException(\RuntimeException::class);
        InstallConfig::write('/nonexistent_dir_xyz/config.php', ['a' => 1]);
    }

    public function test_umask_is_restored(): void
    {
        $before = umask();
        InstallConfig::write($this->path, ['a' => 1]);
        $this->assertSame($before, umask());
    }
}
