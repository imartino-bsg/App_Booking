<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\ItalianDate;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ItalianDateTest extends TestCase
{
    public function test_italian_long_date(): void
    {
        $this->assertSame('mercoledì 16 dicembre 2026', ItalianDate::long(new DateTimeImmutable('2026-12-16 10:00')));
        $this->assertSame('domenica 1 marzo 2026', ItalianDate::long(new DateTimeImmutable('2026-03-01 10:00')));
    }

    public function test_time_and_short(): void
    {
        $this->assertSame('09:05', ItalianDate::time(new DateTimeImmutable('2026-12-16 09:05')));
        $this->assertSame('16/12', ItalianDate::short(new DateTimeImmutable('2026-12-16 09:05')));
    }
}
