<?php

declare(strict_types=1);

namespace Tests\Integration\Db;

use App\Db\Database;
use RuntimeException;
use Tests\Support\DbTestCase;

final class DatabaseTest extends DbTestCase
{
    public function test_transaction_rolls_back_on_exception(): void
    {
        try {
            self::$db->transaction(function (Database $d) {
                $d->insert('settings', ['name' => 'x', 'value' => '1']);
                throw new RuntimeException('boom');
            });
            $this->fail('exception expected');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }
        $this->assertNull(self::$db->one("SELECT * FROM settings WHERE name='x'"));
    }

    public function test_transaction_commits_and_returns_callback_value(): void
    {
        $result = self::$db->transaction(function (Database $d) {
            $d->insert('settings', ['name' => 'y', 'value' => '2']);
            return 'ok';
        });

        $this->assertSame('ok', $result);
        $this->assertSame('2', self::$db->value("SELECT value FROM settings WHERE name='y'"));
    }

    public function test_insert_returns_id_and_update_counts_rows(): void
    {
        $id = self::$db->insert('operators', ['name' => 'Anna']);
        $this->assertGreaterThan(0, $id);

        $this->assertSame(1, self::$db->update('operators', ['name' => 'Anna B.'], ['id' => $id]));
        $this->assertSame('Anna B.', self::$db->value('SELECT name FROM operators WHERE id = ?', [$id]));
    }

    public function test_all_one_value_exec_with_params(): void
    {
        self::$db->insert('operators', ['name' => 'A']);
        self::$db->insert('operators', ['name' => 'B']);

        $this->assertCount(2, self::$db->all('SELECT * FROM operators ORDER BY id'));
        $this->assertSame('B', self::$db->one('SELECT * FROM operators WHERE name = :n', ['n' => 'B'])['name']);
        $this->assertNull(self::$db->one('SELECT * FROM operators WHERE name = ?', ['Z']));
        $this->assertSame(2, (int) self::$db->value('SELECT COUNT(*) FROM operators'));
        $this->assertSame(2, self::$db->exec('UPDATE operators SET active = 0'));
    }

    public function test_foreign_keys_are_enforced(): void
    {
        $this->expectException(\PDOException::class);
        self::$db->insert('operator_shifts', ['operator_id' => 999, 'weekday' => 1, 'start_time' => '09:00', 'end_time' => '12:00']);
    }

    public function test_connection_failure_does_not_expose_credentials(): void
    {
        $user = self::env('TEST_DB_USER', 'booking');
        // Come su un hosting con le impostazioni di sviluppo: argomenti nello stack trace, stringhe intere.
        $old = ini_set('zend.exception_ignore_args', '0');
        $oldLen = ini_set('zend.exception_string_param_max_len', '1000000');
        try {
            Database::connect(self::dsn(), $user, 'pw-SEGRETA-9');
            $this->fail('eccezione attesa');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('[1045]', $e->getMessage(), 'resta il codice utile alla diagnosi');
            $this->assertStringNotContainsString('pw-SEGRETA-9', $e->getMessage());
            $this->assertStringNotContainsString("'" . $user . "'@", $e->getMessage());
            $this->assertNull($e->getPrevious(), "l'eccezione originale (con gli argomenti di PDO) non va incatenata");
            if (PHP_VERSION_ID >= 80200) { // #[\SensitiveParameter] esiste da PHP 8.2
                $this->assertStringNotContainsString('pw-SEGRETA-9', $e->getTraceAsString());
                $this->assertStringNotContainsString("'" . $user . "'", $e->getTraceAsString());
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $old);
            ini_set('zend.exception_string_param_max_len', (string) $oldLen);
        }
    }

    public function test_setup_truncates_fk_linked_tables(): void
    {
        $op = self::$db->insert('operators', ['name' => 'Anna']);
        self::$db->insert('operator_shifts', ['operator_id' => $op, 'weekday' => 1, 'start_time' => '09:00', 'end_time' => '12:00']);
        self::$db->insert('settings', ['name' => 'z', 'value' => '1']);

        $this->setUp(); // la stessa pulizia che precede ogni test

        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM operators'));
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM operator_shifts'), 'tabella figlia svuotata nonostante la FK');
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM settings'));
        $this->assertSame(1, (int) self::$db->value('SELECT @@FOREIGN_KEY_CHECKS'), 'controllo delle FK riattivato');
        $this->assertSame(1, self::$db->insert('operators', ['name' => 'B']), 'TRUNCATE riparte dal primo id');
    }

    public function test_insert_rejects_empty_row(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::$db->insert('operators', []);
    }

    public function test_update_rejects_empty_row(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::$db->update('operators', [], ['id' => 1]);
    }

    public function test_update_rejects_empty_where_and_changes_nothing(): void
    {
        self::$db->insert('operators', ['name' => 'A']);
        self::$db->insert('operators', ['name' => 'B']);
        try {
            self::$db->update('operators', ['name' => 'Tutti'], []);
            $this->fail('eccezione attesa: un UPDATE senza WHERE cambierebbe ogni riga');
        } catch (\InvalidArgumentException) {
        }
        $this->assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM operators WHERE name = 'Tutti'"));
    }
}
