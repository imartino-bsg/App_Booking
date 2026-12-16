<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use PDO;
use PDOStatement;

/**
 * PDO che, una sola volta, esegue $beforeInsert subito prima di preparare un INSERT nella tabella indicata:
 * simula un'altra richiesta che vince la corsa tra il controllo e l'inserimento.
 */
final class RacingPdo extends PDO
{
    private ?Closure $beforeInsert = null;
    private string $table = '';

    public function raceBeforeInsert(string $table, Closure $other): void
    {
        $this->table = $table;
        $this->beforeInsert = $other;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->beforeInsert !== null && str_starts_with($query, 'INSERT INTO `' . $this->table . '`')) {
            $other = $this->beforeInsert;
            $this->beforeInsert = null;
            $other();
        }

        return parent::prepare($query, $options);
    }
}
