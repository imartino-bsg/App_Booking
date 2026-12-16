<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Http\OriginalScheme;
use PHPUnit\Framework\TestCase;

/** La richiesta originale del visitatore era https? (HTTPS diretto, X-Forwarded-Proto, Forwarded) */
final class OriginalSchemeTest extends TestCase
{
    public function test_no_header_is_http(): void
    {
        $this->assertFalse(OriginalScheme::isHttps([]));
        $this->assertFalse(OriginalScheme::isHttps(['HTTPS' => 'off']));
        $this->assertFalse(OriginalScheme::isHttps(['HTTPS' => '']));
    }

    public function test_direct_https(): void
    {
        $this->assertTrue(OriginalScheme::isHttps(['HTTPS' => 'on']));
        $this->assertTrue(OriginalScheme::isHttps(['HTTPS' => '1']));
    }

    public function test_forwarded_only(): void
    {
        $this->assertTrue(OriginalScheme::isHttps(['HTTP_FORWARDED' => 'proto=https']));
        $this->assertTrue(OriginalScheme::isHttps(['HTTP_FORWARDED' => 'for=192.0.2.60;proto=https;by=203.0.113.43']));
        $this->assertTrue(OriginalScheme::isHttps(['HTTP_FORWARDED' => 'for="[2001:db8::1]"; Proto="HTTPS"']));
        // solo il primo elemento della lista: è quello del visitatore
        $this->assertTrue(OriginalScheme::isHttps(['HTTP_FORWARDED' => 'for=192.0.2.60;proto=https, for=10.0.0.1;proto=http']));
        $this->assertFalse(OriginalScheme::isHttps(['HTTP_FORWARDED' => 'for=192.0.2.60;proto=http, for=10.0.0.1;proto=https']));
        $this->assertFalse(OriginalScheme::isHttps(['HTTP_FORWARDED' => 'for=192.0.2.60']));
    }

    public function test_multi_value_x_forwarded_proto_uses_the_first_value(): void
    {
        $this->assertTrue(OriginalScheme::isHttps(['HTTP_X_FORWARDED_PROTO' => 'https, http']));
        $this->assertTrue(OriginalScheme::isHttps(['HTTP_X_FORWARDED_PROTO' => ' https ,http']));
        $this->assertFalse(OriginalScheme::isHttps(['HTTP_X_FORWARDED_PROTO' => 'http, https']));
    }

    public function test_uppercase_values(): void
    {
        $this->assertTrue(OriginalScheme::isHttps(['HTTP_X_FORWARDED_PROTO' => 'HTTPS']));
        $this->assertTrue(OriginalScheme::isHttps(['HTTP_FORWARDED' => 'PROTO=HTTPS']));
        $this->assertTrue(OriginalScheme::isHttps(['HTTPS' => 'ON']));
        $this->assertFalse(OriginalScheme::isHttps(['HTTPS' => 'OFF']));
    }

    public function test_is_forwarded_detects_either_header(): void
    {
        $this->assertFalse(OriginalScheme::isForwarded(['HTTPS' => 'on']));
        $this->assertTrue(OriginalScheme::isForwarded(['HTTP_X_FORWARDED_PROTO' => 'http']));
        $this->assertTrue(OriginalScheme::isForwarded(['HTTP_FORWARDED' => 'for=1.2.3.4']));
        $this->assertFalse(OriginalScheme::isForwarded(['HTTP_X_FORWARDED_PROTO' => '  ']));
    }
}
