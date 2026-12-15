<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Availability\TimeRange;
use DateTimeImmutable;

/** Fascia oraria settimanale ricorrente; weekday è ISO (1 = lunedì ... 7 = domenica). */
final class WeeklyRange
{
    public function __construct(
        public readonly int $weekday,
        public readonly string $start,
        public readonly string $end,
    ) {
    }

    /** Fascia nel giorno indicato, con l'ora del muro nel fuso della data ("24:00" = mezzanotte successiva). */
    public function toRange(DateTimeImmutable $date): TimeRange
    {
        return new TimeRange($this->at($date, $this->start), $this->at($date, $this->end));
    }

    private function at(DateTimeImmutable $date, string $time): DateTimeImmutable
    {
        [$h, $m] = array_map('intval', explode(':', $time));
        return $date->setTime($h, $m);
    }
}
