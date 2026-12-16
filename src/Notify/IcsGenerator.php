<?php

declare(strict_types=1);

namespace App\Notify;

use App\Booking\Appointment;
use DateTimeImmutable;
use DateTimeZone;

final class IcsGenerator
{
    /** Tipo MIME coerente con METHOD:PUBLISH del calendario (alcuni client leggono il metodo dall'intestazione). */
    public const MIME = 'text/calendar; charset=utf-8; method=PUBLISH';

    public function forAppointment(Appointment $a, string $salonName, string $address, string $domain, string $tz): string
    {
        $zone = new DateTimeZone($tz);
        $utc = new DateTimeZone('UTC');
        $services = implode(', ', array_map(static fn ($s) => $s->name, $a->services));
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Prenotazioni//IT',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:appt-' . $a->id . '@' . $domain,
            'DTSTAMP:' . (new DateTimeImmutable('now', $utc))->format('Ymd\THis\Z'),
            'DTSTART:' . self::utc($a->start, $zone, $utc),
            'DTEND:' . self::utc($a->end, $zone, $utc),
            'SUMMARY:' . self::escape($salonName . ($services !== '' ? ': ' . $services : '')),
        ];
        if ($address !== '') {
            $lines[] = 'LOCATION:' . self::escape($address);
        }
        $lines[] = 'END:VEVENT';
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map([self::class, 'fold'], $lines)) . "\r\n";
    }

    /**
     * Ora in UTC ("...Z"): niente TZID, che senza un blocco VTIMEZONE alcuni calendari interpretano male.
     * Le date sono salvate come ora locale del salone: l'orario si legge nel fuso del salone e poi si converte.
     */
    private static function utc(DateTimeImmutable $local, DateTimeZone $zone, DateTimeZone $utc): string
    {
        return (new DateTimeImmutable($local->format('Y-m-d H:i:s'), $zone))->setTimezone($utc)->format('Ymd\THis\Z');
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
