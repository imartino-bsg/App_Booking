<?php

declare(strict_types=1);

namespace Tests\Unit\Customers;

use App\Customers\PhoneNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhoneNumberTest extends TestCase
{
    #[DataProvider('phones')]
    public function test_normalize(string $in, ?string $out): void
    {
        $this->assertSame($out, PhoneNumber::normalize($in));
    }

    public static function phones(): array
    {
        return [
            ['333 123 4567', '+393331234567'],
            ['+39 333-1234567', '+393331234567'],
            ['0039 3331234567', '+393331234567'],
            ['02 1234567', '+39021234567'],
            ['+41 79 123 45 67', '+41791234567'],
            ['abc', null],
            ['123', null],
            ['', null],
            ['+39 333 123 4567 8901 2345', null],
            ['(333) 123.4567', '+393331234567'],
        ];
    }

    public function test_digits_strips_plus(): void
    {
        $this->assertSame('393331234567', PhoneNumber::digits('+393331234567'));
    }
}
