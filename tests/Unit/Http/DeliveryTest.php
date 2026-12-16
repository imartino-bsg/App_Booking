<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Http\Delivery;
use App\Http\Response;
use PHPUnit\Framework\TestCase;

final class DeliveryTest extends TestCase
{
    public function test_finisher_prefers_fastcgi_then_litespeed(): void
    {
        $this->assertSame('fastcgi_finish_request', Delivery::finisher(static fn (string $f): bool => true));
        $this->assertSame(
            'litespeed_finish_request',
            Delivery::finisher(static fn (string $f): bool => $f === 'litespeed_finish_request'),
        );
        $this->assertNull(Delivery::finisher(static fn (string $f): bool => false));
    }

    public function test_with_finisher_response_is_unchanged(): void
    {
        $r = Response::html('ciao');
        $this->assertSame($r, (new Delivery('fastcgi_finish_request', false))->prepare($r, 'GET'));
    }

    public function test_without_finisher_connection_closes_after_content_length(): void
    {
        $r = (new Delivery(null, false))->prepare(Response::html('città'), 'GET');
        $this->assertSame('close', $r->headers['Connection']);
        $this->assertSame((string) strlen('città'), $r->headers['Content-Length']);
        $this->assertSame('text/html; charset=utf-8', $r->headers['Content-Type']);
    }

    /** Con zlib.output_compression il corpo inviato è compresso: una Content-Length del corpo originale sarebbe falsa. */
    public function test_no_content_length_with_output_compression(): void
    {
        $r = (new Delivery(null, true))->prepare(Response::html('ciao'), 'GET');
        $this->assertSame('close', $r->headers['Connection']);
        $this->assertArrayNotHasKey('Content-Length', $r->headers);
    }

    public function test_no_content_length_for_head(): void
    {
        $r = (new Delivery(null, false))->prepare(new Response(200, '', ['Content-Type' => 'text/html; charset=utf-8']), 'HEAD');
        $this->assertArrayNotHasKey('Content-Length', $r->headers);
    }

    public function test_compression_flag_from_ini_values(): void
    {
        foreach (['1' => true, 'On' => true, 'on' => true, '4096' => true, '0' => false, 'Off' => false, '' => false] as $ini => $on) {
            $this->assertSame($on, Delivery::compressionEnabled((string) $ini), "zlib.output_compression={$ini}");
        }
    }
}
