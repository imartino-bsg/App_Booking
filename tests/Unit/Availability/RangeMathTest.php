<?php

declare(strict_types=1);

namespace Tests\Unit\Availability;

use App\Availability\RangeMath;
use App\Availability\TimeRange;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RangeMathTest extends TestCase
{
    private function r(string $from, string $to): TimeRange
    {
        return new TimeRange(
            new DateTimeImmutable('2026-12-16 ' . $from),
            new DateTimeImmutable('2026-12-16 ' . $to),
        );
    }

    /** @param array<TimeRange> $ranges */
    private function fmt(array $ranges): array
    {
        return array_map(
            static fn (TimeRange $x): string => $x->start->format('H:i') . '-' . $x->end->format('H:i'),
            $ranges,
        );
    }

    public function test_subtract_splits_range(): void
    {
        $out = RangeMath::subtract([$this->r('09:00', '12:00')], [$this->r('10:00', '11:00')]);
        $this->assertSame(['09:00-10:00', '11:00-12:00'], $this->fmt($out));
    }

    public function test_subtract_removing_everything_and_partial_edges(): void
    {
        $this->assertSame([], RangeMath::subtract([$this->r('09:00', '10:00')], [$this->r('08:00', '11:00')]));
        $out = RangeMath::subtract([$this->r('09:00', '12:00')], [$this->r('08:00', '09:30'), $this->r('11:30', '13:00')]);
        $this->assertSame(['09:30-11:30'], $this->fmt($out));
    }

    public function test_intersect_multiple_ranges(): void
    {
        $out = RangeMath::intersect(
            [$this->r('09:00', '12:30'), $this->r('14:30', '19:00')],
            [$this->r('12:00', '16:00')],
        );
        $this->assertSame(['12:00-12:30', '14:30-16:00'], $this->fmt($out));
    }

    public function test_adjacent_ranges_do_not_overlap(): void
    {
        $this->assertFalse($this->r('10:00', '11:00')->overlaps($this->r('11:00', '12:00')));
        $this->assertFalse($this->r('11:00', '12:00')->overlaps($this->r('10:00', '11:00')));
        $this->assertTrue($this->r('10:00', '11:30')->overlaps($this->r('11:00', '12:00')));
        $this->assertSame([], RangeMath::intersect([$this->r('10:00', '11:00')], [$this->r('11:00', '12:00')]));
    }

    public function test_normalize_sorts_and_merges(): void
    {
        $out = RangeMath::normalize([$this->r('14:00', '15:00'), $this->r('09:00', '10:00'), $this->r('10:00', '11:00'), $this->r('09:30', '09:45')]);
        $this->assertSame(['09:00-11:00', '14:00-15:00'], $this->fmt($out));
    }

    public function test_contains_minutes_and_invalid_range(): void
    {
        $this->assertTrue($this->r('09:00', '12:00')->contains($this->r('10:00', '11:00')));
        $this->assertFalse($this->r('10:00', '11:00')->contains($this->r('09:00', '12:00')));
        $this->assertSame(90, $this->r('10:00', '11:30')->minutes());
        $this->expectException(InvalidArgumentException::class);
        $this->r('10:00', '10:00');
    }
}
