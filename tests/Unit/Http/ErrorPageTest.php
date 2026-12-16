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

    public function test_html_error_page_has_security_headers(): void
    {
        $r = $this->render('/prenota');
        $this->assertSame('SAMEORIGIN', $r->headers['X-Frame-Options']);
        $this->assertSame('nosniff', $r->headers['X-Content-Type-Options']);
        $this->assertSame('same-origin', $r->headers['Referrer-Policy']);
    }

    public function test_fatal_error_before_output_gets_the_italian_500_page(): void
    {
        foreach ([E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR] as $type) {
            $r = ErrorPage::forFatalError(['type' => $type, 'message' => 'Allowed memory size exhausted', 'file' => '/x.php', 'line' => 3], false, '/prenota');
            $this->assertNotNull($r);
            $this->assertSame(500, $r->status);
            $this->assertStringContainsString('Si è verificato un errore. Riprova tra poco.', $r->body);
            $this->assertStringNotContainsString('memory', $r->body);
        }
        $api = ErrorPage::forFatalError(['type' => E_ERROR, 'message' => 'x', 'file' => '/x.php', 'line' => 1], false, '/api/slots');
        $this->assertSame('{"error":"Errore interno."}', $api?->body);
    }

    public function test_no_page_for_non_fatal_errors_no_error_or_output_already_sent(): void
    {
        $this->assertNull(ErrorPage::forFatalError(null, false, '/'));
        $this->assertNull(ErrorPage::forFatalError(['type' => E_WARNING, 'message' => 'w', 'file' => '/x.php', 'line' => 1], false, '/'));
        $this->assertNull(ErrorPage::forFatalError(['type' => E_USER_ERROR, 'message' => 'u', 'file' => '/x.php', 'line' => 1], false, '/'));
        $this->assertNull(ErrorPage::forFatalError(['type' => E_ERROR, 'message' => 'x', 'file' => '/x.php', 'line' => 1], true, '/'));
    }

    /** Un vero errore fatale (memoria esaurita) in un processo separato: il gestore di chiusura manda la pagina. */
    public function test_registered_handler_sends_page_on_real_fatal_error(): void
    {
        $base = (string) tempnam(sys_get_temp_dir(), 'fatal_'); // crea il file $base: va tolto anche lui
        $script = $base . '.php';
        file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ";\n"
            . "App\\Http\\ErrorPage::registerFatalHandler(static fn (): string => '/prenota');\n"
            . "ini_set('memory_limit', '16M');\n"
            . "\$s = str_repeat('x', 64 * 1024 * 1024);\n");
        try {
            exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -d log_errors=0 ' . escapeshellarg($script), $out, $code);
        } finally {
            unlink($script);
            unlink($base);
        }
        $body = implode("\n", $out);
        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('Si è verificato un errore. Riprova tra poco.', $body);
        $this->assertStringNotContainsString('memory', $body);
    }

    public function test_is_api_is_the_single_rule_for_json_paths(): void
    {
        $this->assertTrue(ErrorPage::isApi('/api/slots'));
        $this->assertTrue(ErrorPage::isApi('/admin/api/day'));
        $this->assertFalse(ErrorPage::isApi('/admin/apix'));
        $this->assertFalse(ErrorPage::isApi('/prenota'));
        $this->assertFalse(method_exists(\App\Web\ErrorResponses::class, 'isApi'), 'una sola definizione');
    }
}
