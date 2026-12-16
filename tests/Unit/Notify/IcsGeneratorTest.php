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

    public function test_text_values_escape_semicolon_comma_backslash_and_newlines(): void
    {
        $ics = (new IcsGenerator())->forAppointment(AppointmentFactory::make(), 'Salone; Bella, C\\D', "Via Roma 1\r\nScala B\nInt. 3", 'x.it', 'Europe/Rome');
        $this->assertStringContainsString('SUMMARY:Salone\; Bella\, C\\\\D: Taglio\, Piega' . "\r\n", $ics);
        $this->assertStringContainsString('LOCATION:Via Roma 1\\nScala B\\nInt. 3' . "\r\n", $ics);
    }

    public function test_folding_at_75_octets_never_splits_a_multibyte_character(): void
    {
        // "SUMMARY:" sono 8 ottetti e ogni "è" 2: un taglio cieco a 75 ottetti cadrebbe in mezzo a un carattere.
        $name = str_repeat('è', 120);
        $this->assertFalse(mb_check_encoding(substr('SUMMARY:' . $name, 0, 75), 'UTF-8'));
        $ics = (new IcsGenerator())->forAppointment(AppointmentFactory::make(), $name, '', 'x.it', 'Europe/Rome');

        $lines = explode("\r\n", rtrim($ics, "\r\n"));
        $folded = 0;
        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
            $this->assertTrue(mb_check_encoding($line, 'UTF-8'), 'riga con un carattere spezzato: ' . bin2hex($line));
            $folded += str_starts_with($line, ' ') ? 1 : 0;
        }
        $this->assertGreaterThan(2, $folded);
        // Togliendo CRLF + spazio si ritrova la riga originale intatta.
        $this->assertStringContainsString('SUMMARY:' . $name . ': Taglio\, Piega' . "\r\n", str_replace("\r\n ", '', $ics));
    }

    public function test_method_publish_is_declared_once_in_the_calendar_and_in_the_mime_type(): void
    {
        $ics = (new IcsGenerator())->forAppointment(AppointmentFactory::make(), 'S', '', 'x.it', 'Europe/Rome');
        $this->assertSame(1, substr_count($ics, 'METHOD:'));
        $this->assertMatchesRegularExpression('/^BEGIN:VCALENDAR\r\n(?:(?!BEGIN:VEVENT).*\r\n)*METHOD:PUBLISH\r\n/', $ics);
        // PUBLISH non ha partecipanti né organizzatore (RFC 5546)
        $this->assertStringNotContainsString('ATTENDEE', $ics);
        $this->assertStringNotContainsString('ORGANIZER', $ics);
        $this->assertStringContainsString('method=PUBLISH', IcsGenerator::MIME);
        $this->assertStringStartsWith('text/calendar;', IcsGenerator::MIME);
    }
}
