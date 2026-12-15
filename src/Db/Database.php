<?php

declare(strict_types=1);

namespace App\Db;

use PDO;
use Throwable;

final class Database
{
    public function __construct(private PDO $pdo)
    {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    public static function connect(string $dsn, string $user, string $pass): self
    {
        return new self(new PDO($dsn, $user, $pass, [
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
        ]));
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

    public function insert(string $table, array $row): int
    {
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

    public function update(string $table, array $row, array $where): int
    {
        $set = implode(', ', array_map(fn ($c) => $this->ident($c) . ' = ?', array_keys($row)));
        $sql = 'UPDATE ' . $this->ident($table) . ' SET ' . $set;
        $params = array_values($row);
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', array_map(fn ($c) => $this->ident($c) . ' = ?', array_keys($where)));
            $params = array_merge($params, array_values($where));
        }
        return $this->run($sql, $params)->rowCount();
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
