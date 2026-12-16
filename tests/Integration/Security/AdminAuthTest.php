<?php

declare(strict_types=1);

namespace Tests\Integration\Security;

use App\App;
use App\Config\InstallConfig;
use App\Db\Database;
use App\Http\Request;
use App\Security\AdminAuth;
use App\Security\Csrf;
use App\Security\Role;
use App\Security\Session;
use App\Security\TooManyAttempts;
use App\View;
use InvalidArgumentException;
use Tests\Support\ArrayMailer;
use Tests\Support\DbTestCase;
use Tests\Support\FixedClock;
use Tests\Support\RacingPdo;

final class AdminAuthTest extends DbTestCase
{
    private Session $session;
    private ArrayMailer $mailer;
    private FixedClock $clock;
    private AdminAuth $auth;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = Session::forTesting();
        $this->mailer = new ArrayMailer();
        $this->clock = new FixedClock('2026-12-15 10:00:00');
        $this->auth = $this->makeAuth($this->session);
    }

    private function makeAuth(Session $s): AdminAuth
    {
        $config = $this->config();
        return new AdminAuth(self::$db, $s, $this->mailer, new View(__DIR__ . '/../../../templates', ['basePath' => '/sub']), $config, $this->clock);
    }

    private function config(): InstallConfig
    {
        $path = sys_get_temp_dir() . '/auth_cfg_' . bin2hex(random_bytes(5)) . '.php';
        InstallConfig::write($path, ['app' => ['base_url' => 'https://salone.example/sub'], 'branding' => ['salon_name' => 'Salone Rosa']]);
        $c = InstallConfig::load($path);
        unlink($path);
        return $c;
    }

    public function test_login_success_and_failure(): void
    {
        $id = $this->auth->createUser('Titolare@X.it', 'passwordgiusta1', Role::Owner);

        $this->assertNull($this->auth->attempt('titolare@x.it', 'sbagliata', '1.2.3.4'));
        $this->assertNull($this->auth->current());

        $user = $this->auth->attempt('titolare@x.it', 'passwordgiusta1', '1.2.3.4');
        $this->assertNotNull($user);
        $this->assertSame($id, $user->id);
        $this->assertSame(Role::Owner, $user->role);
        $this->assertSame($id, $this->auth->current()?->id);

        $this->auth->logout();
        $this->assertNull($this->auth->current());
    }

    public function test_lockout_after_five_failures_even_with_right_password(): void
    {
        $this->auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
        for ($i = 0; $i < 5; $i++) {
            $this->assertNull($this->auth->attempt('t@x.it', 'sbagliata', '1.2.3.4'));
        }
        $this->expectException(TooManyAttempts::class);
        $this->auth->attempt('t@x.it', 'passwordgiusta1', '1.2.3.4');
    }

    public function test_four_failures_do_not_lock(): void
    {
        $this->auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
        for ($i = 0; $i < 4; $i++) {
            $this->auth->attempt('t@x.it', 'sbagliata', '1.2.3.4');
        }
        $this->assertNotNull($this->auth->attempt('t@x.it', 'passwordgiusta1', '1.2.3.4'));
    }

    /**
     * $n richieste di accesso ravvicinate: ognuna, dopo la sua prima query, lascia passare per intero la successiva
     * (connessione e sessione proprie) prima di continuare, come richieste parallele sul server. Col vecchio codice
     * (conteggio, poi verifica, poi registrazione dell'errore) tutte vedevano 4 errori e verificavano la password.
     * @param list<string> $results 'rifiutato' (password verificata e sbagliata), 'entrato', 'bloccato'
     */
    private function parallelAttempts(int $n, string $password, array &$results): void
    {
        $pdo = new RacingPdo(self::dsn(self::databaseName()), self::env('TEST_DB_USER', 'booking'), self::env('TEST_DB_PASS', 'booking'));
        if ($n > 1) {
            $pdo->raceBeforeStatement(2, function () use ($n, $password, &$results): void {
                $this->parallelAttempts($n - 1, $password, $results);
            });
        }
        $auth = new AdminAuth(new Database($pdo), Session::forTesting(), $this->mailer, new View(__DIR__ . '/../../../templates'), $this->config(), $this->clock);
        try {
            $results[] = $auth->attempt('t@x.it', $password, '1.2.3.4') === null ? 'rifiutato' : 'entrato';
        } catch (TooManyAttempts) {
            $results[] = 'bloccato';
        }
    }

    public function test_parallel_attempts_cannot_go_past_five_failures(): void
    {
        $this->auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
        for ($i = 0; $i < 4; $i++) {
            $this->auth->attempt('t@x.it', 'sbagliata', '1.2.3.4');
        }

        $results = [];
        $this->parallelAttempts(6, 'sbagliata', $results);
        sort($results);

        // Solo un tentativo arriva alla verifica della password (il quinto); gli altri sono bloccati.
        $this->assertSame(['bloccato', 'bloccato', 'bloccato', 'bloccato', 'bloccato', 'rifiutato'], $results);
        $this->assertSame(5, (int) self::$db->value('SELECT COUNT(*) FROM login_attempts'));
        $this->expectException(TooManyAttempts::class);
        $this->auth->attempt('t@x.it', 'passwordgiusta1', '1.2.3.4');
    }

    public function test_blocked_attempts_do_not_extend_the_lockout(): void
    {
        $this->auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
        for ($i = 0; $i < 5; $i++) {
            $this->auth->attempt('t@x.it', 'sbagliata', '1.2.3.4');
        }
        $this->clock->set('2026-12-15 10:10:00');
        try {
            $this->auth->attempt('t@x.it', 'sbagliata', '1.2.3.4');
            $this->fail('atteso TooManyAttempts');
        } catch (TooManyAttempts) {
        }
        $this->clock->set('2026-12-15 10:16:00');
        $this->assertNotNull($this->auth->attempt('t@x.it', 'passwordgiusta1', '1.2.3.4'));
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM login_attempts'));
    }

    public function test_lockout_expires_after_fifteen_minutes(): void
    {
        $this->auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
        for ($i = 0; $i < 5; $i++) {
            $this->auth->attempt('t@x.it', 'sbagliata', '1.2.3.4');
        }
        $this->clock->set('2026-12-15 10:16:00');
        $this->assertNotNull($this->auth->attempt('t@x.it', 'passwordgiusta1', '1.2.3.4'));
    }

    public function test_lockout_is_per_email(): void
    {
        $this->auth->createUser('a@x.it', 'passwordgiusta1', Role::Owner);
        $this->auth->createUser('b@x.it', 'passwordgiusta1', Role::Owner);
        for ($i = 0; $i < 5; $i++) {
            $this->auth->attempt('a@x.it', 'sbagliata', '1.2.3.4');
        }
        $this->assertNotNull($this->auth->attempt('b@x.it', 'passwordgiusta1', '1.2.3.4'));
    }

    public function test_failed_attempts_are_stored_with_clock_time(): void
    {
        $this->auth->attempt('nessuno@x.it', 'qualunque', '9.9.9.9');
        $row = self::$db->one('SELECT email, ip, attempted_at FROM login_attempts');
        $this->assertSame(['email' => 'nessuno@x.it', 'ip' => '9.9.9.9', 'attempted_at' => '2026-12-15 10:00:00'], $row);
    }

    public function test_installer_role_allows_owner_pages_but_not_vice_versa(): void
    {
        $this->auth->createUser('i@x.it', 'passwordgiusta1', Role::Installer);
        $user = $this->auth->attempt('i@x.it', 'passwordgiusta1', '1.1.1.1');
        $this->assertTrue($user->role->allows(Role::Owner));

        $this->auth->logout();
        $this->auth->createUser('o@x.it', 'passwordgiusta1', Role::Owner);
        $owner = $this->auth->attempt('o@x.it', 'passwordgiusta1', '1.1.1.1');
        $this->assertFalse($owner->role->allows(Role::Installer));
    }

    public function test_reset_flow_is_single_use_and_expires(): void
    {
        $this->auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
        $this->auth->startReset('t@x.it');

        $this->assertCount(1, $this->mailer->sent);
        $mail = $this->mailer->sent[0];
        $this->assertSame('t@x.it', $mail['to']);
        $this->assertSame(1, preg_match('~https://salone\.example/sub/admin/reset\?token=([0-9a-f]{64})~', $mail['html'], $m));
        $token = $m[1];
        $stored = self::$db->value('SELECT reset_token_hash FROM admin_users');
        $this->assertSame(hash('sha256', $token), $stored);

        $this->assertTrue($this->auth->completeReset($token, 'nuovapassword1'));
        $this->assertFalse($this->auth->completeReset($token, 'ancoranuova123'));
        $this->assertNotNull($this->auth->attempt('t@x.it', 'nuovapassword1', '1.1.1.1'));

        // scadenza dopo 61 minuti
        $this->auth->startReset('t@x.it');
        preg_match('~token=([0-9a-f]{64})~', $this->mailer->sent[1]['html'], $m2);
        $this->clock->set('2026-12-15 11:01:00');
        $this->assertFalse($this->auth->completeReset($m2[1], 'nuovapassword2'));
    }

    public function test_reset_token_valid_just_inside_the_hour(): void
    {
        $this->auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
        $this->auth->startReset('t@x.it');
        preg_match('~token=([0-9a-f]{64})~', $this->mailer->sent[0]['html'], $m);
        $this->clock->set('2026-12-15 10:59:00');
        $this->assertTrue($this->auth->completeReset($m[1], 'nuovapassword1'));
    }

    public function test_reset_with_short_password_keeps_token_usable(): void
    {
        $this->auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
        $this->auth->startReset('t@x.it');
        preg_match('~token=([0-9a-f]{64})~', $this->mailer->sent[0]['html'], $m);
        try {
            $this->auth->completeReset($m[1], 'corta');
            $this->fail('attesa InvalidArgumentException');
        } catch (InvalidArgumentException) {
        }
        $this->assertTrue($this->auth->completeReset($m[1], 'nuovapassword1'));
    }

    public function test_completed_reset_closes_other_sessions_and_clears_failed_attempts(): void
    {
        $this->auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
        $phone = $this->makeAuth(Session::forTesting());
        $this->assertNotNull($this->auth->attempt('t@x.it', 'passwordgiusta1', '1.1.1.1'));
        $this->assertNotNull($phone->attempt('t@x.it', 'passwordgiusta1', '1.1.1.1'));
        $other = $this->makeAuth(Session::forTesting());
        for ($i = 0; $i < 5; $i++) {
            $other->attempt('t@x.it', 'sbagliata', '6.6.6.6');
        }

        $this->auth->startReset('t@x.it');
        preg_match('~token=([0-9a-f]{64})~', $this->mailer->sent[0]['html'], $m);
        $this->assertNotNull($this->auth->current(), 'la sola richiesta di reset non chiude nulla');
        $this->assertTrue($this->auth->completeReset($m[1], 'nuovapassword1'));

        $this->assertNull($this->auth->current());
        $this->assertNull($phone->current());
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM login_attempts'));
        $this->assertNotNull($phone->attempt('t@x.it', 'nuovapassword1', '1.1.1.1'));
        $this->assertNotNull($phone->current());
    }

    public function test_reset_request_is_ignored_within_five_minutes_of_the_last(): void
    {
        $this->auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
        $this->auth->startReset('t@x.it');
        preg_match('~token=([0-9a-f]{64})~', $this->mailer->sent[0]['html'], $m);

        $this->clock->set('2026-12-15 10:04:59');
        $this->auth->startReset('t@x.it');
        $this->assertCount(1, $this->mailer->sent);
        $this->assertTrue($this->auth->resetTokenValid($m[1]), 'il primo link resta valido');

        $this->clock->set('2026-12-15 10:05:00');
        $this->auth->startReset('t@x.it');
        $this->assertCount(2, $this->mailer->sent);
        $this->assertFalse($this->auth->resetTokenValid($m[1]), 'un nuovo link sostituisce il precedente');
    }

    public function test_csrf_token_rotates_on_successful_login_only(): void
    {
        $csrf = new Csrf($this->session);
        $this->auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
        $before = $csrf->token();

        $this->auth->attempt('t@x.it', 'sbagliata', '1.1.1.1');
        $this->assertSame($before, $csrf->token(), 'dopo un errore il modulo resta valido');

        $this->auth->attempt('t@x.it', 'passwordgiusta1', '1.1.1.1');
        $this->assertFalse($csrf->check($before));
        $this->assertNotSame($before, $csrf->token());
    }

    public function test_reset_for_unknown_email_sends_nothing(): void
    {
        $this->auth->startReset('nessuno@x.it');
        $this->assertCount(0, $this->mailer->sent);
    }

    public function test_reset_with_garbage_token_fails(): void
    {
        $this->assertFalse($this->auth->completeReset('', 'nuovapassword1'));
        $this->assertFalse($this->auth->completeReset('abc', 'nuovapassword1'));
    }

    public function test_short_password_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->auth->createUser('t@x.it', 'corta', Role::Owner);
    }

    private function app(Session $session): App
    {
        $path = sys_get_temp_dir() . '/auth_app_' . bin2hex(random_bytes(5)) . '.php';
        InstallConfig::write($path, [
            'db' => ['dsn' => self::dsn(self::databaseName()), 'user' => self::env('TEST_DB_USER', 'booking'), 'pass' => self::env('TEST_DB_PASS', 'booking')],
            'app' => ['env' => 'dev', 'base_url' => 'http://localhost/sub'],
            'branding' => ['salon_name' => 'Salone Rosa', 'color_primary' => '#aa1122', 'logo' => 'logo.png'],
        ]);
        $_SERVER['SCRIPT_NAME'] = '/sub/index.php';
        try {
            $app = new App(InstallConfig::load($path));
        } finally {
            unlink($path);
            unset($_SERVER['SCRIPT_NAME']);
        }
        $app->useSession($session);

        return $app;
    }

    public function test_require_admin_redirects_pages_and_401s_api_when_logged_out(): void
    {
        $app = $this->app($this->session);

        $page = $app->requireAdmin(new Request('GET', '/admin'), Role::Owner);
        $this->assertSame(302, $page->status);
        $this->assertSame('/sub/admin/login', $page->headers['Location']);

        $api = $app->requireAdmin(new Request('GET', '/admin/api/day'), Role::Owner);
        $this->assertSame(401, $api->status);
        $this->assertSame(['error' => 'Non autenticato'], json_decode($api->body, true));
    }

    public function test_require_admin_enforces_roles(): void
    {
        $app = $this->app($this->session);
        $app->adminAuth()->createUser('o@x.it', 'passwordgiusta1', Role::Owner);
        $app->adminAuth()->attempt('o@x.it', 'passwordgiusta1', '1.1.1.1');

        $this->assertNull($app->requireAdmin(new Request('GET', '/admin'), Role::Owner));
        $page = $app->requireAdmin(new Request('GET', '/admin/tecnico'), Role::Installer);
        $this->assertSame(403, $page->status);
        $this->assertStringContainsString('<html lang="it">', $page->body, 'pagina completa dal template, non testo nudo');
        $this->assertStringContainsString('Accesso non consentito', $page->body);
        $this->assertStringContainsString('href="/sub/admin"', $page->body);
        $api = $app->requireAdmin(new Request('GET', '/admin/api/day'), Role::Installer);
        $this->assertSame(403, $api->status);
        $this->assertSame(['error' => 'Non consentito'], json_decode($api->body, true));
    }

    public function test_login_over_http_needs_csrf_and_uses_base_path(): void
    {
        $app = $this->app($this->session);
        $app->adminAuth()->createUser('o@x.it', 'passwordgiusta1', Role::Owner);

        $form = $app->handle(new Request('GET', '/admin/login'));
        $this->assertSame(200, $form->status);
        $this->assertStringContainsString('action="/sub/admin/login"', $form->body);
        $this->assertStringContainsString('href="/sub/assets/css/admin.css"', $form->body);
        $token = $app->csrf()->token();
        $this->assertStringContainsString($token, $form->body);

        $noCsrf = $app->handle(new Request('POST', '/admin/login', [], ['email' => 'o@x.it', 'password' => 'passwordgiusta1']));
        $this->assertSame(400, $noCsrf->status);
        $this->assertNull($app->adminAuth()->current());

        $bad = $app->handle(new Request('POST', '/admin/login', [], ['_csrf' => $token, 'email' => 'o@x.it', 'password' => 'no']));
        $this->assertSame(401, $bad->status);
        $this->assertStringContainsString('Email o password non corretti.', $bad->body);

        $ok = $app->handle(new Request('POST', '/admin/login', [], ['_csrf' => $token, 'email' => 'o@x.it', 'password' => 'passwordgiusta1']));
        $this->assertSame(302, $ok->status);
        $this->assertSame('/sub/admin', $ok->headers['Location']);
        $this->assertNotNull($app->adminAuth()->current());
    }

    public function test_overlong_email_is_a_failed_login_without_touching_login_attempts(): void
    {
        $long = str_repeat('a', 186) . '@x.it'; // un carattere oltre la colonna VARCHAR(190)
        $this->assertSame(191, mb_strlen($long));

        $this->assertNull($this->auth->attempt($long, 'qualunque', '1.2.3.4'));
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM login_attempts'));

        $app = $this->app($this->session);
        $token = $app->csrf()->token();
        $r = $app->handle(new Request('POST', '/admin/login', [], ['_csrf' => $token, 'email' => $long, 'password' => 'no']));
        $this->assertSame(401, $r->status);
        $this->assertStringContainsString('Email o password non corretti.', $r->body);
        $this->assertNull($app->adminAuth()->current());
    }

    public function test_invalid_utf8_email_is_a_failed_login_without_queries(): void
    {
        $bad = "o\xC3@x.it"; // byte UTF-8 troncato: MariaDB rifiuterebbe la stringa nella query
        $this->assertNull($this->auth->attempt($bad, 'qualunque', '1.2.3.4'));
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM login_attempts'));

        $app = $this->app($this->session);
        $token = $app->csrf()->token();
        $r = $app->handle(new Request('POST', '/admin/login', [], ['_csrf' => $token, 'email' => $bad, 'password' => 'no']));
        $this->assertSame(401, $r->status);
        $this->assertStringContainsString('Email o password non corretti.', $r->body);
    }

    public function test_lockout_message_over_http(): void
    {
        $app = $this->app($this->session);
        $app->adminAuth()->createUser('o@x.it', 'passwordgiusta1', Role::Owner);
        $token = $app->csrf()->token();
        for ($i = 0; $i < 5; $i++) {
            $app->handle(new Request('POST', '/admin/login', [], ['_csrf' => $token, 'email' => 'o@x.it', 'password' => 'no']));
        }
        $r = $app->handle(new Request('POST', '/admin/login', [], ['_csrf' => $token, 'email' => 'o@x.it', 'password' => 'passwordgiusta1']));
        $this->assertSame(429, $r->status);
        $this->assertStringContainsString('Troppi tentativi. Riprova tra 15 minuti.', $r->body);
    }

    public function test_logout_requires_csrf(): void
    {
        $app = $this->app($this->session);
        $app->adminAuth()->createUser('o@x.it', 'passwordgiusta1', Role::Owner);
        $app->adminAuth()->attempt('o@x.it', 'passwordgiusta1', '1.1.1.1');

        $app->handle(new Request('POST', '/admin/logout'));
        $this->assertNotNull($app->adminAuth()->current());

        $r = $app->handle(new Request('POST', '/admin/logout', [], ['_csrf' => $app->csrf()->token()]));
        $this->assertSame('/sub/admin/login', $r->headers['Location']);
        $this->assertNull($app->adminAuth()->current());
    }

    public function test_reset_pages_use_base_path(): void
    {
        $app = $this->app($this->session);
        $r = $app->handle(new Request('GET', '/admin/password-reset'));
        $this->assertStringContainsString('action="/sub/admin/password-reset"', $r->body);

        $bad = $app->handle(new Request('GET', '/admin/reset', ['token' => 'zzz']));
        $this->assertStringContainsString('href="/sub/admin/password-reset"', $bad->body);
        $this->assertStringContainsString('non è valido', $bad->body);
    }

    public function test_login_page_shows_salon_branding(): void
    {
        $r = $this->app($this->session)->handle(new Request('GET', '/admin/login'));
        $this->assertStringContainsString('<h1>Salone Rosa</h1>', $r->body);
        $this->assertStringContainsString('--color-primary:#aa1122', $r->body);
        $this->assertSame(1, preg_match('~<style>(.*?)</style>~s', $r->body, $m));
        $this->assertStringContainsString('"Segoe UI"', $m[1]);
        $this->assertStringNotContainsString('&quot;', $m[1]);
        $this->assertStringContainsString('src="/sub/media/logo.png"', $r->body);
    }
}
