<?php

declare(strict_types=1);

namespace Tests\Support;

use PDO;
use PDOStatement;

/** PDO che conta le istruzioni preparate: Database passa ogni query da prepare(). */
final class CountingPdo extends PDO
{
    public int $prepared = 0;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->prepared++;

        return parent::prepare($query, $options);
    }
}
