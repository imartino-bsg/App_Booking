<?php

declare(strict_types=1);

namespace App\Schedule;

use App\Availability\DayContext;
use App\Availability\OperatorDay;
use App\Availability\TimeRange;
use App\Booking\AppointmentRepository;
use App\Catalog\OperatorRepository;
use App\Catalog\WeeklyRange;
use DateTimeImmutable;
use DateTimeZone;

/** Trasforma i dati del database nell'input puro del motore di disponibilità. */
final class DayContextLoader
{
    public function __construct(
        private OperatorRepository $operators,
        private ScheduleRepository $schedule,
        private AppointmentRepository $appointments,
        private string $timezone,
    ) {
    }

    /** @param array<int> $operatorIds */
    public function load(DateTimeImmutable $date, array $operatorIds, ?int $excludeAppointmentId = null): DayContext
    {
        $dayStart = $date->setTimezone(new DateTimeZone($this->timezone))->setTime(0, 0);
        $dayEnd = $dayStart->modify('+1 day')->setTime(0, 0);
        $weekday = (int) $dayStart->format('N');
        $onDay = static fn (WeeklyRange $r): bool => $r->weekday === $weekday;

        $opening = array_map(
            static fn (WeeklyRange $r) => $r->toRange($dayStart),
            array_values(array_filter($this->schedule->openingHours(), $onDay))
        );

        $salonClosures = [];
        $operatorClosures = [];
        foreach ($this->schedule->closuresBetween($dayStart, $dayEnd) as $c) {
            $clipped = new TimeRange(max($c->start, $dayStart), min($c->end, $dayEnd));
            if ($c->operatorId === null) {
                $salonClosures[] = $clipped;
            } else {
                $operatorClosures[$c->operatorId][] = $clipped;
            }
        }

        $wanted = array_flip(array_map('intval', $operatorIds));
        $days = [];
        foreach ($this->operators->all() as $op) {
            if (!isset($wanted[$op->id])) {
                continue;
            }
            $shifts = array_map(
                static fn (WeeklyRange $r) => $r->toRange($dayStart),
                array_values(array_filter($this->operators->shifts($op->id), $onDay))
            );
            $busy = array_merge(
                $this->appointments->busyRanges($op->id, $dayStart, $dayEnd, $excludeAppointmentId),
                $operatorClosures[$op->id] ?? []
            );
            $days[] = new OperatorDay(
                $op->id,
                $shifts,
                $busy,
                $this->appointments->countForDay($op->id, $dayStart)
            );
        }

        return new DayContext($dayStart, $opening, $salonClosures, $days);
    }
}
