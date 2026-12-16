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
        $applied = [];
        foreach ($this->pending() as $name) {
            $this->apply(rtrim($this->dir, '/') . '/' . $name, $name);
            $applied[] = $name;
        }
        return $applied;
    }

    /**
     * File di migrations/ non ancora registrati in schema_migrations, in ordine (tutti se la tabella non c'è).
     * Solo lettura: serve all'avviso "aggiornamento del database in sospeso" e alla sezione tecnica.
     * @return list<string>
     */
    public function pending(): array
    {
        $hasTable = (int) $this->db->value(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'schema_migrations'"
        ) > 0;
        $done = $hasTable ? array_column($this->db->all('SELECT version FROM schema_migrations'), 'version') : [];

        $names = array_map('basename', glob(rtrim($this->dir, '/') . '/*.sql') ?: []);
        sort($names, SORT_STRING);

        return array_values(array_diff($names, $done));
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
            // Protocollo testuale (non istruzioni preparate): le migrazioni non hanno parametri e possono usare
            // PREPARE/EXECUTE per i passi condizionali, che il protocollo delle istruzioni preparate rifiuta.
            foreach (self::splitStatements($sql) as $statement) {
                $pdo->exec($statement);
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

    /**
     * Divide un file SQL nelle singole istruzioni: il ';' separa solo fuori da stringhe ('…', "…", `…`, con
     * apici raddoppiati o preceduti da backslash) e da commenti (-- , #, a blocco). I commenti vengono tolti, tranne quelli eseguibili di
     * MySQL (blocco che inizia con il punto esclamativo, anche con versione), lasciati intatti; le istruzioni vuote sono scartate.
     * @return list<string>
     */
    public static function splitStatements(string $sql): array
    {
        $statements = [];
        $current = '';
        $len = strlen($sql);
        for ($i = 0; $i < $len; $i++) {
            $c = $sql[$i];
            $next = $sql[$i + 1] ?? '';
            if ($c === "'" || $c === '"' || $c === '`') {
                $end = $i + 1;
                while ($end < $len && $sql[$end] !== $c) {
                    $end += ($sql[$end] === '\\' && $c !== '`') ? 2 : 1;
                }
                $current .= substr($sql, $i, $end - $i + 1);
                $i = $end;
            } elseif ($c === '#' || ($c === '-' && $next === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2])))) {
                $eol = strpos($sql, "\n", $i);
                $i = $eol === false ? $len : $eol - 1;
                $current .= ' ';
            } elseif ($c === '/' && $next === '*') {
                $close = strpos($sql, '*/', $i + 2);
                $end = $close === false ? $len : $close + 2;
                // Commento eseguibile di MySQL/MariaDB (barra-asterisco-!): è codice, resta com'è.
                $current .= ($sql[$i + 2] ?? '') === '!' ? substr($sql, $i, $end - $i) : ' ';
                $i = $end - 1;
            } elseif ($c === ';') {
                $statements[] = $current;
                $current = '';
            } else {
                $current .= $c;
            }
        }
        $statements[] = $current;

        return array_values(array_filter(array_map('trim', $statements), static fn (string $s): bool => $s !== ''));
    }
}
