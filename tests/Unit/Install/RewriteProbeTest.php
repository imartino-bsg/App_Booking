<?php

declare(strict_types=1);

namespace Tests\Unit\Install;

use App\Install\RequirementsChecker;
use PHPUnit\Framework\TestCase;

/** La sonda di mod_rewrite contro un server PHP locale: risponde "ok" su /ok e reindirizza /redirect verso /ok. */
final class RewriteProbeTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) stream_socket_get_name($sock, false), strrpos((string) stream_socket_get_name($sock, false), ':') + 1);
        fclose($sock);
        self::$base = 'http://127.0.0.1:' . $port;
        self::$port = $port;
        $cmd = [PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/../../Support/probe-server.php'];
        self::$server = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 50; $i++) {
            $c = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($c !== false) {
                fclose($c);
                return;
            }
            usleep(100000);
        }
        self::fail('server di prova non avviato');
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    public function test_curl_accepts_ok_and_does_not_follow_redirects(): void
    {
        $this->assertTrue(RequirementsChecker::probeWithCurl(self::$base . '/ok'));
        $this->assertFalse(RequirementsChecker::probeWithCurl(self::$base . '/redirect'));
        $this->assertFalse(RequirementsChecker::probeWithCurl(self::$base . '/manca'));
    }

    public function test_stream_fallback_accepts_ok_and_does_not_follow_redirects(): void
    {
        $this->assertTrue(RequirementsChecker::probeWithStream(self::$base . '/ok'));
        $this->assertFalse(RequirementsChecker::probeWithStream(self::$base . '/redirect'));
        $this->assertFalse(RequirementsChecker::probeWithStream(self::$base . '/manca'));
    }

    public function test_only_http_and_https_are_allowed(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'probe');
        file_put_contents($file, 'ok');
        try {
            $this->assertFalse(RequirementsChecker::probeWithCurl('file://' . $file));
            $this->assertFalse(RequirementsChecker::probeWithStream('file://' . $file));
            $this->assertFalse(RequirementsChecker::probeWithStream($file));
        } finally {
            unlink($file);
        }
    }

    /**
     * L'header Host della richiesta arriva dal visitatore: la sonda lo usa come nome del sito ma si collega
     * all'indirizzo del server (SERVER_ADDR), non a dove punta quel nome.
     */
    public function test_curl_connects_to_the_given_address_with_the_site_name_as_host(): void
    {
        $url = 'http://salone.invalid:' . self::$port . '/host';
        $this->assertFalse(RequirementsChecker::probeWithCurl($url), 'nome inesistente senza indirizzo');
        $this->assertTrue(RequirementsChecker::probeWithCurl($url, '127.0.0.1'));
        $this->assertFalse(RequirementsChecker::probeWithCurl('http://salone.invalid:' . self::$port . '/redirect', '127.0.0.1'));
    }

    public function test_stream_connects_to_the_given_address_with_the_site_name_as_host(): void
    {
        $url = 'http://salone.invalid:' . self::$port . '/host';
        $this->assertTrue(RequirementsChecker::probeWithStream($url, '127.0.0.1'));
        $this->assertFalse(RequirementsChecker::probeWithStream('http://salone.invalid:' . self::$port . '/manca', '127.0.0.1'));
    }

    public function test_address_must_be_an_ip(): void
    {
        $this->assertFalse(RequirementsChecker::probeWithCurl('http://salone.invalid:' . self::$port . '/host', 'altro.example'));
        $this->assertFalse(RequirementsChecker::probeWithStream('http://salone.invalid:' . self::$port . '/host', 'altro.example'));
    }
}
