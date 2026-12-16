<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** bin/cron.php eseguito come lo esegue il cron dell'hosting. */
final class CronScriptTest extends TestCase
{
    private string $config = '';
    private string $log = '';

    protected function setUp(): void
    {
        $this->config = sys_get_temp_dir() . '/cron_cfg_' . bin2hex(random_bytes(5)) . '.php';
        $this->log = sys_get_temp_dir() . '/cron_log_' . bin2hex(random_bytes(5)) . '.log';
    }

    protected function tearDown(): void
    {
        @unlink($this->config);
        @unlink($this->log);
    }

    /** @return array{int,string} codice d'uscita e stderr */
    private function runCron(): array
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -d log_errors=1 -d error_log=' . escapeshellarg($this->log)
            . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/cron.php') . ' ' . escapeshellarg($this->config);
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($p), $err];
    }

    public function test_failure_while_building_the_app_is_logged_and_exits_1(): void
    {
        file_put_contents($this->config, "<?php throw new RuntimeException('config rotta');\n");

        [$code, $err] = $this->runCron();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Errore cron: config rotta', $err);
        $this->assertStringContainsString('Errore cron: config rotta', (string) @file_get_contents($this->log), 'errore nel registro di PHP');
    }

    public function test_not_installed_exits_1(): void
    {
        file_put_contents($this->config, "<?php return [];\n");

        [$code, $err] = $this->runCron();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Applicazione non installata', $err);
    }
}
