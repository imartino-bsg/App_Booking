<?php

declare(strict_types=1);

namespace App\Db;

use RuntimeException;

final class Migrator
{
    public function __construct(private Database $db, private string $dir)
    {
    }

    /** @return list<string> nomi dei file applicati, in ordine */
    public function migrate(): array
    {
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version VARCHAR(100) NOT NULL PRIMARY KEY,
                applied_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $done = array_column($this->db->all('SELECT version FROM schema_migrations'), 'version');

        $files = glob(rtrim($this->dir, '/') . '/*.sql') ?: [];
        sort($files, SORT_STRING);

        $applied = [];
        foreach ($files as $file) {
            $name = basename($file);
            if (in_array($name, $done, true)) {
                continue;
            }
            $this->apply($file, $name);
            $applied[] = $name;
        }
        return $applied;
    }

    private function apply(string $file, string $name): void
    {
        $sql = file_get_contents($file);
        if ($sql === false) {
            throw new RuntimeException("Impossibile leggere la migrazione $name");
        }
        $pdo = $this->db->pdo();
        // Il DDL di MySQL/MariaDB fa commit implicito: la transazione protegge
        // solo la registrazione, quindi si controlla inTransaction() prima del commit.
        $pdo->beginTransaction();
        try {
            foreach (preg_split('/;[ \t]*\r?\n/', $sql) as $statement) {
                $statement = trim($statement);
                if ($statement === '' || $this->onlyComments($statement)) {
                    continue;
                }
                $this->db->exec($statement);
            }
            $this->db->insert('schema_migrations', ['version' => $name, 'applied_at' => date('Y-m-d H:i:s')]);
            if ($pdo->inTransaction()) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new RuntimeException("Migrazione $name fallita: " . $e->getMessage(), 0, $e);
        }
    }

    private function onlyComments(string $statement): bool
    {
        foreach (explode("\n", $statement) as $line) {
            $line = trim($line);
            if ($line !== '' && !str_starts_with($line, '--')) {
                return false;
            }
        }
        return true;
    }
}
