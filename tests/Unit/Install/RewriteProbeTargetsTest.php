<?php

declare(strict_types=1);

namespace Tests\Unit\Install;

use App\Install\RequirementsChecker;
use PHPUnit\Framework\TestCase;

/**
 * Da quali indirizzi parte la sonda di mod_rewrite: prima il server stesso (SERVER_ADDR:SERVER_PORT) quando lo
 * schema coincide con quello del server, poi una sola volta il nome del sito come prima (porta predefinita).
 */
final class RewriteProbeTargetsTest extends TestCase
{
    /** @return array{0: bool, 1: list<array{0:string, 1:?string}>} esito e tentativi fatti */
    private function run_(array $server, array $answers): array
    {
        $calls = [];
        $ok = RequirementsChecker::probeRewrite($server, '/salone', function (string $url, ?string $to) use (&$calls, $answers): bool {
            $calls[] = [$url, $to];

            return $answers[count($calls) - 1] ?? false;
        });

        return [$ok, $calls];
    }

    public function test_plain_http_connects_to_the_server_address_and_port(): void
    {
        [$ok, $calls] = $this->run_(['HTTP_HOST' => 'salone.it', 'SERVER_ADDR' => '10.0.0.5', 'SERVER_PORT' => '8080'], [true]);
        $this->assertTrue($ok);
        $this->assertSame([['http://salone.it:8080/salone/install/rewrite-check', '10.0.0.5']], $calls);
    }

    public function test_direct_https_uses_the_server_port_with_https(): void
    {
        [$ok, $calls] = $this->run_(['HTTP_HOST' => 'salone.it', 'HTTPS' => 'on', 'SERVER_ADDR' => '10.0.0.5', 'SERVER_PORT' => '443'], [true]);
        $this->assertTrue($ok);
        $this->assertSame([['https://salone.it:443/salone/install/rewrite-check', '10.0.0.5']], $calls);
    }

    /** TLS terminato da un proxy (Cloudflare, nginx davanti ad Apache): niente https verso la porta 80 del server. */
    public function test_forwarded_https_uses_only_the_site_name_on_the_default_port(): void
    {
        [$ok, $calls] = $this->run_([
            'HTTP_HOST' => 'salone.it', 'HTTP_X_FORWARDED_PROTO' => 'https', 'SERVER_ADDR' => '10.0.0.5', 'SERVER_PORT' => '80',
        ], [true]);
        $this->assertTrue($ok);
        $this->assertSame([['https://salone.it/salone/install/rewrite-check', null]], $calls);
    }

    public function test_forwarded_http_also_skips_the_server_address(): void
    {
        [, $calls] = $this->run_([
            'HTTP_HOST' => 'salone.it', 'HTTP_X_FORWARDED_PROTO' => 'http', 'SERVER_ADDR' => '10.0.0.5', 'SERVER_PORT' => '8080',
        ], [true]);
        $this->assertSame([['http://salone.it/salone/install/rewrite-check', null]], $calls);
    }

    public function test_failed_server_address_probe_is_retried_once_with_the_site_name(): void
    {
        [$ok, $calls] = $this->run_(['HTTP_HOST' => 'salone.it', 'SERVER_ADDR' => '10.0.0.5', 'SERVER_PORT' => '8080'], [false, true]);
        $this->assertTrue($ok);
        $this->assertSame([
            ['http://salone.it:8080/salone/install/rewrite-check', '10.0.0.5'],
            ['http://salone.it/salone/install/rewrite-check', null],
        ], $calls);

        [$ok, $calls] = $this->run_(['HTTP_HOST' => 'salone.it', 'SERVER_ADDR' => '10.0.0.5', 'SERVER_PORT' => '8080'], [false, false]);
        $this->assertFalse($ok);
        $this->assertCount(2, $calls);
    }

    public function test_host_with_port_is_kept_for_the_site_name_probe(): void
    {
        [, $calls] = $this->run_(['HTTP_HOST' => 'salone.it:8443', 'HTTP_X_FORWARDED_PROTO' => 'https'], [true]);
        $this->assertSame([['https://salone.it:8443/salone/install/rewrite-check', null]], $calls);
    }

    public function test_without_a_valid_server_address_only_the_site_name_is_tried(): void
    {
        [, $calls] = $this->run_(['HTTP_HOST' => 'salone.it', 'SERVER_ADDR' => 'boh', 'SERVER_PORT' => '80'], [false]);
        $this->assertSame([['http://salone.it/salone/install/rewrite-check', null]], $calls);
    }

    public function test_bad_host_is_not_probed(): void
    {
        [$ok, $calls] = $this->run_(['HTTP_HOST' => 'evil.example/x?', 'SERVER_ADDR' => '10.0.0.5', 'SERVER_PORT' => '80'], [true]);
        $this->assertFalse($ok);
        $this->assertSame([], $calls);
    }

    /** Il nuovo tentativo col nome del sito usa lo schema del visitatore anche da Forwarded o da un X-Forwarded-Proto con più valori. */
    public function test_fallback_reads_forwarded_and_multi_value_x_forwarded_proto(): void
    {
        [, $calls] = $this->run_(['HTTP_HOST' => 'salone.it', 'HTTP_FORWARDED' => 'for=1.2.3.4;proto=https', 'SERVER_ADDR' => '10.0.0.5', 'SERVER_PORT' => '80'], [true]);
        $this->assertSame([['https://salone.it/salone/install/rewrite-check', null]], $calls);

        [, $calls] = $this->run_(['HTTP_HOST' => 'salone.it', 'HTTP_X_FORWARDED_PROTO' => 'HTTPS, http'], [true]);
        $this->assertSame([['https://salone.it/salone/install/rewrite-check', null]], $calls);
    }
}
