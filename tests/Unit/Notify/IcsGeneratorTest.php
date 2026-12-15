<?php

declare(strict_types=1);

namespace Tests\Unit\Notify;

use App\Notify\IcsGenerator;
use PHPUnit\Framework\TestCase;
use Tests\Support\AppointmentFactory;

final class IcsGeneratorTest extends TestCase
{
    public function test_ics_contains_local_time_and_stable_uid(): void
    {
        $ics = (new IcsGenerator())->forAppointment(AppointmentFactory::make(), 'Salone Giulia', 'Via Roma 1', 'salonegiulia.it', 'Europe/Rome');
        $this->assertStringContainsString('DTSTART;TZID=Europe/Rome:20261216T100000', $ics);
        $this->assertStringContainsString('DTEND;TZID=Europe/Rome:20261216T111500', $ics);
        $this->assertStringContainsString('UID:appt-7@salonegiulia.it', $ics);
        $this->assertStringContainsString("\r\n", $ics);
        $this->assertStringContainsString('BEGIN:VCALENDAR', $ics);
        $this->assertStringContainsString('SUMMARY:Salone Giulia: Taglio\, Piega', $ics);
        $this->assertStringContainsString('LOCATION:Via Roma 1', $ics);
        $this->assertSame(0, preg_match('/(?<!\r)\n/', $ics));
    }

    public function test_long_lines_are_folded(): void
    {
        $ics = (new IcsGenerator())->forAppointment(AppointmentFactory::make(), str_repeat('Salone ', 30), 'Via Roma 1', 'x.it', 'Europe/Rome');
        foreach (explode("\r\n", $ics) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
        }
    }
}
