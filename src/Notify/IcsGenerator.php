<?php

declare(strict_types=1);

namespace App\Notify;

use App\Booking\Appointment;
use DateTimeImmutable;
use DateTimeZone;

final class IcsGenerator
{
    public function forAppointment(Appointment $a, string $salonName, string $address, string $domain, string $tz): string
    {
        $zone = new DateTimeZone($tz);
        $start = $a->start->setTimezone($zone);
        $end = $a->end->setTimezone($zone);
        $services = implode(', ', array_map(static fn ($s) => $s->name, $a->services));
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Prenotazioni//IT',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:appt-' . $a->id . '@' . $domain,
            'DTSTAMP:' . (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Ymd\THis\Z'),
            'DTSTART;TZID=' . $tz . ':' . $start->format('Ymd\THis'),
            'DTEND;TZID=' . $tz . ':' . $end->format('Ymd\THis'),
            'SUMMARY:' . self::escape($salonName . ($services !== '' ? ': ' . $services : '')),
        ];
        if ($address !== '') {
            $lines[] = 'LOCATION:' . self::escape($address);
        }
        $lines[] = 'END:VEVENT';
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map([self::class, 'fold'], $lines)) . "\r\n";
    }

    private static function escape(string $s): string
    {
        return str_replace(["\\", ';', ',', "\r\n", "\n", "\r"], ['\\\\', '\;', '\,', '\n', '\n', '\n'], $s);
    }

    /** Piega a 75 ottetti senza spezzare caratteri UTF-8. */
    private static function fold(string $line): string
    {
        $out = '';
        $limit = 75;
        while (strlen($line) > $limit) {
            $cut = $limit;
            while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
                $cut--;
            }
            $out .= substr($line, 0, $cut) . "\r\n ";
            $line = substr($line, $cut);
            $limit = 74; // lo spazio iniziale conta
        }

        return $out . $line;
    }
}
