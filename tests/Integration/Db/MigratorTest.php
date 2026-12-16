<?php

declare(strict_types=1);

namespace Tests\Integration\Db;

use App\Db\Database;
use App\Db\Migrator;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\DbTestCase;

final class MigratorTest extends TestCase
{
    private const DB = 'booking_migrator_test';

    private Database $server;
    private Database $db;
    private string $dir = '';

    protected function setUp(): void
    {
        $user = DbTestCase::env('TEST_DB_USER', 'booking');
        $pass = DbTestCase::env('TEST_DB_PASS', 'booking');
        $this->server = Database::connect(DbTestCase::dsn(), $user, $pass);
        $this->server->exec('DROP DATABASE IF EXISTS `' . self::DB . '`');
        $this->server->exec('CREATE DATABASE `' . self::DB . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $this->db = Database::connect(DbTestCase::dsn(self::DB), $user, $pass);
    }

    protected function tearDown(): void
    {
        $this->server->exec('DROP DATABASE IF EXISTS `' . self::DB . '`');
        if ($this->dir !== '') {
            array_map('unlink', glob($this->dir . '/*') ?: []);
            rmdir($this->dir);
        }
    }

    /** @param array<string,string> $files nome => contenuto */
    private function migrations(array $files): string
    {
        $this->dir = sys_get_temp_dir() . '/migr-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        foreach ($files as $name => $sql) {
            file_put_contents($this->dir . '/' . $name, $sql);
        }

        return $this->dir;
    }

    public function test_applies_pending_migrations_and_records_them(): void
    {
        $applied = (new Migrator($this->db, __DIR__ . '/../../../migrations'))->migrate();

        $this->assertSame(['001_schema.sql', '002_promemoria.sql', '003_invii_in_corso.sql', '004_telefoni.sql', '005_richiesta_cancellazione.sql'], $applied);
        $this->assertSame(['001_schema.sql', '002_promemoria.sql', '003_invii_in_corso.sql', '004_telefoni.sql', '005_richiesta_cancellazione.sql'], array_column($this->db->all('SELECT version FROM schema_migrations ORDER BY version'), 'version'));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM appointments'));
    }

    public function test_pending_lists_files_not_yet_applied_without_changing_anything(): void
    {
        $dir = $this->migrations([
            '001_a.sql' => 'CREATE TABLE a (id INT) ENGINE=InnoDB;',
            '002_b.sql' => 'CREATE TABLE b (id INT) ENGINE=InnoDB;',
        ]);
        $migrator = new Migrator($this->db, $dir);
        $this->assertSame(['001_a.sql', '002_b.sql'], $migrator->pending(), 'database vuoto, nemmeno schema_migrations');
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()"));

        $migrator->migrate();
        $this->assertSame([], $migrator->pending());
        file_put_contents($dir . '/003_c.sql', 'CREATE TABLE c (id INT) ENGINE=InnoDB;');
        $this->assertSame(['003_c.sql'], $migrator->pending());
    }

    public function test_second_run_applies_nothing(): void
    {
        $migrator = new Migrator($this->db, __DIR__ . '/../../../migrations');
        $migrator->migrate();

        $this->assertSame([], $migrator->migrate());
    }

    public function test_semicolons_inside_strings_and_comments_do_not_split_statements(): void
    {
        $dir = $this->migrations(['001_t.sql' => <<<'SQL'
            -- tabella di prova; con punto e virgola nel commento
            CREATE TABLE t (id INT PRIMARY KEY, txt VARCHAR(100) NOT NULL) ENGINE=InnoDB;
            /* blocco di commento; anche qui
               su più righe; */
            INSERT INTO t VALUES (1, 'uno; due'), (2, 'l''apostrofo; resta'); INSERT INTO t VALUES (3, "doppie; virgolette");
            # commento con cancelletto;
            INSERT INTO t VALUES (4, 'barra \'; finta chiusura');
            INSERT INTO t VALUES (5, '-- non è un commento; /* neanche questo */')
            SQL]);

        (new Migrator($this->db, $dir))->migrate();

        $this->assertSame(
            [
                'uno; due',
                "l'apostrofo; resta",
                'doppie; virgolette',
                "barra '; finta chiusura",
                '-- non è un commento; /* neanche questo */',
            ],
            array_column($this->db->all('SELECT txt FROM t ORDER BY id'), 'txt'),
        );
    }

