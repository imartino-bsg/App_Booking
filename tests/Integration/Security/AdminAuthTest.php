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

    /** Un tentativo con connessione e sessione proprie (lock senza attesa), come un'altra richiesta sul server. */
    private function attemptOn(RacingPdo $pdo, string $password): string
    {
        $auth = new AdminAuth(new Database($pdo), Session::forTesting(), $this->mailer, new View(__DIR__ . '/../../../templates'), $this->config(), $this->clock, 0);
        try {
            return $auth->attempt('t@x.it', $password, '1.2.3.4') === null ? 'rifiutato' : 'entrato';
        } catch (TooManyAttempts) {
            return 'bloccato';
        }
    }

    /**
     * Con 4 errori già registrati, mentre la nostra richiesta è nel punto indicato altre 5 richieste arrivano e
     * finiscono. Col vecchio codice (conteggio, poi verifica, poi registrazione dell'errore), infilate dopo il
     * conteggio, tutte vedevano 4 errori e provavano la password.
     * @return list<string> esiti ordinati
     */
    private function racedAttempts(callable $arm): array
    {
        $this->auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
        for ($i = 0; $i < 4; $i++) {
            $this->auth->attempt('t@x.it', 'sbagliata', '1.2.3.4');
        }
        $results = [];
        $pdo = $this->racingConnection();
        $arm($pdo, function () use (&$results): void {
            for ($i = 0; $i < 5; $i++) {
                $results[] = $this->attemptOn($this->racingConnection(), 'sbagliata');
            }
        });
        $results[] = $this->attemptOn($pdo, 'sbagliata');
        sort($results);

        return $results;
    }

    public function test_requests_arriving_inside_the_critical_section_are_blocked(): void
    {
        // Subito dopo la nostra prima query (il lock): le altre trovano il lock preso.
        $results = $this->racedAttempts(static fn (RacingPdo $pdo, \Closure $others) => $pdo->raceBeforeStatement(2, $others));

        $this->assertSame(['bloccato', 'bloccato', 'bloccato', 'bloccato', 'bloccato', 'rifiutato'], $results);
        $this->assertSame(5, (int) self::$db->value('SELECT COUNT(*) FROM login_attempts'));
    }

    public function test_requests_arriving_before_our_password_check_count_our_attempt(): void
    {
        // Dopo il lock, prima della verifica della password: le altre vedono già il nostro quinto tentativo.
        $results = $this->racedAttempts(static fn (RacingPdo $pdo, \Closure $others) => $pdo->raceBefore('SELECT id, email, password_hash, role', $others));

        $this->assertSame(['bloccato', 'bloccato', 'bloccato', 'bloccato', 'bloccato', 'rifiutato'], $results);
        $this->assertSame(5, (int) self::$db->value('SELECT COUNT(*) FROM login_attempts'));
        $this->expectException(TooManyAttempts::class);
        $this->auth->attempt('t@x.it', 'passwordgiusta1', '1.2.3.4');
    }

    private static function lockName(string $email): string
    {
        return 'login:' . sha1($email);
    }

    private function racingConnection(): RacingPdo
    {
        return new RacingPdo(self::dsn(self::databaseName()), self::env('TEST_DB_USER', 'booking'), self::env('TEST_DB_PASS', 'booking'));
    }

    /**
     * Registrazione e conteggio avvengono con il lock per email preso (GET_LOCK): un'altra richiesta per la stessa
     * email non può inserire né contare finché la nostra riga non è scritta e contata, quindi l'intreccio "id più
     * basso ancora non confermato" non può capitare.
     */
    public function test_attempt_is_recorded_and_counted_while_holding_the_per_email_lock(): void
    {
        $pdo = $this->racingConnection();
        $connection = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
        $seen = [];
        $pdo->onEachStatement(function (string $sql) use (&$seen): void {
            if (str_contains($sql, 'login_attempts')) {
                $seen[] = [strtok($sql, ' '), self::$db->value('SELECT IS_USED_LOCK(?)', [self::lockName('t@x.it')])];
            }
        });
        $auth = new AdminAuth(new Database($pdo), Session::forTesting(), $this->mailer, new View(__DIR__ . '/../../../templates'), $this->config(), $this->clock);

        $this->assertNull($auth->attempt('T@x.it', 'sbagliata', '1.2.3.4'));

        $this->assertContains(['INSERT', $connection], $seen);
        $this->assertContains(['SELECT', $connection], $seen);
        foreach ($seen as [$kind, $owner]) {
            $this->assertSame($connection, $owner, "$kind su login_attempts fuori dal lock");
        }
        $this->assertNull(self::$db->value('SELECT IS_USED_LOCK(?)', [self::lockName('t@x.it')]), 'lock rilasciato');
    }

    public function test_attempt_is_blocked_without_recording_when_the_lock_is_busy(): void
    {
        $this->auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
        $other = Database::connect(self::dsn(self::databaseName()), self::env('TEST_DB_USER', 'booking'), self::env('TEST_DB_PASS', 'booking'));
        $this->assertSame(1, (int) $other->value('SELECT GET_LOCK(?, 0)', [self::lockName('t@x.it')]));
        try {
            $auth = new AdminAuth(self::$db, Session::forTesting(), $this->mailer, new View(__DIR__ . '/../../../templates'), $this->config(), $this->clock, 0);
            try {
                $auth->attempt('t@x.it', 'passwordgiusta1', '1.2.3.4');
                $this->fail('atteso TooManyAttempts');
            } catch (TooManyAttempts) {
            }
            $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM login_attempts'));
        } finally {
            $other->value('SELECT RELEASE_LOCK(?)', [self::lockName('t@x.it')]);
        }
        $this->assertNotNull($this->auth->attempt('t@x.it', 'passwordgiusta1', '1.2.3.4'));
    }

    public function test_failures_from_one_address_do_not_lock_out_other_addresses(): void
    {
        $this->auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
        $attacker = $this->makeAuth(Session::forTesting());
        for ($i = 0; $i < 5; $i++) {
            $attacker->attempt('t@x.it', 'sbagliata', '6.6.6.6');
        }
        try {
            $attacker->attempt('t@x.it', 'passwordgiusta1', '6.6.6.6');
            $this->fail('atteso TooManyAttempts per lo stesso indirizzo');
        } catch (TooManyAttempts) {
        }

        $this->assertNotNull($this->auth->attempt('t@x.it', 'passwordgiusta1', '1.1.1.1'));
        // L'accesso riuscito azzera solo i tentativi del proprio indirizzo: l'attaccante resta bloccato.
        $this->assertSame(5, (int) self::$db->value("SELECT COUNT(*) FROM login_attempts WHERE ip = '6.6.6.6'"));
        $this->expectException(TooManyAttempts::class);
        $attacker->attempt('t@x.it', 'passwordgiusta1', '6.6.6.6');
    }

    private function seedFailures(int $count, string $at = '2026-12-15 09:50:00'): void
    {
        for ($i = 0; $i < $count; $i++) {
            self::$db->insert('login_attempts', ['email' => 't@x.it', 'ip' => '10.0.' . intdiv($i, 4) . '.1', 'attempted_at' => $at]);
        }
    }

    public function test_49_failures_spread_over_addresses_still_allow_a_new_address(): void
    {
        $this->auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
        $this->seedFailures(49);
        $this->assertNotNull($this->auth->attempt('t@x.it', 'passwordgiusta1', '1.1.1.1'));
    }

    public function test_50_failures_per_email_block_every_address(): void
    {
        $this->auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
        $this->seedFailures(50);
        try {
            $this->auth->attempt('t@x.it', 'passwordgiusta1', '1.1.1.1');
            $this->fail('atteso TooManyAttempts per il tetto globale');
        } catch (TooManyAttempts) {
        }
        $this->assertSame(50, (int) self::$db->value('SELECT COUNT(*) FROM login_attempts'), 'il tentativo bloccato non resta registrato');
        // Il tetto vale 15 minuti come il blocco per indirizzo.
        $this->clock->set('2026-12-15 10:05:00');
        $this->assertNotNull($this->auth->attempt('t@x.it', 'passwordgiusta1', '1.1.1.1'));
    }

    public function test_purge_removes_attempts_older_than_the_window(): void
    {
        self::$db->insert('login_attempts', ['email' => 'a@x.it', 'ip' => '1.1.1.1', 'attempted_at' => '2026-12-15 09:44:59']);
        self::$db->insert('login_attempts', ['email' => 'a@x.it', 'ip' => '1.1.1.1', 'attempted_at' => '2026-12-15 09:45:00']);
        self::$db->insert('login_attempts', ['email' => 'a@x.it', 'ip' => '1.1.1.1', 'attempted_at' => '2026-12-15 09:45:01']);

        $this->assertSame(2, $this->auth->purgeAttempts($this->clock->now()));

        $this->assertSame(['2026-12-15 09:45:01'], array_column(self::$db->all('SELECT attempted_at FROM login_attempts'), 'attempted_at'));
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

    public function test_reset_request_is_ignored_while_the_previous_link_is_valid(): void
    {
        $this->auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
        $this->auth->startReset('t@x.it');
        preg_match('~token=([0-9a-f]{64})~', $this->mailer->sent[0]['html'], $m);

        foreach (['2026-12-15 10:04:59', '2026-12-15 10:30:00', '2026-12-15 11:00:00'] as $at) {
            $this->clock->set($at);
            $this->auth->startReset('t@x.it');
            $this->assertCount(1, $this->mailer->sent, "nessun nuovo link alle $at");
            $this->assertTrue($this->auth->resetTokenValid($m[1]), "il link inviato resta valido alle $at");
        }

        // Scaduto il link (oltre i 60 minuti) una nuova richiesta ne manda uno nuovo.
        $this->clock->set('2026-12-15 11:00:01');
        $this->assertFalse($this->auth->resetTokenValid($m[1]));
        $this->auth->startReset('t@x.it');
        $this->assertCount(2, $this->mailer->sent);
        preg_match('~token=([0-9a-f]{64})~', $this->mailer->sent[1]['html'], $m2);
        $this->assertTrue($this->auth->resetTokenValid($m2[1]));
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
        $this->assertSame(403, $noCsrf->status);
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

        $denied = $app->handle(new Request('POST', '/admin/logout'));
        $this->assertSame(403, $denied->status);
        $this->assertStringContainsString('Sessione scaduta', $denied->body);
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

    public function test_login_lock_wait_is_short(): void
    {
        $param = (new \ReflectionMethod(AdminAuth::class, '__construct'))->getParameters()[6];
        $this->assertSame('lockSeconds', $param->getName());
        $wait = $param->getDefaultValue();
        $this->assertGreaterThanOrEqual(1, $wait);
        $this->assertLessThanOrEqual(2, $wait, 'su un hosting condiviso un processo PHP non resta fermo 5 secondi');
    }

    public function test_release_lock_failure_does_not_mask_the_lockout(): void
    {
        $this->auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
        for ($i = 0; $i < 5; $i++) {
            $this->auth->attempt('t@x.it', 'sbagliata', '1.2.3.4');
        }
        $pdo = $this->racingConnection();
        $pdo->raceBefore('SELECT RELEASE_LOCK', static function (): void {
            throw new \RuntimeException('connessione persa');
        });
        $auth = new AdminAuth(new Database($pdo), Session::forTesting(), $this->mailer, new View(__DIR__ . '/../../../templates'), $this->config(), $this->clock, 0);
        $log = tempnam(sys_get_temp_dir(), 'log');
        $old = ini_set('error_log', $log);
        try {
            $auth->attempt('t@x.it', 'passwordgiusta1', '1.2.3.4');
            $this->fail('atteso TooManyAttempts');
        } catch (TooManyAttempts) {
            $this->assertStringContainsString('connessione persa', (string) file_get_contents($log));
        } finally {
            ini_set('error_log', (string) $old);
            unlink($log);
        }
    }

    public function test_release_lock_failure_after_a_normal_attempt_is_only_logged(): void
    {
        $this->auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
        $pdo = $this->racingConnection();
        $pdo->raceBefore('SELECT RELEASE_LOCK', static function (): void {
            throw new \RuntimeException('connessione persa');
        });
        $auth = new AdminAuth(new Database($pdo), Session::forTesting(), $this->mailer, new View(__DIR__ . '/../../../templates'), $this->config(), $this->clock, 0);
        $old = ini_set('error_log', '/dev/null');
        try {
            $this->assertNotNull($auth->attempt('t@x.it', 'passwordgiusta1', '1.2.3.4'));
        } finally {
            ini_set('error_log', (string) $old);
        }
    }

    public function test_ipv6_addresses_are_grouped_by_their_64_prefix(): void
    {
        $this->auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
        for ($i = 1; $i <= 5; $i++) {
            $this->auth->attempt('t@x.it', 'sbagliata', "2001:db8:1:2::{$i}");
        }
        $this->assertSame(['2001:db8:1:2::/64'], array_column(self::$db->all('SELECT DISTINCT ip FROM login_attempts'), 'ip'));
        try {
            $this->auth->attempt('t@x.it', 'passwordgiusta1', '2001:db8:1:2:ffff:ffff:ffff:ffff');
            $this->fail('atteso TooManyAttempts: stessa rete /64');
        } catch (TooManyAttempts) {
        }
        $this->assertNotNull($this->auth->attempt('t@x.it', 'passwordgiusta1', '2001:db8:1:3::1'), 'altra /64');
        $this->assertNotNull($this->auth->attempt('t@x.it', 'passwordgiusta1', '1.2.3.4'));
    }

    public function test_ip_key_keeps_ipv4_and_garbage_as_they_are(): void
    {
        $this->assertSame('1.2.3.4', AdminAuth::ipKey('1.2.3.4'));
        $this->assertSame('2001:db8::/64', AdminAuth::ipKey('2001:0db8:0000:0000:abcd::1'));
        $this->assertSame('::ffff:1.2.3.4', AdminAuth::ipKey('::ffff:1.2.3.4'), 'IPv4 mappato: resta per indirizzo');
        $this->assertSame('sconosciuto', AdminAuth::ipKey('sconosciuto'));
    }

    public function test_reset_email_embeds_the_salon_logo(): void
    {
        $data = sys_get_temp_dir() . '/adata_' . bin2hex(random_bytes(5));
        mkdir($data . '/uploads', 0775, true);
        $logo = str_repeat('c', 32) . '.png';
        file_put_contents($data . '/uploads/' . $logo, base64_decode(\Tests\Unit\Support\UploadsTest::PNG));
        try {
            $config = InstallConfig::fromArray([
                'app' => ['base_url' => 'https://salone.example'],
                'branding' => ['salon_name' => 'Salone Rosa', 'logo' => $logo],
                'paths' => ['data' => $data],
            ]);
            $auth = new AdminAuth(self::$db, Session::forTesting(), $this->mailer, new View(__DIR__ . '/../../../templates'), $config, $this->clock);
            $auth->createUser('t@x.it', 'passwordgiusta1', Role::Owner);
            $auth->startReset('t@x.it');
        } finally {
            unlink($data . '/uploads/' . $logo);
            rmdir($data . '/uploads');
            rmdir($data);
        }
        $mail = $this->mailer->sent[0];
        $this->assertSame('logo', $mail['attachments'][0]['cid'] ?? null);
        $this->assertStringContainsString('src="cid:logo"', $mail['html']);
    }
}
