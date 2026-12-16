<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Http\Request;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    /** @var array<string,mixed> */
    private array $server;
    /** @var array<string,mixed> */
    private array $get;
    /** @var array<string,mixed> */
    private array $post;
    /** @var array<string,mixed> */
    private array $files;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $this->get = $_GET;
        $this->post = $_POST;
        $this->files = $_FILES;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_GET = $this->get;
        $_POST = $this->post;
        $_FILES = $this->files;
    }

    /** @param array<string,mixed> $server */
    private function globals(array $server, array $get = [], array $post = []): Request
    {
        foreach (array_keys($_SERVER) as $k) {
            if (str_starts_with((string) $k, 'HTTP_') || in_array($k, ['CONTENT_TYPE', 'CONTENT_LENGTH', 'REQUEST_URI', 'REQUEST_METHOD', 'REMOTE_ADDR'], true)) {
                unset($_SERVER[$k]);
            }
        }
        $_SERVER = $server + $_SERVER;
        $_GET = $get;
        $_POST = $post;
        $_FILES = [];

        return Request::fromGlobals();
    }

    public function test_from_globals_reads_method_path_query_ip_and_headers(): void
    {
        $r = $this->globals([
            'REQUEST_METHOD' => 'get',
            'REQUEST_URI' => '/prenota?giorno=2027-01-05',
            'SCRIPT_NAME' => '/index.php',
            'REMOTE_ADDR' => '203.0.113.7',
            'HTTP_X_CSRF_TOKEN' => 'abc',
            'HTTP_ACCEPT_LANGUAGE' => 'it-IT',
            'CONTENT_TYPE' => 'text/plain',
        ], ['giorno' => '2027-01-05']);

        $this->assertSame('GET', $r->method);
        $this->assertSame('/prenota', $r->path);
        $this->assertSame(['giorno' => '2027-01-05'], $r->query);
        $this->assertSame('203.0.113.7', $r->ip);
        $this->assertSame('abc', $r->header('X-CSRF-Token'));
        $this->assertSame('it-IT', $r->header('accept-language'));
        $this->assertSame('text/plain', $r->header('Content-Type'));
        $this->assertNull($r->header('Authorization'));
        $this->assertSame([], $r->params);
    }

    public function test_from_globals_strips_subfolder_and_decodes_path(): void
    {
        $r = $this->globals(['REQUEST_URI' => '/salone/media/foto%20uno.jpg', 'SCRIPT_NAME' => '/salone/index.php']);
        $this->assertSame('/media/foto uno.jpg', $r->path);

        $this->assertSame('/', $this->globals(['REQUEST_URI' => '/salone', 'SCRIPT_NAME' => '/salone/index.php'])->path);
        // Un percorso che inizia solo come la cartella non viene tagliato.
        $this->assertSame('/saloneX/a', $this->globals(['REQUEST_URI' => '/saloneX/a', 'SCRIPT_NAME' => '/salone/index.php'])->path);
    }

    public function test_from_globals_defaults_without_server_values(): void
    {
        $this->globals([]);
        unset($_SERVER['SCRIPT_NAME']);
        $r = Request::fromGlobals();
        $this->assertSame('GET', $r->method);
        $this->assertSame('/', $r->path);
        $this->assertSame('0.0.0.0', $r->ip);
    }

    public function test_from_globals_post_takes_form_body(): void
    {
        $r = $this->globals(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/login', 'SCRIPT_NAME' => '/index.php'], [], ['email' => 'a@b.it']);
        $this->assertSame('POST', $r->method);
        $this->assertSame(['email' => 'a@b.it'], $r->body);
        $this->assertSame([], $r->json(), 'in CLI php://input è vuoto: json() vuoto, nessun errore');
    }

    public function test_json_decodes_object_body(): void
    {
        $r = new Request('POST', '/admin/api/appointments', rawBody: '{"start":"2027-01-05 10:00","serviceIds":[1,2]}');
        $this->assertSame(['start' => '2027-01-05 10:00', 'serviceIds' => [1, 2]], $r->json());
    }

    public function test_json_is_empty_for_missing_invalid_or_scalar_body(): void
    {
        $this->assertSame([], (new Request('POST', '/'))->json());
        $this->assertSame([], (new Request('POST', '/', rawBody: ''))->json());
        $this->assertSame([], (new Request('POST', '/', rawBody: '{rotto'))->json());
        $this->assertSame([], (new Request('POST', '/', rawBody: '"testo"'))->json());
        $this->assertSame([], (new Request('POST', '/', rawBody: '42'))->json());
    }

    public function test_with_params_keeps_everything_else_including_raw_body(): void
    {
        $r = new Request('PUT', '/x/5', ['q' => '1'], ['b' => '2'], [], ['x-csrf-token' => 't'], '10.0.0.1', [], '{"a":1}');
        $p = $r->withParams(['id' => '5']);
        $this->assertSame(['id' => '5'], $p->params);
        $this->assertSame('PUT', $p->method);
        $this->assertSame(['q' => '1'], $p->query);
        $this->assertSame(['b' => '2'], $p->body);
        $this->assertSame('t', $p->header('X-CSRF-Token'));
        $this->assertSame('10.0.0.1', $p->ip);
        $this->assertSame(['a' => 1], $p->json());
    }
}
