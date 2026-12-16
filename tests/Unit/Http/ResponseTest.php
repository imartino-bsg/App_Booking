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
}
