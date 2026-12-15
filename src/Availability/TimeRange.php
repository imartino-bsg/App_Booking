<?php

declare(strict_types=1);

namespace App\Availability;

use DateTimeImmutable;
use InvalidArgumentException;

/** Intervallo di tempo [start, end): l'estremo finale è escluso. */
final class TimeRange
{
    public function __construct(
        public readonly DateTimeImmutable $start,
        public readonly DateTimeImmutable $end,
    ) {
        if ($end <= $start) {
            throw new InvalidArgumentException('La fine deve essere successiva all\'inizio.');
        }
    }

    public function overlaps(TimeRange $o): bool
    {
        return $this->start < $o->end && $o->start < $this->end;
    }

    public function contains(TimeRange $o): bool
    {
        return $this->start <= $o->start && $o->end <= $this->end;
    }

    public function minutes(): int
    {
        return intdiv($this->end->getTimestamp() - $this->start->getTimestamp(), 60);
    }
}
