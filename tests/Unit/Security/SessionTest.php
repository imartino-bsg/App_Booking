<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use App\Security\Session;
use LogicException;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SessionHandlerInterface;

/**
 * I test con la sessione PHP reale girano in un processo separato: le impostazioni di sessione non si possono
 * cambiare con una sessione attiva e session_start() non deve trovare header già inviati.
 */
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
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        foreach ($this->oldIni as $k => $v) {
            ini_set($k, (string) $v);
        }
        array_map('unlink', glob($this->dir . '/sessions/sess_*') ?: []);
        @rmdir($this->dir . '/sessions');
        @rmdir($this->dir);
    }

    private function real(): Session
    {
        return Session::lazy(false, '/', $this->dir . '/sessions');
    }

    #[RunInSeparateProcess]
    public function test_storage_uses_private_save_path_and_own_garbage_collection(): void
    {
        $s = $this->real();
        $this->assertSame($this->dir . '/sessions', $s->savePath());

        $s->prepareStorage();

        $this->assertDirectoryExists($this->dir . '/sessions');
        $this->assertSame('0750', substr(sprintf('%o', fileperms($this->dir . '/sessions')), -4));
        $this->assertSame($this->dir . '/sessions', ini_get('session.save_path'));
        $this->assertSame('43200', ini_get('session.gc_maxlifetime'));
        $this->assertSame('1', ini_get('session.gc_probability'));
        $this->assertSame('100', ini_get('session.gc_divisor'));
    }

    /** Con un gestore diverso dai file (redis, memcached, gestore utente) save_path ha un altro significato: non va toccato. */
    #[RunInSeparateProcess]
    public function test_save_path_is_left_alone_when_handler_is_not_files(): void
    {
        session_set_save_handler(self::handler(open: true));
        ini_set('session.save_path', 'tcp://127.0.0.1:6379');

        $this->real()->prepareStorage();

        $this->assertSame('tcp://127.0.0.1:6379', ini_get('session.save_path'));
        $this->assertDirectoryDoesNotExist($this->dir . '/sessions');
    }

    #[RunInSeparateProcess]
    public function test_failed_session_start_throws(): void
    {
        session_set_save_handler(self::handler(open: false));
        $s = $this->real();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Sessione non avviata');
        $s->set('a', 1);
    }

    #[RunInSeparateProcess]
    public function test_reads_without_session_cookie_do_not_start_the_session(): void
    {
        $_COOKIE = [];
        $s = $this->real();

        $this->assertSame('d', $s->get('k', 'd'));
        $this->assertFalse($s->has('k'));
        $this->assertNull($s->flash('notice'));
        $s->remove('k');
        $this->assertSame(PHP_SESSION_NONE, session_status(), 'nessun cookie inviato ai visitatori anonimi');

        $s->set('k', 'v');
        $this->assertSame(PHP_SESSION_ACTIVE, session_status());
        $this->assertTrue($s->has('k'));
    }

    #[RunInSeparateProcess]
    public function test_reads_with_session_cookie_load_the_session(): void
    {
        $writer = $this->real();
        $writer->set('k', 'salvato');
        $id = $writer->id();
        $writer->close();

        // Nuova richiesta con il cookie: in CLI PHP non rilegge $_COOKIE modificato, l'id si passa a mano.
        $_COOKIE[session_name()] = $id;
        session_id($id);
        $reader = $this->real();
        $this->assertSame('salvato', $reader->get('k'));
        $this->assertTrue($reader->has('k'));
    }

    #[RunInSeparateProcess]
    public function test_write_after_close_needs_explicit_reopen(): void
    {
        $s = $this->real();
        $s->set('k', 'prima');
        $s->close();
        $this->assertSame(PHP_SESSION_NONE, session_status());
        $this->assertSame('prima', $s->get('k'), 'le letture dopo la chiusura usano i dati già caricati');
        $this->assertSame(PHP_SESSION_NONE, session_status(), 'e non riaprono la sessione');

        try {
            $s->set('k', 'dopo');
            $this->fail('scrittura dopo close() senza reopen()');
        } catch (LogicException) {
        }

        $s->reopen();
        $s->set('k', 'dopo');
        $id = $s->id();
        $s->close();

        // Il valore scritto dopo la riapertura è davvero salvato (nuova richiesta con lo stesso id).
        $_COOKIE[session_name()] = $id;
        session_id($id);
        $_SESSION = [];
        $this->assertSame('dopo', $this->real()->get('k'));
    }

    public function test_memory_session_enforces_reopen_too(): void
    {
        $s = Session::forTesting();
        $s->set('k', 1);
        $s->close();
        $this->assertSame(1, $s->get('k'));
        foreach ([fn () => $s->set('k', 2), fn () => $s->remove('k'), fn () => $s->flash('m', 'x'), fn () => $s->regenerate()] as $write) {
            try {
                $write();
                $this->fail('scrittura dopo close() senza reopen()');
            } catch (LogicException) {
            }
        }
        $s->reopen();
        $s->set('k', 2);
        $this->assertSame(2, $s->get('k'));
    }

    public function test_test_session_has_no_save_path(): void
    {
        $this->assertNull(Session::forTesting()->savePath());
    }

    public function test_session_flash_is_read_once(): void
    {
        $s = Session::forTesting();
        $s->flash('msg', 'ciao');

        $this->assertSame('ciao', $s->flash('msg'));
        $this->assertNull($s->flash('msg'));
    }

    public function test_session_get_set_has_remove(): void
    {
        $s = Session::forTesting();
        $this->assertSame('d', $s->get('k', 'd'));
        $this->assertFalse($s->has('k'));
        $s->set('k', 5);
        $this->assertSame(5, $s->get('k'));
        $this->assertTrue($s->has('k'));
        $s->remove('k');
        $this->assertNull($s->get('k'));
        $this->assertFalse($s->has('k'));
    }

    private static function handler(bool $open): SessionHandlerInterface
    {
        return new class ($open) implements SessionHandlerInterface {
            /** @var array<string,string> */
            private array $data = [];

            public function __construct(private readonly bool $open)
            {
            }

            public function open(string $path, string $name): bool
            {
                return $this->open;
            }

            public function close(): bool
            {
                return true;
            }

            public function read(string $id): string|false
            {
                return $this->data[$id] ?? '';
            }

            public function write(string $id, string $data): bool
            {
                $this->data[$id] = $data;

                return true;
            }

            public function destroy(string $id): bool
            {
                return true;
            }

            public function gc(int $max_lifetime): int|false
            {
                return 0;
            }
        };
    }
}
