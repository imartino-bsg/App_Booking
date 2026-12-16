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
        $dir = sys_get_temp_dir() . '/cfgdir_' . bin2hex(random_bytes(5));
        mkdir($dir);
        $path = $dir . '/config.php';
        InstallConfig::write($path, ['db' => ['dsn' => 'orig']]);
        $this->lockDirectory($dir);
        try {
            InstallConfig::write($path, ['db' => ['dsn' => 'nuovo']]);
            $this->fail('attesa RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith("Impossibile salvare {$path}: file temporaneo non scritto", $e->getMessage());
        } finally {
            $this->unlockDirectory($dir);
        }
        $this->assertSame([], glob($path . '.*.tmp'));
        $this->assertSame('orig', InstallConfig::load($path)->get('db.dsn'), 'la configurazione esistente non viene toccata');
        unlink($path);
        rmdir($dir);
    }

    public function test_failed_rename_has_specific_message_and_removes_tmp(): void
    {
        // rename su una directory non vuota fallisce dopo la scrittura del file temporaneo
        $dir = sys_get_temp_dir() . '/cfgdir_' . bin2hex(random_bytes(5));
        mkdir($dir . '/sub', 0777, true);
        try {
            InstallConfig::write($dir, ['x' => 1]);
            $this->fail('attesa RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith("Impossibile salvare {$dir}: sostituzione del file non riuscita", $e->getMessage());
            $this->assertSame([], glob($dir . '.*.tmp'));
        } finally {
            rmdir($dir . '/sub');
            rmdir($dir);
        }
    }

    public function test_file_is_0640_even_with_permissive_umask(): void
    {
        $old = umask(0);
        try {
            InstallConfig::write($this->path, ['smtp' => ['pass' => 'segreta']]);
            $this->assertSame(0, umask(), 'umask del processo ripristinato');
        } finally {
            umask($old);
        }
        $this->assertSame('0640', substr(sprintf('%o', fileperms($this->path)), -4));
    }

    /** Il file temporaneo contiene le password: deve nascere già 0640, non diventarlo solo con chmod. */
    public function test_tmp_file_is_created_0640_before_chmod_and_rename(): void
    {
        $seen = [];
        $old = umask(0);
        try {
            InstallConfig::write($this->path, ['smtp' => ['pass' => 'segreta']], function (string $tmp) use (&$seen): void {
                clearstatcache();
                $seen[] = [$tmp, substr(sprintf('%o', fileperms($tmp)), -4)];
            });
        } finally {
            umask($old);
        }
        $this->assertCount(1, $seen);
        $this->assertStringStartsWith($this->path . '.', $seen[0][0]);
        $this->assertStringEndsWith('.tmp', $seen[0][0]);
        $this->assertSame('0640', $seen[0][1]);
    }

    public function test_empty_dsn_is_not_installed(): void
    {
        $this->assertFalse(InstallConfig::fromArray(['db' => ['dsn' => '']])->isInstalled());
        $this->assertFalse(InstallConfig::fromArray(['db' => ['dsn' => '  ']])->isInstalled());
        $this->assertFalse(InstallConfig::fromArray(['db' => ['dsn' => null]])->isInstalled());
        $this->assertFalse(InstallConfig::fromArray(['db' => []])->isInstalled());
        $this->assertTrue(InstallConfig::fromArray(['db' => ['dsn' => 'mysql:host=x']])->isInstalled());
    }

    public function test_file_not_returning_an_array_is_empty_config(): void
    {
        file_put_contents($this->path, "<?php return 'x';\n");
        $this->assertSame([], InstallConfig::load($this->path)->all());
    }

    /** Rende la cartella non scrivibile; da root i permessi non bastano e serve l'attributo immutabile. */
    private function lockDirectory(string $dir): void
    {
        chmod($dir, 0555);
        clearstatcache();
        if (!$this->canCreateIn($dir)) {
            return;
        }
        exec('chattr +i ' . escapeshellarg($dir) . ' 2>/dev/null');
        if (!$this->canCreateIn($dir)) {
            return;
        }
        $this->unlockDirectory($dir);
        $this->markTestSkipped('impossibile rendere la cartella non scrivibile in questo ambiente');
    }

    private function unlockDirectory(string $dir): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            exec('chattr -i ' . escapeshellarg($dir) . ' 2>/dev/null');
        }
        chmod($dir, 0755);
    }

    private function canCreateIn(string $dir): bool
    {
        $probe = $dir . '/.probe';
        if (@touch($probe)) {
            unlink($probe);

            return true;
        }

        return false;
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
