<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Db\Database;
use App\Db\Migrator;
use PDO;
use PHPUnit\Framework\TestCase;

abstract class DbTestCase extends TestCase
{
    protected static Database $db;

    public static function databaseName(): string
    {
        return self::env('TEST_DB_NAME', 'booking_test');
    }

    public static function dsn(?string $dbName = null): string
    {
        $dsn = 'mysql:host=' . self::env('TEST_DB_HOST', '127.0.0.1') . ';charset=utf8mb4';
        return $dbName === null ? $dsn : $dsn . ';dbname=' . $dbName;
    }

    public static function env(string $name, string $default): string
    {
        $value = getenv($name);
        return ($value === false || $value === '') ? $default : $value;
    }

    public static function setUpBeforeClass(): void
    {
        $name = self::databaseName();
        $server = Database::connect(
            self::dsn(),
            self::env('TEST_DB_USER', 'booking'),
            self::env('TEST_DB_PASS', 'booking')
        );
        $server->exec("DROP DATABASE IF EXISTS `$name`");
        $server->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        self::$db = Database::connect(
            self::dsn($name),
            self::env('TEST_DB_USER', 'booking'),
            self::env('TEST_DB_PASS', 'booking')
        );
        (new Migrator(self::$db, __DIR__ . '/../../migrations'))->migrate();
    }

    protected function setUp(): void
    {
        $pdo = self::$db->pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
            foreach ($tables as $table) {
                if ($table !== 'schema_migrations') {
                    $pdo->exec("TRUNCATE TABLE `$table`");
                }
            }
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }
}
