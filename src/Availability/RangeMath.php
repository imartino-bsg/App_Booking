<?php

declare(strict_types=1);

namespace App\Availability;

/** Operazioni su liste di TimeRange. */
final class RangeMath
{
    /**
     * Ordina e unisce gli intervalli sovrapposti o adiacenti.
     *
     * @param array<TimeRange> $r
     * @return array<TimeRange>
     */
    public static function normalize(array $r): array
    {
        $r = array_values($r);
        usort($r, static fn (TimeRange $a, TimeRange $b): int => $a->start <=> $b->start);
        $out = [];
        foreach ($r as $range) {
            $last = count($out) - 1;
            if ($last >= 0 && $range->start <= $out[$last]->end) {
                if ($range->end > $out[$last]->end) {
                    $out[$last] = new TimeRange($out[$last]->start, $range->end);
                }
                continue;
            }
            $out[] = $range;
        }

        return $out;
    }

    /**
     * @param array<TimeRange> $a
     * @param array<TimeRange> $b
     * @return array<TimeRange>
     */
    public static function intersect(array $a, array $b): array
    {
        $a = self::normalize($a);
        $b = self::normalize($b);
        $out = [];
        $i = $j = 0;
        while ($i < count($a) && $j < count($b)) {
            $start = max($a[$i]->start, $b[$j]->start);
            $end = min($a[$i]->end, $b[$j]->end);
            if ($start < $end) {
                $out[] = new TimeRange($start, $end);
            }
            if ($a[$i]->end < $b[$j]->end) {
                $i++;
            } else {
                $j++;
            }
        }

        return $out;
    }

    /**
     * @param array<TimeRange> $from
     * @param array<TimeRange> $remove
     * @return array<TimeRange>
     */
    public static function subtract(array $from, array $remove): array
    {
        $remove = self::normalize($remove);
        $out = [];
        foreach (self::normalize($from) as $range) {
            $cursor = $range->start;
            foreach ($remove as $cut) {
                if ($cut->end <= $cursor || $cut->start >= $range->end) {
                    continue;
                }
                if ($cut->start > $cursor) {
                    $out[] = new TimeRange($cursor, $cut->start);
                }
                if ($cut->end > $cursor) {
                    $cursor = $cut->end;
                }
            }
            if ($cursor < $range->end) {
                $out[] = new TimeRange($cursor, $range->end);
            }
        }

        return $out;
    }
}
