<?php

declare(strict_types=1);

namespace App\Availability;

use DateTimeImmutable;

final class Slot
{
    /** @param array<int> $operatorIds operatori liberi */
    public function __construct(
        public readonly DateTimeImmutable $start,
        public readonly DateTimeImmutable $end,
        public readonly array $operatorIds,
    ) {
    }
}
