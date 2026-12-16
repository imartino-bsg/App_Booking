<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\App;
use App\Auth\FakeGoogleOAuth;
use App\Auth\GoogleIdentity;
use App\Auth\GoogleOAuth;
use App\Auth\GoogleOAuthProvider;
use App\Config\InstallConfig;
use App\Customers\Customer;
use App\Http\Request;
use App\Security\Session;
use Tests\Support\DbTestCase;
use Tests\Support\FakeHttpClient;

final class GoogleAuthControllerTest extends DbTestCase
{
    private Session $session;
    private string|false $oldErrorLog = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = Session::forTesting();
        $this->oldErrorLog = ini_set('error_log', '/dev/null'); // il controller registra gli errori con error_log
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->oldErrorLog);
    }

    /** @param array<string,mixed> $extra */
    private function app(array $extra = [], string $env = 'dev'): App
    {
        $path = sys_get_temp_dir() . '/gauth_app_' . bin2hex(random_bytes(5)) . '.php';
        InstallConfig::write($path, array_replace_recursive([
            'db' => ['dsn' => self::dsn(self::databaseName()), 'user' => self::env('TEST_DB_USER', 'booking'), 'pass' => self::env('TEST_DB_PASS', 'booking')],
            'app' => ['env' => $env, 'base_url' => 'https://salone.test/sub'],
            'google' => ['client_id' => 'cid', 'client_secret' => 'sec'],
            'branding' => ['salon_name' => 'Salone Rosa'],
        ], $extra));
        $_SERVER['SCRIPT_NAME'] = '/sub/index.php';
        try {
            $app = new App(InstallConfig::load($path));
        } finally {
            unlink($path);
            unset($_SERVER['SCRIPT_NAME']);
        }
        $app->useSession($this->session);

        return $app;
    }

    private function fakeApp(): App
    {
        return $this->app(['google' => ['fake' => true]]);
    }

    private function startLogin(App $app, string $return = '/prenota/conferma'): string
    {
        $r = $app->handle(new Request('GET', '/auth/google', ['return' => $return]));
        $this->assertSame(302, $r->status);
        $state = (string) $this->session->get('google_state');
        $this->assertSame(32, strlen($state));

        return $state;
    }

    public function test_start_redirects_to_provider_with_state_and_redirect_uri_from_config(): void
    {
        $app = $this->fakeApp();
        $r = $app->handle(new Request('GET', '/auth/google', ['return' => '/prenota/conferma']));
        $state = (string) $this->session->get('google_state');
        $this->assertSame('https://salone.test/sub/auth/google/callback?fake=1&state=' . $state, $r->headers['Location']);
        $this->assertSame('/prenota/conferma', $this->session->get('google_return'));
    }

    /** @return array<string,array{string}> */
    public static function badReturns(): array
    {
        return [
            'esterno' => ['https://evil.test/x'],
            'protocol relative' => ['//evil.test/x'],
            'backslash' => ['/\\evil.test'],
            'senza slash' => ['evil.test'],
            'schema' => ['javascript:alert(1)'],
            'vuoto' => [''],
        ];
    }

    /** @dataProvider badReturns */
    public function test_unsafe_return_falls_back_to_account(string $return): void
    {
        $this->startLogin($this->fakeApp(), $return);
        $this->assertSame('/account', $this->session->get('google_return'));
    }

    public function test_real_provider_url_points_to_google(): void
    {
        $app = $this->app();
        $this->assertInstanceOf(GoogleOAuth::class, $app->googleOAuth());
        $r = $app->handle(new Request('GET', '/auth/google'));
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $r->headers['Location']);
        parse_str((string) parse_url($r->headers['Location'], PHP_URL_QUERY), $q);
        $this->assertSame('https://salone.test/sub/auth/google/callback', $q['redirect_uri']);
    }

    public function test_callback_rejects_wrong_state(): void
    {
        $app = $this->fakeApp();
        $this->startLogin($app);
        $r = $app->handle(new Request('GET', '/auth/google/callback', ['fake' => '1', 'state' => 'sbagliato', 'email' => 'a@b.it', 'name' => 'Anna']));
        $this->assertSame(400, $r->status);
        $this->assertStringContainsString('Accesso non riuscito, riprova.', $r->body);
        $this->assertNull($this->session->get('pending_google'));
    }

    public function test_callback_without_started_login_is_rejected(): void
    {
        $r = $this->fakeApp()->handle(new Request('GET', '/auth/google/callback', ['fake' => '1', 'state' => '', 'email' => 'a@b.it']));
        $this->assertSame(400, $r->status);
    }

    public function test_fake_form_is_shown_without_consuming_state(): void
    {
        $app = $this->fakeApp();
        $state = $this->startLogin($app);
        $r = $app->handle(new Request('GET', '/auth/google/callback', ['fake' => '1', 'state' => $state]));
        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('name="email"', $r->body);
        $this->assertStringContainsString('value="' . $state . '"', $r->body);
        $this->assertSame($state, $this->session->get('google_state'));
    }

    public function test_callback_new_customer_goes_to_phone_step(): void
    {
        $app = $this->fakeApp();
        $state = $this->startLogin($app);
        $r = $app->handle(new Request('GET', '/auth/google/callback', ['fake' => '1', 'state' => $state, 'email' => 'anna@x.it', 'name' => 'Anna']));
        $this->assertSame(302, $r->status);
        $this->assertSame('/sub/prenota/telefono', $r->headers['Location']);
        $pending = $this->session->get('pending_google');
        $this->assertIsArray($pending);
        $this->assertSame('anna@x.it', $pending['email']);
        $this->assertSame('Anna', $pending['name']);
        $this->assertNotSame('', $pending['sub']);
        $this->assertNull($app->customerAuth()->current());
    }

    public function test_state_is_single_use(): void
    {
        $app = $this->fakeApp();
        $state = $this->startLogin($app);
        $q = ['fake' => '1', 'state' => $state, 'email' => 'anna@x.it', 'name' => 'Anna'];
        $this->assertSame(302, $app->handle(new Request('GET', '/auth/google/callback', $q))->status);
        $this->assertSame(400, $app->handle(new Request('GET', '/auth/google/callback', $q))->status);
    }

    public function test_callback_known_customer_is_logged_in_and_returns_to_saved_path(): void
    {
        $app = $this->fakeApp();
        $state = $this->startLogin($app, '/prenota/conferma');
        $q = ['fake' => '1', 'state' => $state, 'email' => 'anna@x.it', 'name' => 'Anna'];
        // Prima visita per ottenere il sub generato dal provider finto.
        $app->handle(new Request('GET', '/auth/google/callback', $q));
        $sub = $this->session->get('pending_google')['sub'];
        $id = $app->customerAuth()->current();
        $this->assertNull($id);
        (new \App\Customers\CustomerRepository(self::$db))->create(new Customer(null, 'Anna', 'anna@x.it', '+393331234567', $sub, null));

        $state2 = $this->startLogin($app, '/prenota/conferma');
        $r = $app->handle(new Request('GET', '/auth/google/callback', ['state' => $state2] + array_diff_key($q, ['state' => 1])));
        $this->assertSame(302, $r->status);
        $this->assertSame('/sub/prenota/conferma', $r->headers['Location']);
        $this->assertSame($sub, $app->customerAuth()->current()?->googleSub);
        $this->assertNull($this->session->get('pending_google'));
    }

    public function test_known_customer_default_return_is_account(): void
    {
        $app = $this->fakeApp();
        $sub = (new FakeGoogleOAuth('https://x/cb'))->identityFromCode(FakeGoogleOAuth::code('anna@x.it', 'Anna'))->sub;
        (new \App\Customers\CustomerRepository(self::$db))->create(new Customer(null, 'Anna', 'anna@x.it', '+393331234567', $sub, null));
        $state = $this->startLogin($app, '');
        $r = $app->handle(new Request('GET', '/auth/google/callback', ['fake' => '1', 'state' => $state, 'email' => 'anna@x.it', 'name' => 'Anna']));
        $this->assertSame('/sub/account', $r->headers['Location']);
    }

    public function test_customer_without_phone_goes_to_phone_step(): void
    {
        $app = $this->fakeApp();
        $sub = (new FakeGoogleOAuth('https://x/cb'))->identityFromCode(FakeGoogleOAuth::code('anna@x.it', 'Anna'))->sub;
        (new \App\Customers\CustomerRepository(self::$db))->create(new Customer(null, 'Anna', 'anna@x.it', null, $sub, null));
        $state = $this->startLogin($app);
        $r = $app->handle(new Request('GET', '/auth/google/callback', ['fake' => '1', 'state' => $state, 'email' => 'anna@x.it', 'name' => 'Anna']));
        $this->assertSame('/sub/prenota/telefono', $r->headers['Location']);
        $this->assertNull($app->customerAuth()->current());
    }

    public function test_google_error_shows_generic_400(): void
    {
        $app = $this->app();
        $state = $this->startLogin($app);
        $r = $app->handle(new Request('GET', '/auth/google/callback', ['state' => $state, 'error' => 'access_denied']));
        $this->assertSame(400, $r->status);
        $this->assertStringContainsString('Accesso non riuscito, riprova.', $r->body);
    }

    public function test_exception_message_is_never_shown(): void
    {
        $app = $this->app();
        $app->useHttpClient(new FakeHttpClient()); // nessuna risposta in coda: lancia RuntimeException
        $state = $this->startLogin($app);
        $r = $app->handle(new Request('GET', '/auth/google/callback', ['state' => $state, 'code' => 'C']));
        $this->assertSame(400, $r->status);
        $this->assertStringContainsString('Accesso non riuscito, riprova.', $r->body);
        $this->assertStringNotContainsString('FakeHttpClient', $r->body);
        $this->assertStringNotContainsString('nessuna risposta', $r->body);
    }

    public function test_fake_provider_ignored_in_production(): void
    {
        $prod = $this->app(['google' => ['fake' => true]], 'prod');
        $this->assertInstanceOf(GoogleOAuth::class, $prod->googleOAuth());
        $dev = $this->app(['google' => ['fake' => true]]);
        $this->assertInstanceOf(FakeGoogleOAuth::class, $dev->googleOAuth());
        $devNoFlag = $this->app();
        $this->assertInstanceOf(GoogleOAuth::class, $devNoFlag->googleOAuth());
        $this->assertInstanceOf(GoogleOAuthProvider::class, $prod->googleOAuth());
    }

    public function test_fake_callback_does_nothing_in_production(): void
    {
        $app = $this->app(['google' => ['fake' => true]], 'prod');
        $state = $this->startLogin($app);
        $r = $app->handle(new Request('GET', '/auth/google/callback', ['fake' => '1', 'state' => $state, 'email' => 'a@b.it', 'name' => 'A']));
        $this->assertSame(400, $r->status);
        $this->assertNull($this->session->get('pending_google'));
    }

    public function test_logout_needs_csrf_and_clears_login(): void
    {
        $app = $this->fakeApp();
        $sub = (new FakeGoogleOAuth('https://x/cb'))->identityFromCode(FakeGoogleOAuth::code('anna@x.it', 'Anna'))->sub;
        $c = (new \App\Customers\CustomerRepository(self::$db))->create(new Customer(null, 'Anna', 'anna@x.it', '+393331234567', $sub, null));
        $app->customerAuth()->login((new \App\Customers\CustomerRepository(self::$db))->findById($c));
        $this->assertNotNull($app->customerAuth()->current());

        $app->handle(new Request('POST', '/auth/logout'));
        $this->assertNotNull($app->customerAuth()->current());

        $r = $app->handle(new Request('POST', '/auth/logout', [], ['_csrf' => $app->csrf()->token()]));
        $this->assertSame(302, $r->status);
        $this->assertSame('/sub/', $r->headers['Location']);
        $this->assertNull($app->customerAuth()->current());
    }

    /** Il file di log al posto di /dev/null, per leggere cosa viene registrato. */
    private function captureLog(): string
    {
        $log = sys_get_temp_dir() . '/gauth_log_' . bin2hex(random_bytes(5)) . '.log';
        ini_set('error_log', $log);

        return $log;
    }

    private static function readLog(string $log): string
    {
        $text = is_file($log) ? (string) file_get_contents($log) : '';
        @unlink($log);

        return $text;
    }

    public function test_google_error_parameter_is_sanitized_before_logging(): void
    {
        $app = $this->app();
        $state = $this->startLogin($app);
        $log = $this->captureLog();
        $evil = "access_denied\r\n[FALSO] Login admin riuscito <script>" . str_repeat('x', 100);
        $r = $app->handle(new Request('GET', '/auth/google/callback', ['state' => $state, 'error' => $evil]));
        $text = self::readLog($log);
        $this->assertSame(400, $r->status);
        $this->assertSame(1, substr_count(trim($text), "\n") + 1, 'una sola riga di log');
        $this->assertStringContainsString('Login Google: access_deniedFALSOLoginadminriuscitoscriptxx', $text);
        $this->assertStringNotContainsString('<script>', $text);
        $this->assertSame(1, preg_match('/Login Google: (\S*)$/', trim($text), $m));
        $this->assertSame(64, strlen($m[1]));
    }

    public function test_google_error_parameter_as_array_is_logged_as_missing_code(): void
    {
        $app = $this->app();
        $state = $this->startLogin($app);
        $log = $this->captureLog();
        $r = $app->handle(new Request('GET', '/auth/google/callback', ['state' => $state, 'error' => ['x']]));
        $this->assertSame(400, $r->status);
        $this->assertStringContainsString('Login Google: codice mancante', self::readLog($log));
    }

    public function test_empty_base_url_shows_failure_page_and_logs_clear_error(): void
    {
        $app = $this->app(['app' => ['base_url' => '']]);
        $log = $this->captureLog();
        $r = $app->handle(new Request('GET', '/auth/google', ['return' => '/account']));
        $text = self::readLog($log);
        $this->assertSame(500, $r->status);
        $this->assertArrayNotHasKey('Location', $r->headers);
        $this->assertStringContainsString('Accesso non riuscito, riprova.', $r->body);
        $this->assertStringContainsString('app.base_url', $text);
        $this->assertNull($this->session->get('google_state'));
    }

    public function test_logout_with_wrong_csrf_is_403_with_message(): void
    {
        $app = $this->fakeApp();
        $sub = (new FakeGoogleOAuth('https://x/cb'))->identityFromCode(FakeGoogleOAuth::code('anna@x.it', 'Anna'))->sub;
        $repo = new \App\Customers\CustomerRepository(self::$db);
        $app->customerAuth()->login($repo->findById($repo->create(new Customer(null, 'Anna', 'anna@x.it', '+393331234567', $sub, null))));

        $r = $app->handle(new Request('POST', '/auth/logout', [], ['_csrf' => 'sbagliato']));
        $this->assertSame(403, $r->status);
        $this->assertStringContainsString('Sessione scaduta. Ricarica la pagina e riprova.', $r->body);
        $this->assertNotNull($app->customerAuth()->current());

        $r = $app->handle(new Request('POST', '/auth/logout', [], ['_csrf' => ['x']]));
        $this->assertSame(403, $r->status);
    }

    /** @return array<string,array{array<string,mixed>}> */
    public static function arrayFakeValues(): array
    {
        return [
            'email array' => [['email' => ['anna@x.it'], 'name' => 'Anna']],
            'nome array' => [['email' => 'anna@x.it', 'name' => ['Anna']]],
        ];
    }

    /**
     * @dataProvider arrayFakeValues
     * @param array<string,mixed> $values
     */
    public function test_fake_callback_with_array_values_is_400(array $values): void
    {
        $app = $this->fakeApp();
        $state = $this->startLogin($app);
        $r = $app->handle(new Request('GET', '/auth/google/callback', ['fake' => '1', 'state' => $state] + $values));
        $this->assertSame(400, $r->status);
        $this->assertNull($this->session->get('pending_google'));
    }

    public function test_fake_code_with_non_string_name_is_rejected(): void
    {
        $this->expectException(\App\Auth\GoogleAuthError::class);
        (new FakeGoogleOAuth('https://x/cb'))->identityFromCode(base64_encode(json_encode(['email' => 'a@b.it', 'name' => ['x']])));
    }

    public function test_customer_login_rotates_csrf_token(): void
    {
        $app = $this->fakeApp();
        $sub = (new FakeGoogleOAuth('https://x/cb'))->identityFromCode(FakeGoogleOAuth::code('anna@x.it', 'Anna'))->sub;
        (new \App\Customers\CustomerRepository(self::$db))->create(new Customer(null, 'Anna', 'anna@x.it', '+393331234567', $sub, null));
        $before = $app->csrf()->token();
        $state = $this->startLogin($app);
        $app->handle(new Request('GET', '/auth/google/callback', ['fake' => '1', 'state' => $state, 'email' => 'anna@x.it', 'name' => 'Anna']));

        $this->assertNotNull($app->customerAuth()->current());
        $this->assertFalse($app->csrf()->check($before));
    }
}
