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
        return $this->loadRange($date, 1, $operatorIds, $excludeAppointmentId)[0];
    }

    /**
     * $days giornate consecutive da quella di $from, con un numero di query che non dipende da $days.
     * @param array<int> $operatorIds
     * @return list<DayContext>
     */
    public function loadRange(DateTimeImmutable $from, int $days, array $operatorIds, ?int $excludeAppointmentId = null): array
    {
        $first = $from->setTimezone(new DateTimeZone($this->timezone))->setTime(0, 0);
        $starts = [];
        for ($i = 0; $i < max(1, $days); $i++) {
            $starts[] = $first->modify('+' . $i . ' days')->setTime(0, 0);
        }
        $rangeEnd = end($starts)->modify('+1 day')->setTime(0, 0);

        $wanted = array_flip(array_map('intval', $operatorIds));
        $operators = array_values(array_filter($this->operators->all(), static fn ($op): bool => isset($wanted[$op->id])));
        $ids = array_map(static fn ($op): int => (int) $op->id, $operators);
        $openingHours = $this->schedule->openingHours();
        $closures = $this->schedule->closuresBetween($first, $rangeEnd);
        $shifts = $this->operators->shiftsFor($ids);
        $busy = $this->appointments->busyByOperator($ids, $first, $rangeEnd, $excludeAppointmentId);
        $counts = $this->appointments->countsByDay($ids, $first, $rangeEnd, $excludeAppointmentId);

        $out = [];
        foreach ($starts as $dayStart) {
            $dayEnd = $dayStart->modify('+1 day')->setTime(0, 0);
            $weekday = (int) $dayStart->format('N');
            $onDay = static fn (WeeklyRange $r): array => $r->weekday === $weekday ? [$r->toRange($dayStart)] : [];
            $overlaps = static fn (TimeRange $r): bool => $r->start < $dayEnd && $r->end > $dayStart;

            $salonClosures = [];
            $operatorClosures = [];
            foreach ($closures as $c) {
                if ($c->start >= $dayEnd || $c->end <= $dayStart) {
                    continue;
                }
                $clipped = new TimeRange(max($c->start, $dayStart), min($c->end, $dayEnd));
                if ($c->operatorId === null) {
                    $salonClosures[] = $clipped;
                } else {
                    $operatorClosures[$c->operatorId][] = $clipped;
                }
            }

            $operatorDays = [];
            foreach ($operators as $op) {
                $operatorDays[] = new OperatorDay(
                    (int) $op->id,
                    array_merge(...array_map($onDay, $shifts[$op->id] ?? [])),
                    array_merge(
                        array_values(array_filter($busy[$op->id] ?? [], $overlaps)),
                        $operatorClosures[$op->id] ?? []
                    ),
                    $counts[$op->id][$dayStart->format('Y-m-d')] ?? 0
                );
            }

            $out[] = new DayContext($dayStart, array_merge(...array_map($onDay, $openingHours)), $salonClosures, $operatorDays);
        }

        return $out;
    }
}
