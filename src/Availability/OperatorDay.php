<?php

declare(strict_types=1);

namespace App\Availability;

/** Turni e impegni di un operatore in una giornata. */
final class OperatorDay
{
    /**
     * @param array<TimeRange> $shifts
     * @param array<TimeRange> $busy appuntamenti, blocchi e chiusure dell'operatore
     */
    public function __construct(
        public readonly int $operatorId,
        public readonly array $shifts,
        public readonly array $busy,
        public readonly int $appointmentCount,
    ) {
    }
}
