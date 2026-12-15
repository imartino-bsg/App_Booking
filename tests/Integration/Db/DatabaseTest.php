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

    public function test_setup_truncates_fk_linked_tables(): void
    {
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM operators'));
    }
}
