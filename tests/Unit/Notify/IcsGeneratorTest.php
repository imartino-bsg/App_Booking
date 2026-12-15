<?php

declare(strict_types=1);

namespace Tests\Unit\Notify;

use App\Notify\IcsGenerator;
use PHPUnit\Framework\TestCase;
use Tests\Support\AppointmentFactory;

final class IcsGeneratorTest extends TestCase
{
    public function test_ics_contains_utc_time_and_stable_uid(): void
    {
        $ics = (new IcsGenerator())->forAppointment(AppointmentFactory::make(), 'Salone Giulia', 'Via Roma 1', 'salonegiulia.it', 'Europe/Rome');
        $this->assertStringContainsString('DTSTART:20261216T090000Z', $ics);
        $this->assertStringContainsString('DTEND:20261216T101500Z', $ics);
        $this->assertStringContainsString('UID:appt-7@salonegiulia.it', $ics);
        $this->assertStringContainsString("\r\n", $ics);
        $this->assertStringContainsString('BEGIN:VCALENDAR', $ics);
        $this->assertStringContainsString('SUMMARY:Salone Giulia: Taglio\, Piega', $ics);
        $this->assertStringContainsString('LOCATION:Via Roma 1', $ics);
        $this->assertSame(0, preg_match('/(?<!\r)\n/', $ics));
        $this->assertStringNotContainsString('TZID', $ics);
        $this->assertMatchesRegularExpression('/^DTSTAMP:\d{8}T\d{6}Z\r$/m', $ics);
    }

    public function test_summer_time_is_converted_to_utc(): void
    {
        $summer = AppointmentFactory::make(start: '2026-07-01 10:00', end: '2026-07-01 11:15');
        $ics = (new IcsGenerator())->forAppointment($summer, 'S', '', 'x.it', 'Europe/Rome');
        $this->assertStringContainsString('DTSTART:20260701T080000Z', $ics);
        $this->assertStringContainsString('DTEND:20260701T091500Z', $ics);
    }

    public function test_long_lines_are_folded(): void
    {
        $ics = (new IcsGenerator())->forAppointment(AppointmentFactory::make(), str_repeat('Salone ', 30), 'Via Roma 1', 'x.it', 'Europe/Rome');
        foreach (explode("\r\n", $ics) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
        }
    }
}
