<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Config\InstallConfig;
use PHPUnit\Framework\TestCase;

/** bin/dev-seed.php cancella tutte le tabelle: parte solo su un database di sviluppo booking_*. */
final class DevSeedScriptTest extends TestCase
{
    private string $config = '';

    protected function setUp(): void
    {
        $this->config = sys_get_temp_dir() . '/seed_cfg_' . bin2hex(random_bytes(5)) . '.php';
    }

    protected function tearDown(): void
    {
        @unlink($this->config);
    }

    /** @return array{int,string} codice d'uscita e stderr */
    private function runSeed(string $dsn): array
    {
        // Host irraggiungibile: se il controllo mancasse, lo script fallirebbe sulla connessione con un altro messaggio.
        InstallConfig::write($this->config, ['db' => ['dsn' => $dsn, 'user' => 'x', 'pass' => 'x'], 'app' => ['env' => 'dev']]);
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/dev-seed.php') . ' ' . escapeshellarg($this->config);
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($p), $err];
    }

    public function test_refuses_databases_whose_name_does_not_start_with_booking_(): void
    {
        foreach ([
            'mysql:host=127.0.0.1;port=1;dbname=salone_produzione;charset=utf8mb4',
            'mysql:host=127.0.0.1;port=1;charset=utf8mb4',
            'mysql:host=127.0.0.1;port=1;dbname=Booking_dev',
        ] as $dsn) {
            [$code, $err] = $this->runSeed($dsn);
            $this->assertSame(1, $code, $dsn);
            $this->assertStringContainsString('dev-seed: rifiuto di cancellare il database', $err, $dsn);
        }
    }
}