    public function test_split_statements(): void
    {
        $this->assertSame(
            ["SELECT 'a;b'", 'SELECT 2', 'SELECT `x;y` FROM z'],
            Migrator::splitStatements("SELECT 'a;b';SELECT 2;\n-- solo commento;\n\nSELECT `x;y` FROM z;\n/* fine; */\n"),
        );
        $this->assertSame([], Migrator::splitStatements("-- niente\n/* da fare; */\n  ;\n"));
    }

    /** I commenti eseguibili di MySQL (barra-asterisco-punto esclamativo, es. con versione 50503) sono codice: restano. */
    public function test_executable_comments_are_kept(): void
    {
        $this->assertSame(
            ["CREATE TABLE x (id INT) /*!50503 ENGINE=InnoDB; */", "SET /*! NAMES utf8mb4 */"],
            Migrator::splitStatements("CREATE TABLE x (id INT) /*!50503 ENGINE=InnoDB; */;\nSET /*! NAMES utf8mb4 */;\n/* normale */"),
        );

        $dir = $this->migrations(['001_t.sql' => "CREATE TABLE t (id INT) /*!50503 ENGINE=MyISAM */;\n"]);
        (new Migrator($this->db, $dir))->migrate();
        $this->assertSame('MyISAM', $this->db->value("SELECT engine FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 't'"));
    }

    public function test_files_are_applied_in_name_order(): void
    {
        $dir = $this->migrations([
            '010_c.sql' => "INSERT INTO log VALUES ('c');",
            '002_b.sql' => "INSERT INTO log VALUES ('b');",
            '001_a.sql' => "CREATE TABLE log (v CHAR(1) NOT NULL) ENGINE=InnoDB;\nINSERT INTO log VALUES ('a');",
            'leggimi.txt' => 'non è una migrazione',
        ]);

        $applied = (new Migrator($this->db, $dir))->migrate();

        $this->assertSame(['001_a.sql', '002_b.sql', '010_c.sql'], $applied);
        $this->assertSame(['a', 'b', 'c'], array_column($this->db->all('SELECT v FROM log'), 'v'));
        $this->assertSame(
            ['001_a.sql', '002_b.sql', '010_c.sql'],
            array_column($this->db->all('SELECT version FROM schema_migrations ORDER BY version'), 'version'),
        );
    }

    public function test_failed_migration_is_not_recorded_and_error_names_the_file(): void
    {
        $dir = $this->migrations([
            '001_ok.sql' => 'CREATE TABLE ok (id INT) ENGINE=InnoDB;',
            '002_rotta.sql' => "CREATE TABLE b (id INT) ENGINE=InnoDB;\nINSERT INTO tabella_inesistente VALUES (1);",
            '003_dopo.sql' => 'CREATE TABLE dopo (id INT) ENGINE=InnoDB;',
        ]);

        try {
            (new Migrator($this->db, $dir))->migrate();
            $this->fail('eccezione attesa');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('Migrazione 002_rotta.sql fallita: ', $e->getMessage());
            $this->assertStringContainsString('tabella_inesistente', $e->getMessage());
            $this->assertInstanceOf(\PDOException::class, $e->getPrevious());
        }

        $this->assertSame(['001_ok.sql'], array_column($this->db->all('SELECT version FROM schema_migrations'), 'version'));
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'dopo'"), 'le migrazioni successive non partono');
    }
}
