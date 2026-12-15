<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Clock;
use DateTimeImmutable;
use DateTimeZone;

final class FixedClock implements Clock
{
    private DateTimeImmutable $now;
    private DateTimeZone $tz;

    public function __construct(string $isoDateTime, string $tz = 'Europe/Rome')
    {
        $this->tz = new DateTimeZone($tz);
        $this->set($isoDateTime);
    }

    public function set(string $iso): void
    {
        $this->now = new DateTimeImmutable($iso, $this->tz);
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}
