<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use PDO;
use PDOStatement;

/**
 * PDO che, una sola volta, esegue $other subito prima di preparare un'istruzione scelta: la prima che inizia con un
 * prefisso, oppure l'n-esima. Simula un'altra richiesta che si infila in quel punto (per esempio tra un controllo e
 * la scrittura che lo segue).
 */
final class RacingPdo extends PDO
{
    private ?Closure $other = null;
    private ?string $prefix = null;
    private int $statement = 0;
    private int $prepared = 0;
    /** @var (Closure(string):void)|null */
    private ?Closure $observer = null;

    public function raceBefore(string $sqlPrefix, Closure $other): void
    {
        $this->prefix = $sqlPrefix;
        $this->other = $other;
    }

    /** Prima dell'n-esima istruzione preparata su questa connessione (1 = la prima). */
    public function raceBeforeStatement(int $n, Closure $other): void
    {
        $this->statement = $n;
        $this->other = $other;
    }

    /** Osservatore chiamato prima di preparare ogni istruzione, con il suo testo SQL. @param Closure(string):void $observer */
    public function onEachStatement(Closure $observer): void
    {
        $this->observer = $observer;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->prepared++;
        if ($this->observer !== null) {
            ($this->observer)($query);
        }
        $due = $this->prefix !== null ? str_starts_with($query, $this->prefix) : $this->prepared === $this->statement;
        if ($this->other !== null && $due) {
            $other = $this->other;
            $this->other = null;
            $other();
        }

        return parent::prepare($query, $options);
    }
}
