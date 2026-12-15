<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use App\Security\Session;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class SessionTest extends TestCase
{
    private const INI = ['session.save_path', 'session.gc_maxlifetime', 'session.gc_probability', 'session.gc_divisor'];

    private string $dir;
    /** @var array<string,string|false> */
    private array $oldIni = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/session_test_' . bin2hex(random_bytes(5));
        foreach (self::INI as $k) {
            $this->oldIni[$k] = ini_get($k);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->oldIni as $k => $v) {
            ini_set($k, (string) $v);
        }
        @rmdir($this->dir . '/sessions');
        @rmdir($this->dir);
    }

    /** Processo separato: le impostazioni di sessione non si possono cambiare se un altro test ha una sessione attiva. */
    #[RunInSeparateProcess]
    public function test_storage_uses_private_save_path_and_own_garbage_collection(): void
    {
        $s = Session::lazy(true, '/', $this->dir . '/sessions');
        $this->assertSame($this->dir . '/sessions', $s->savePath());

        $s->prepareStorage();

        $this->assertDirectoryExists($this->dir . '/sessions');
        $this->assertSame('0700', substr(sprintf('%o', fileperms($this->dir . '/sessions')), -4));
        $this->assertSame($this->dir . '/sessions', ini_get('session.save_path'));
        $this->assertSame('43200', ini_get('session.gc_maxlifetime'));
        $this->assertSame('1', ini_get('session.gc_probability'));
        $this->assertSame('100', ini_get('session.gc_divisor'));
    }

    public function test_test_session_has_no_save_path(): void
    {
        $this->assertNull(Session::forTesting()->savePath());
    }
}
