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
}
