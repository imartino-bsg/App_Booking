<?php

declare(strict_types=1);

namespace App\Db;

use PDO;
use PDOException;
use Throwable;

final class Database
{
    public function __construct(private PDO $pdo)
    {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    /**
     * Un errore di connessione diventa una nuova PDOException senza l'originale incatenata (il suo stack trace
     * conterrebbe DSN, utente e password passati a PDO) e con l'utente tolto dal messaggio; resta il codice
     * dell'errore (es. [1045], [2002]) per la diagnosi. #[\SensitiveParameter] nasconde gli argomenti dallo
     * stack trace di questo metodo da PHP 8.2 (in 8.1 l'attributo è ignorato senza errori).
     */
    public static function connect(
        #[\SensitiveParameter] string $dsn,
        #[\SensitiveParameter] string $user,
        #[\SensitiveParameter] string $pass,
    ): self {
        try {
            $pdo = new PDO($dsn, $user, $pass, [
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
            ]);
        } catch (PDOException $e) {
            $message = $e->getMessage();
            if ($user !== '') {
                $message = str_replace("'" . $user . "'@", "'***'@", $message);
            }
            if ($pass !== '') {
                $message = str_replace($pass, '***', $message);
            }
            throw new PDOException($message, is_int($e->getCode()) ? $e->getCode() : 0);
        }

        return new self($pdo);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** @return list<array<string, mixed>> */
    public function all(string $sql, array $p = []): array
    {
        return $this->run($sql, $p)->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function one(string $sql, array $p = []): ?array
    {
        $row = $this->run($sql, $p)->fetch();
        return $row === false ? null : $row;
    }

    public function value(string $sql, array $p = []): mixed
    {
        $value = $this->run($sql, $p)->fetchColumn();
        return $value === false ? null : $value;
    }

    public function exec(string $sql, array $p = []): int
    {
        return $this->run($sql, $p)->rowCount();
    }

    /** @param array<string,mixed> $row non vuota */
    public function insert(string $table, array $row): int
    {
        if ($row === []) {
            throw new \InvalidArgumentException("Insert su $table senza colonne");
        }
        $cols = array_keys($row);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->ident($table),
            implode(', ', array_map([$this, 'ident'], $cols)),
            implode(', ', array_fill(0, count($cols), '?'))
        );
        $this->run($sql, array_values($row));
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string,mixed> $row non vuota
     * @param array<string,mixed> $where non vuota: un UPDATE su tutta la tabella si scrive esplicitamente con exec()
     */
    public function update(string $table, array $row, array $where): int
    {
        if ($row === []) {
            throw new \InvalidArgumentException("Update su $table senza colonne");
        }
        if ($where === []) {
            throw new \InvalidArgumentException("Update su $table senza condizione");
        }
        $set = implode(', ', array_map(fn ($c) => $this->ident($c) . ' = ?', array_keys($row)));
        $sql = 'UPDATE ' . $this->ident($table) . ' SET ' . $set
            . ' WHERE ' . implode(' AND ', array_map(fn ($c) => $this->ident($c) . ' = ?', array_keys($where)));

        return $this->run($sql, array_merge(array_values($row), array_values($where)))->rowCount();
    }

    public function transaction(callable $fn): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $fn($this);
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function run(string $sql, array $p): \PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($p);
        return $stmt;
    }

    private function ident(string $name): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            throw new \InvalidArgumentException("Identificatore non valido: $name");
        }
        return '`' . $name . '`';
    }
}
