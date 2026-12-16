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

    /**
     * Almeno 6 cifre DOPO il prefisso internazionale: per +39/0039 si tolgono le 2 cifre del prefisso; per gli altri
     * prefissi, di cui non si conosce la lunghezza, se ne toglie una (il prefisso più corto possibile).
     */
    #[DataProvider('shortNumbers')]
    public function test_minimum_six_digits_are_counted_without_the_international_prefix(string $in, ?string $out): void
    {
        $this->assertSame($out, PhoneNumber::normalize($in));
    }

    public static function shortNumbers(): array
    {
        return [
            ['0039 123', null],
            ['+39 12345', null],
            ['0039 12345', null],
            ['+39 123456', '+39123456'],
            ['0039 123456', '+39123456'],
            ['123456', '+39123456'],
            ['+1 23456', null],
            ['+1 234567', '+1234567'],
        ];
    }

    /**
     * Regola per "39…" scritto senza "+" né "00": un numero italiano senza prefisso è lungo al massimo 10 cifre se
     * cellulare (che inizia per 3) e un fisso non inizia per 3. Quindi cifre che iniziano per "39" e sono lunghe
     * da 11 a 13 non possono essere un numero nazionale: sono già internazionali (39 + numero). Con 10 cifre o
     * meno restano un numero nazionale (es. il cellulare 393 1234567).
     */
    #[DataProvider('leading39')]
    public function test_leading_39_without_plus_is_national_only_with_a_plausible_italian_length(string $in, string $out): void
    {
        $this->assertSame($out, PhoneNumber::normalize($in));
    }

    public static function leading39(): array
    {
        return [
            'cellulare con prefisso senza +' => ['393331234567', '+393331234567'],
            'cellulare con prefisso e spazi' => ['39 333 123 4567', '+393331234567'],
            'fisso con prefisso senza +' => ['39021234567', '+39021234567'],
            'fisso lungo con prefisso' => ['390212345678', '+390212345678'],
            'cellulare nazionale che inizia per 393' => ['3931234567', '+393931234567'],
            'cellulare nazionale di 9 cifre che inizia per 39' => ['391234567', '+39391234567'],
        ];
    }

    /**
     * "(0)" dopo un prefisso straniero è lo 0 nazionale da non comporre dall'estero (+44 (0)20 → +4420). In Italia
     * lo 0 dei fissi fa parte del numero anche dall'estero (+39 02…): con +39 lo 0 tra parentesi resta.
     */
    #[DataProvider('parenthesizedZero')]
    public function test_parenthesized_trunk_zero(string $in, string $out): void
    {
        $this->assertSame($out, PhoneNumber::normalize($in));
    }

    public static function parenthesizedZero(): array
    {
        return [
            ['+44 (0)20 7946 0000', '+442079460000'],
            ['0044 (0) 20 7946 0000', '+442079460000'],
            ['+44(0)2079460000', '+442079460000'],
            ['+39 (0)2 1234567', '+39021234567'],
            ['0039 (0)2 1234567', '+39021234567'],
        ];
    }

    public function test_digits_strips_plus(): void
    {
        $this->assertSame('393331234567', PhoneNumber::digits('+393331234567'));
    }
}
