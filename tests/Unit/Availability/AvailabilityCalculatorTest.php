<?php

declare(strict_types=1);

namespace Tests\Unit\Availability;

use App\Availability\AvailabilityCalculator;
use App\Availability\DayContext;
use App\Availability\OperatorDay;
use App\Availability\Rules;
use App\Availability\Slot;
use App\Availability\TimeRange;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class AvailabilityCalculatorTest extends TestCase
{
    private AvailabilityCalculator $calc;

    protected function setUp(): void
    {
        $this->calc = new AvailabilityCalculator();
    }

    private function tz(): DateTimeZone
    {
        return new DateTimeZone('Europe/Rome');
    }

    /** @return array<TimeRange> da stringhe 'HH:MM-HH:MM'; '24:00' = mezzanotte del giorno dopo */
    private function ranges(string $date, array $specs): array
    {
        $out = [];
        foreach ($specs as $spec) {
            [$a, $b] = explode('-', $spec);
            $out[] = new TimeRange($this->at($date, $a), $this->at($date, $b));
        }

        return $out;
    }

    private function at(string $date, string $time): DateTimeImmutable
    {
        $d = new DateTimeImmutable($date . ' 00:00', $this->tz());
        [$h, $m] = array_map('intval', explode(':', $time));
        if ($h === 24) {
            return $d->modify('+1 day')->setTime(0, $m);
        }

        return $d->setTime($h, $m);
    }

    /** @param array<int, array{shifts: array<string>, busy: array<string>, count: int}> $ops */
    private function day(
        string $date = '2026-12-16',
        array $opening = ['09:00-12:00'],
        array $ops = [1 => ['shifts' => ['09:00-12:00'], 'busy' => [], 'count' => 0]],
        array $closures = [],
    ): DayContext {
        $operators = [];
        foreach ($ops as $id => $o) {
            $operators[] = new OperatorDay($id, $this->ranges($date, $o['shifts']), $this->ranges($date, $o['busy']), $o['count']);
        }

        return new DayContext(
            new DateTimeImmutable($date . ' 00:00', $this->tz()),
            $this->ranges($date, $opening),
            $this->ranges($date, $closures),
            $operators,
        );
    }

    private function rules(int $grid = 15, int $notice = 0, int $window = 60): Rules
    {
        return new Rules($grid, $notice, $window);
    }

    private function now(string $when = '2026-12-15 08:00'): DateTimeImmutable
    {
        return new DateTimeImmutable($when, $this->tz());
    }

    /** @param array<Slot> $slots */
    private function starts(array $slots): array
    {
        return array_map(static fn (Slot $s): string => $s->start->format('H:i'), $slots);
    }

    public function test_grid_slots_fill_open_range(): void
    {
        $s = $this->calc->slotsFor($this->day(), 30, $this->rules(), $this->now());
        $this->assertCount(11, $s);
        $this->assertSame('09:00', $s[0]->start->format('H:i'));
        $this->assertSame('11:30', end($s)->start->format('H:i'));
        $this->assertSame('09:30', $s[0]->end->format('H:i'));
        $this->assertSame([1], $s[0]->operatorIds);
    }

    public function test_busy_range_blocks_overlapping_starts(): void
    {
        $day = $this->day(ops: [1 => ['shifts' => ['09:00-12:00'], 'busy' => ['10:00-10:45'], 'count' => 1]]);
        $starts = $this->starts($this->calc->slotsFor($day, 30, $this->rules(), $this->now()));
        $this->assertContains('09:30', $starts);
        foreach (['09:45', '10:00', '10:15', '10:30'] as $blocked) {
            $this->assertNotContains($blocked, $starts);
        }
        $this->assertContains('10:45', $starts);
    }

    public function test_long_service_must_end_within_shift(): void
    {
        $day = $this->day(opening: ['14:00-19:00'], ops: [1 => ['shifts' => ['14:00-19:00'], 'busy' => [], 'count' => 0]]);
        $starts = $this->starts($this->calc->slotsFor($day, 90, $this->rules(), $this->now()));
        $this->assertSame('17:30', end($starts));
        $this->assertNotContains('17:45', $starts);
    }

    public function test_shift_narrower_than_opening_is_intersected(): void
    {
        $day = $this->day(opening: ['09:00-19:00'], ops: [1 => ['shifts' => ['14:00-19:00'], 'busy' => [], 'count' => 0]]);
        $starts = $this->starts($this->calc->slotsFor($day, 30, $this->rules(), $this->now()));
        $this->assertSame('14:00', $starts[0]);
    }

    public function test_salon_closure_removes_all_operators_and_operator_closure_only_one(): void
    {
        $day = $this->day(
            ops: [
                1 => ['shifts' => ['09:00-12:00'], 'busy' => [], 'count' => 0],
                2 => ['shifts' => ['09:00-12:00'], 'busy' => ['11:00-12:00'], 'count' => 0],
            ],
            closures: ['10:00-11:00'],
        );
        $slots = $this->calc->slotsFor($day, 30, $this->rules(), $this->now());
        $starts = $this->starts($slots);
        foreach (['09:45', '10:00', '10:15', '10:30', '10:45'] as $blocked) {
            $this->assertNotContains($blocked, $starts);
        }
        $this->assertContains('09:30', $starts);
        $byStart = [];
        foreach ($slots as $s) {
            $byStart[$s->start->format('H:i')] = $s->operatorIds;
        }
        $this->assertSame([1], $byStart['11:00']);
        $this->assertSame([1, 2], $byStart['09:00']);
    }

    public function test_whole_day_closure_is_representable(): void
    {
        $day = $this->day(closures: ['00:00-24:00']);
        $this->assertSame([], $this->calc->slotsFor($day, 30, $this->rules(), $this->now()));
    }

    public function test_min_notice_rounds_up_to_grid(): void
    {
        $day = $this->day();
        $slots = $this->calc->slotsFor($day, 30, $this->rules(15, 120), $this->now('2026-12-16 09:10'));
        $this->assertSame('11:15', $slots[0]->start->format('H:i'));
    }

    public function test_beyond_max_window_returns_nothing_and_boundary_is_allowed(): void
    {
        $now = $this->now('2026-12-15 08:00');
        $this->assertSame([], $this->calc->slotsFor($this->day('2027-02-14'), 30, $this->rules(15, 0, 60), $now));
        $this->assertNotSame([], $this->calc->slotsFor($this->day('2027-02-13'), 30, $this->rules(15, 0, 60), $now));
    }

    public function test_past_day_returns_nothing(): void
    {
        $this->assertSame([], $this->calc->slotsFor($this->day('2026-12-14'), 30, $this->rules(), $this->now()));
    }

    public function test_slot_lists_all_free_operators(): void
    {
        $day = $this->day(ops: [
            1 => ['shifts' => ['09:00-12:00'], 'busy' => [], 'count' => 0],
            2 => ['shifts' => ['09:00-12:00'], 'busy' => [], 'count' => 0],
        ]);
        $slots = $this->calc->slotsFor($day, 30, $this->rules(), $this->now());
        $this->assertCount(11, $slots);
        $this->assertSame([1, 2], $slots[0]->operatorIds);
    }

    public function test_pick_operator_prefers_fewer_appointments_then_order(): void
    {
        $day = $this->day(ops: [
            2 => ['shifts' => ['09:00-12:00'], 'busy' => [], 'count' => 3],
            1 => ['shifts' => ['09:00-12:00'], 'busy' => [], 'count' => 1],
        ]);
        $slot = $this->calc->slotsFor($day, 30, $this->rules(), $this->now())[0];
        $this->assertSame(1, $this->calc->pickOperator($slot, $day));

        $even = $this->day(ops: [
            2 => ['shifts' => ['09:00-12:00'], 'busy' => [], 'count' => 2],
            1 => ['shifts' => ['09:00-12:00'], 'busy' => [], 'count' => 2],
        ]);
        $slot = $this->calc->slotsFor($even, 30, $this->rules(), $this->now())[0];
        $this->assertSame(2, $this->calc->pickOperator($slot, $even));
    }

    public function test_pick_operator_ignores_operators_not_in_slot(): void
    {
        $day = $this->day(ops: [
            1 => ['shifts' => ['09:00-12:00'], 'busy' => ['11:00-12:00'], 'count' => 0],
            2 => ['shifts' => ['09:00-12:00'], 'busy' => [], 'count' => 5],
        ]);
        $slots = $this->calc->slotsFor($day, 30, $this->rules(), $this->now());
        $slot = end($slots);
        $this->assertSame([2], $slot->operatorIds);
        $this->assertSame(2, $this->calc->pickOperator($slot, $day));
    }

    public function test_dst_spring_forward_keeps_wall_clock_slots(): void
    {
        $this->assertDstDay('2027-03-28');
    }

    public function test_dst_fall_back_keeps_wall_clock_slots(): void
    {
        $this->assertDstDay('2027-10-31');
    }

    private function assertDstDay(string $date): void
    {
        $day = $this->day($date, ['09:00-12:00'], [1 => ['shifts' => ['09:00-12:00'], 'busy' => [], 'count' => 0]]);
        $s = $this->calc->slotsFor($day, 30, $this->rules(), $this->now($date === '2027-03-28' ? '2027-03-20 08:00' : '2027-10-20 08:00'));
        $this->assertCount(11, $s);
        $this->assertSame('09:00', $s[0]->start->format('H:i'));
        $this->assertSame('11:30', end($s)->start->format('H:i'));
        foreach ($s as $slot) {
            $this->assertSame(1800, $slot->end->getTimestamp() - $slot->start->getTimestamp());
        }
    }

    public function test_dst_day_with_range_after_the_transition(): void
    {
        // 31 ottobre 2027: dopo il cambio (alle 03:00) gli orari restano quelli a muro.
        $day = $this->day('2027-10-31', ['00:00-24:00'], [1 => ['shifts' => ['00:00-24:00'], 'busy' => [], 'count' => 0]]);
        $starts = $this->starts($this->calc->slotsFor($day, 60, $this->rules(60), $this->now('2027-10-20 08:00')));
        $this->assertSame(24, count($starts));
        $this->assertSame(range(0, 23), array_map(static fn (string $h): int => (int) $h, $starts));
    }

    public function test_dst_spring_forward_whole_day_skips_missing_hour_without_duplicates(): void
    {
        // 28 marzo 2027: alle 02:00 si passa alle 03:00, le ore 02:xx non esistono. setTime(2, 15) darebbe 03:15:
        // quei candidati vanno scartati, altrimenti 03:xx compare due volte con l'operatore ripetuto.
        $day = $this->day('2027-03-28', ['00:00-24:00'], [1 => ['shifts' => ['00:00-24:00'], 'busy' => [], 'count' => 0]]);
        $slots = $this->calc->slotsFor($day, 15, $this->rules(15), $this->now('2027-03-20 08:00'));
        $starts = $this->starts($slots);

        $this->assertCount(23 * 4, $starts);
        $this->assertSame(array_values(array_unique($starts)), $starts);
        $this->assertSame([], array_values(array_filter($starts, static fn (string $s): bool => str_starts_with($s, '02:'))));
        $this->assertSame(['01:45', '03:00'], [$starts[7], $starts[8]]);
        $timestamps = array_map(static fn (Slot $s): int => $s->start->getTimestamp(), $slots);
        $sorted = $timestamps;
        sort($sorted);
        $this->assertSame($sorted, $timestamps);
        foreach ($slots as $slot) {
            $this->assertSame([1], $slot->operatorIds);
        }
    }
}
