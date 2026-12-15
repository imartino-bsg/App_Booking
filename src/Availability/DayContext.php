<?php

declare(strict_types=1);

namespace App\Availability;

use DateTimeImmutable;

/** Tutto ciò che serve per calcolare le disponibilità di una giornata. */
final class DayContext
{
    /**
     * @param DateTimeImmutable $date mezzanotte nel fuso del salone
     * @param array<TimeRange> $opening
     * @param array<TimeRange> $salonClosures
     * @param array<OperatorDay> $operators nell'ordine di sort_order
     */
    public function __construct(
        public readonly DateTimeImmutable $date,
        public readonly array $opening,
        public readonly array $salonClosures,
        public readonly array $operators,
    ) {
    }
}
