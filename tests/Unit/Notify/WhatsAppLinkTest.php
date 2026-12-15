<?php

declare(strict_types=1);

namespace Tests\Unit\Notify;

use App\Notify\WhatsAppLink;
use PHPUnit\Framework\TestCase;
use Tests\Support\AppointmentFactory;

final class WhatsAppLinkTest extends TestCase
{
    public function test_whatsapp_link_uses_normalized_digits(): void
    {
        $url = WhatsAppLink::reminder(AppointmentFactory::make(), 'Salone Giulia');
        $this->assertStringStartsWith('https://wa.me/393331234567?text=', $url);
        $this->assertStringContainsString(rawurlencode('mercoledì 16 dicembre 2026'), $url);
        $text = rawurldecode(substr($url, strlen('https://wa.me/393331234567?text=')));
        $this->assertSame(
            "Ciao Anna Rossi, ti ricordiamo l'appuntamento da Salone Giulia mercoledì 16 dicembre 2026 alle 10:00 (Taglio, Piega). A presto!",
            $text
        );
    }

    public function test_whatsapp_link_null_without_phone(): void
    {
        $this->assertNull(WhatsAppLink::reminder(AppointmentFactory::make(phone: null), 'Salone Giulia'));
        $this->assertNull(WhatsAppLink::reminder(AppointmentFactory::make(phone: ''), 'Salone Giulia'));
    }

    /** @dataProvider phoneFormats */
    public function test_whatsapp_link_normalizes_any_phone_format(string $raw): void
    {
        $url = WhatsAppLink::reminder(AppointmentFactory::make(phone: $raw), 'Salone Giulia');
        $this->assertStringStartsWith('https://wa.me/393331234567?text=', $url);
    }

    /** @return array<string,array{string}> */
    public static function phoneFormats(): array
    {
        return [
            'senza prefisso' => ['333 123 4567'],
            'con +39 e trattino' => ['+39 333-1234567'],
            'con 0039' => ['0039 3331234567'],
        ];
    }

    public function test_whatsapp_link_null_for_unparseable_phone(): void
    {
        $this->assertNull(WhatsAppLink::reminder(AppointmentFactory::make(phone: 'abc'), 'Salone Giulia'));
    }
}
