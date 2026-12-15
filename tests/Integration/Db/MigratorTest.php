<?php

declare(strict_types=1);

namespace Tests\Integration\Db;

use App\Db\Database;
use App\Db\Migrator;
use PHPUnit\Framework\TestCase;
use Tests\Support\DbTestCase;

final class MigratorTest extends TestCase
{
    private const DB = 'booking_migrator_test';

    private Database $db;

    protected function setUp(): void
    {
        $user = DbTestCase::env('TEST_DB_USER', 'booking');
        $pass = DbTestCase::env('TEST_DB_PASS', 'booking');
        $server = Database::connect(DbTestCase::dsn(), $user, $pass);
        $server->exec('DROP DATABASE IF EXISTS `' . self::DB . '`');
        $server->exec('CREATE DATABASE `' . self::DB . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $this->db = Database::connect(DbTestCase::dsn(self::DB), $user, $pass);
    }

    public function test_applies_pending_migrations_and_records_them(): void
    {
        $applied = (new Migrator($this->db, __DIR__ . '/../../../migrations'))->migrate();

        $this->assertSame(['001_schema.sql'], $applied);
        $this->assertSame('001_schema.sql', $this->db->value('SELECT version FROM schema_migrations'));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM appointments'));
    }

    public function test_second_run_applies_nothing(): void
    {
        $migrator = new Migrator($this->db, __DIR__ . '/../../../migrations');
        $migrator->migrate();

        $this->assertSame([], $migrator->migrate());
    }
}
