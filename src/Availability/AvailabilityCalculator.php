<?php

declare(strict_types=1);

namespace App\Availability;

use DateTimeImmutable;
use InvalidArgumentException;

final class AvailabilityCalculator
{
    /**
     * @return array<Slot> in ordine di inizio, solo con almeno un operatore libero
     */
    public function slotsFor(DayContext $day, int $durationMinutes, Rules $rules, DateTimeImmutable $now): array
    {
        if ($durationMinutes <= 0 || $rules->gridMinutes <= 0) {
            throw new InvalidArgumentException('Durata e griglia devono essere positive.');
        }

        $tz = $day->date->getTimezone();
        $today = $now->setTimezone($tz)->setTime(0, 0);
        $dateKey = $day->date->format('Y-m-d');
        if ($dateKey < $today->format('Y-m-d')
            || $dateKey > $today->modify('+' . $rules->maxWindowDays . ' days')->format('Y-m-d')) {
            return [];
        }

        $earliest = $now->modify('+' . $rules->minNoticeMinutes . ' minutes');
        $byStart = [];
        foreach ($day->operators as $op) {
            $busy = array_merge($day->salonClosures, $op->busy);
            $free = RangeMath::subtract(RangeMath::intersect($day->opening, $op->shifts), $busy);
            foreach ($free as $range) {
                foreach ($this->startsIn($day->date, $range, $durationMinutes, $rules->gridMinutes) as $start) {
                    if ($start < $earliest) {
                        continue;
                    }
                    $key = $start->getTimestamp();
                    if (!isset($byStart[$key])) {
                        $byStart[$key] = ['start' => $start, 'ops' => []];
                    }
                    $byStart[$key]['ops'][] = $op->operatorId;
                }
            }
        }

        ksort($byStart);
        $slots = [];
        foreach ($byStart as $item) {
            $slots[] = new Slot(
                $item['start'],
                $item['start']->modify('+' . $durationMinutes . ' minutes'),
                $item['ops'],
            );
        }

        return $slots;
    }

    /** Tra gli operatori liberi dello slot, quello con meno appuntamenti; a parità il primo in ordine. */
    public function pickOperator(Slot $slot, DayContext $day): int
    {
        $best = null;
        $bestCount = 0;
        foreach ($day->operators as $op) {
            if (!in_array($op->operatorId, $slot->operatorIds, true)) {
                continue;
            }
            if ($best === null || $op->appointmentCount < $bestCount) {
                $best = $op->operatorId;
                $bestCount = $op->appointmentCount;
            }
        }
        if ($best === null) {
            throw new InvalidArgumentException('Nessun operatore libero nello slot.');
        }

        return $best;
    }

    /**
     * Inizi candidati: multipli della griglia dalla mezzanotte, costruiti sull'orologio a muro; le ore saltate dal
     * passaggio all'ora legale non sono candidati.
     *
     * @return array<DateTimeImmutable>
     */
    private function startsIn(DateTimeImmutable $date, TimeRange $range, int $duration, int $grid): array
    {
        $midnight = $date->setTime(0, 0);
        $rangeStartMinutes = ((int) $range->start->format('G')) * 60 + (int) $range->start->format('i');
        $m = (int) (ceil($rangeStartMinutes / $grid) * $grid);
        $out = [];
        for (; $m < 1440; $m += $grid) {
            $start = $midnight->setTime(intdiv($m, 60), $m % 60);
            if ($start->format('H:i') !== sprintf('%02d:%02d', intdiv($m, 60), $m % 60)) {
                continue; // ora che non esiste (passaggio all'ora legale): setTime la sposterebbe in avanti
            }
            if ($start < $range->start) {
                continue;
            }
            if ($start->modify('+' . $duration . ' minutes') > $range->end) {
                break;
            }
            $out[] = $start;
        }

        return $out;
    }
}
