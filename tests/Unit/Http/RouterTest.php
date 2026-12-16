<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private function req(string $method, string $path): Request
    {
        return new Request($method, $path);
    }

    public function test_matches_static_route(): void
    {
        $r = new Router();
        $r->add('GET', '/privacy', fn() => Response::html('ok'));
        $this->assertSame('ok', $r->dispatch($this->req('GET', '/privacy'))->body);
    }

    public function test_extracts_placeholder_params(): void
    {
        $r = new Router();
        $r->add('PUT', '/admin/api/appointments/{id}', fn(Request $q) => Response::json(['id' => $q->params['id']]));
        $res = $r->dispatch($this->req('PUT', '/admin/api/appointments/42'));
        $this->assertSame('{"id":"42"}', $res->body);
    }

    public function test_placeholder_does_not_cross_slash(): void
    {
        $r = new Router();
        $r->add('GET', '/media/{name}', fn() => Response::html('x'));
        $this->assertSame(404, $r->dispatch($this->req('GET', '/media/a/b'))->status);
    }

    public function test_returns_404_for_unknown_path(): void
    {
        $r = new Router();
        $r->add('GET', '/prenota', fn() => Response::html('x'));
        $this->assertSame(404, $r->dispatch($this->req('GET', '/altro'))->status);
    }

    public function test_returns_405_when_method_not_allowed(): void
    {
        $r = new Router();
        $r->add('GET', '/prenota', fn() => Response::html('x'));
        $this->assertSame(405, $r->dispatch($this->req('POST', '/prenota'))->status);
    }

    public function test_ics_suffix_route(): void
    {
        $r = new Router();
        $r->add('GET', '/account/appuntamenti/{id}.ics', fn(Request $q) => Response::html($q->params['id']));
        $this->assertSame('7', $r->dispatch($this->req('GET', '/account/appuntamenti/7.ics'))->body);
    }

    public function test_same_path_different_methods_dispatch_correctly(): void
    {
        $r = new Router();
        $r->add('GET', '/prenota/telefono', fn() => Response::html('get'));
        $r->add('POST', '/prenota/telefono', fn() => Response::html('post'));
        $this->assertSame('post', $r->dispatch($this->req('POST', '/prenota/telefono'))->body);
    }

    public function test_head_is_dispatched_to_get_with_empty_body(): void
    {
        $r = new Router();
        $r->add('GET', '/privacy', fn() => new Response(200, 'contenuto', ['Content-Type' => 'text/html; charset=utf-8', 'X-Test' => '1']));
        $res = $r->dispatch($this->req('HEAD', '/privacy'));
        $this->assertSame(200, $res->status);
        $this->assertSame('', $res->body);
        $this->assertSame('1', $res->headers['X-Test']);
        $this->assertSame('text/html; charset=utf-8', $res->headers['Content-Type']);
    }

    public function test_head_on_unknown_path_is_404_and_on_post_only_path_is_405(): void
    {
        $r = new Router();
        $r->add('POST', '/admin/login', fn() => Response::html('x'));
        $this->assertSame(404, $r->dispatch($this->req('HEAD', '/altro'))->status);
        $this->assertSame(405, $r->dispatch($this->req('HEAD', '/admin/login'))->status);
    }

    public function test_head_prefers_explicit_head_route(): void
    {
        $r = new Router();
        $r->add('HEAD', '/x', fn() => new Response(204));
        $r->add('GET', '/x', fn() => Response::html('get'));
        $this->assertSame(204, $r->dispatch($this->req('HEAD', '/x'))->status);
    }

    public function test_duplicate_placeholder_is_rejected_when_route_is_added(): void
    {
        $r = new Router();
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('{id}');
        $r->add('GET', '/a/{id}/b/{id}', fn() => Response::html('x'));
    }

    public function test_head_on_no_head_route_is_405_without_running_the_handler(): void
    {
        $r = new Router();
        $runs = 0;
        $r->add('GET', '/auth/google/callback', function () use (&$runs) {
            $runs++;

            return Response::html('consumato');
        }, noHead: true);
        $this->assertSame(405, $r->dispatch($this->req('HEAD', '/auth/google/callback'))->status);
        $this->assertSame(0, $runs);
        $this->assertSame('consumato', $r->dispatch($this->req('GET', '/auth/google/callback'))->body);
        $this->assertSame(1, $runs);
    }

    public function test_404_and_405_use_the_given_responders(): void
    {
        $r = new Router(
            static fn (Request $q): Response => Response::html('nf ' . $q->path, 404),
            static fn (Request $q): Response => Response::html('na ' . $q->method, 405),
        );
        $r->add('GET', '/prenota', fn() => Response::html('x'));
        $this->assertSame('nf /altro', $r->dispatch($this->req('GET', '/altro'))->body);
        $this->assertSame('na POST', $r->dispatch($this->req('POST', '/prenota'))->body);
    }

    public function test_405_carries_allow_header_with_the_methods_of_the_path(): void
    {
        $r = new Router(null, static fn (Request $q): Response => Response::html('na', 405));
        $r->add('GET', '/prenota/telefono', fn() => Response::html('get'));
        $r->add('POST', '/prenota/telefono', fn() => Response::html('post'));
        $r->add('DELETE', '/admin/api/blocks/{id}', fn() => Response::html('x'));
        $this->assertSame('GET, HEAD, POST', $r->dispatch($this->req('PUT', '/prenota/telefono'))->header('Allow'));
        $this->assertSame('DELETE', $r->dispatch($this->req('GET', '/admin/api/blocks/3'))->header('Allow'));
    }

    public function test_405_for_head_on_no_head_route_allows_only_get(): void
    {
        $r = new Router();
        $r->add('GET', '/auth/google', fn() => Response::html('x'), noHead: true);
        $this->assertSame('GET', $r->dispatch($this->req('HEAD', '/auth/google'))->header('Allow'));
    }
}
