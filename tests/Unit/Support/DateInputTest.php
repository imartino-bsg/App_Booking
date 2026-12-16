<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\DateInput;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class DateInputTest extends TestCase
{
    public function test_valid_date_is_midnight_in_given_timezone(): void
    {
        $d = DateInput::day('2027-03-28', new DateTimeZone('Europe/Rome'));
        $this->assertNotNull($d);
        $this->assertSame('2027-03-28 00:00:00 Europe/Rome', $d->format('Y-m-d H:i:s e'));
    }

    /** @return array<string,array{mixed}> */
    public static function invalid(): array
    {
        return [
            'giorno inesistente' => ['2026-02-30'],
            'mese 13' => ['2026-13-01'],
            'formato italiano' => ['15/12/2026'],
            'senza zeri' => ['2026-1-5'],
            'spazi' => [' 2026-12-15'],
            'a capo finale' => ["2026-12-15\n"],
            'con ora' => ['2026-12-15 10:00'],
            'vuota' => [''],
            'array' => [['2026-12-15']],
            'null' => [null],
            'intero' => [20261215],
        ];
    }

    /** @dataProvider invalid */
    public function test_invalid_input_is_null(mixed $raw): void
    {
        $this->assertNull(DateInput::day($raw, new DateTimeZone('Europe/Rome')));
    }
}
