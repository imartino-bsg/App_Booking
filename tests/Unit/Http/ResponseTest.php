<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Http\Response;
use JsonException;
use PHPUnit\Framework\TestCase;

final class ResponseTest extends TestCase
{
    public function test_html_sets_utf8_content_type_and_status(): void
    {
        $r = Response::html('<p>Ciao</p>', 404);
        $this->assertSame(404, $r->status);
        $this->assertSame('<p>Ciao</p>', $r->body);
        $this->assertSame('text/html; charset=utf-8', $r->headers['Content-Type']);
        $this->assertSame(200, Response::html('x')->status);
    }

    public function test_json_keeps_unicode_and_slashes_unescaped(): void
    {
        $r = Response::json(['msg' => 'Già prenotato', 'url' => '/prenota/fatto/1'], 409);
        $this->assertSame(409, $r->status);
        $this->assertSame('{"msg":"Già prenotato","url":"/prenota/fatto/1"}', $r->body);
        $this->assertSame('application/json; charset=utf-8', $r->headers['Content-Type']);
    }

    public function test_json_throws_on_unencodable_data(): void
    {
        $this->expectException(JsonException::class);
        Response::json(['x' => "\xB1\x31"]);
    }

    public function test_redirect_has_location_and_empty_body(): void
    {
        $r = Response::redirect('/admin/login');
        $this->assertSame(302, $r->status);
        $this->assertSame('', $r->body);
        $this->assertSame(['Location' => '/admin/login'], $r->headers);
        $this->assertSame(303, Response::redirect('/x', 303)->status);
    }

    public function test_security_headers_do_not_duplicate_differently_cased_names(): void
    {
        $r = (new Response(200, 'x', ['x-frame-options' => 'DENY', 'REFERRER-POLICY' => 'no-referrer']))->withSecurityHeaders();
        $this->assertSame(
            ['x-frame-options' => 'DENY', 'REFERRER-POLICY' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff'],
            $r->headers,
        );
    }

    public function test_allow_framing_replaces_x_frame_options_with_frame_ancestors(): void
    {
        $r = Response::html('widget')
            ->allowFraming(['https://www.salone-rosa.it', 'https://salone-rosa.it'])
            ->withSecurityHeaders();
        $this->assertSame("frame-ancestors 'self' https://www.salone-rosa.it https://salone-rosa.it", $r->headers['Content-Security-Policy']);
        $this->assertArrayNotHasKey('X-Frame-Options', $r->headers);
        $this->assertSame('nosniff', $r->headers['X-Content-Type-Options']);
        $this->assertSame('same-origin', $r->headers['Referrer-Policy']);
    }

    public function test_allow_framing_drops_an_existing_x_frame_options_and_extends_existing_csp(): void
    {
        $r = (new Response(200, 'x', ['X-Frame-Options' => 'SAMEORIGIN', 'content-security-policy' => "default-src 'self'"]))
            ->allowFraming(['https://a.example'])
            ->withSecurityHeaders();
        $this->assertSame(['content-security-policy' => "default-src 'self'; frame-ancestors 'self' https://a.example"], array_diff_key($r->headers, ['X-Content-Type-Options' => 1, 'Referrer-Policy' => 1]));
    }

    public function test_allow_framing_rejects_values_that_are_not_origins(): void
    {
        foreach (["https://a.example; script-src *", 'https://a.example/percorso', '*', 'javascript:x', '', "https://a.example\n"] as $bad) {
            try {
                Response::html('x')->allowFraming([$bad]);
                $this->fail("origine accettata: {$bad}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
