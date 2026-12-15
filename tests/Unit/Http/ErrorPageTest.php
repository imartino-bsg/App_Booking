<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Http\ErrorPage;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ErrorPageTest extends TestCase
{
    /** @var list<string> */
    private array $logged = [];

    private function render(string $path): \App\Http\Response
    {
        $e = new RuntimeException('SQLSTATE[HY000] dettaglio-interno /var/www/segreto.php', 0, new \LogicException('causa-interna'));

        return ErrorPage::response($e, $path, function (string $m): void {
            $this->logged[] = $m;
        });
    }

    public function test_page_is_a_friendly_500_without_internals(): void
    {
        $r = $this->render('/prenota');

        $this->assertSame(500, $r->status);
        $this->assertSame('text/html; charset=utf-8', $r->headers['Content-Type']);
        $this->assertSame('no-store', $r->headers['Cache-Control']);
        $this->assertStringContainsString('Si è verificato un errore. Riprova tra poco.', $r->body);
        $this->assertStringContainsString('<html lang="it">', $r->body);
        foreach (['dettaglio-interno', 'segreto.php', 'RuntimeException', 'causa-interna', 'SQLSTATE'] as $internal) {
            $this->assertStringNotContainsString($internal, $r->body);
        }
    }

    public function test_api_paths_get_json(): void
    {
        foreach (['/api/slots', '/admin/api/day', '/admin/api/appointments/3'] as $path) {
            $r = $this->render($path);
            $this->assertSame(500, $r->status);
            $this->assertSame('application/json; charset=utf-8', $r->headers['Content-Type']);
            $this->assertSame('{"error":"Errore interno."}', $r->body);
        }
        $this->assertSame('text/html; charset=utf-8', $this->render('/admin/impostazioni/servizi')->headers['Content-Type']);
        $this->assertSame('text/html; charset=utf-8', $this->render('/apis')->headers['Content-Type']);
    }

    public function test_exception_is_logged_with_its_cause_but_without_trace(): void
    {
        $this->render('/prenota');

        $this->assertCount(1, $this->logged);
        $this->assertStringContainsString('/prenota', $this->logged[0]);
        $this->assertStringContainsString('RuntimeException: SQLSTATE[HY000] dettaglio-interno', $this->logged[0]);
        $this->assertStringContainsString('LogicException: causa-interna', $this->logged[0]);
        $this->assertStringContainsString(__FILE__, $this->logged[0]);
        $this->assertStringNotContainsString('#0 ', $this->logged[0]);
    }
}
