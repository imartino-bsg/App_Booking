<?php

declare(strict_types=1);

namespace App\Schedule;

use DateTimeImmutable;

/** Chiusura del salone (operatorId null) o assenza di un operatore. */
final class Closure
{
    public function __construct(
        public readonly ?int $id,
        public readonly ?int $operatorId,
        public readonly DateTimeImmutable $start,
        public readonly DateTimeImmutable $end,
        public readonly ?string $reason,
    ) {
    }
}
