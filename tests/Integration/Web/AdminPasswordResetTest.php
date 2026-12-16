<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Security\Role;
use Tests\Support\WebTestCase;

/** Reset della password via HTTP: CSRF, invio dopo la risposta, nessuna differenza tra account esistente o no. */
final class AdminPasswordResetTest extends WebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app()->adminAuth()->createUser('titolare@salone.test', 'password-di-prova-1', Role::Owner);
    }

    public function test_reset_request_sends_the_email_only_after_the_response(): void
    {
        $known = $this->request('POST', '/admin/password-reset', ['_csrf' => $this->csrf(), 'email' => 'titolare@salone.test'], runDeferred: false);
        $this->assertSame(200, $known->status);
        $this->assertSame([], $this->mailer()->sent, 'nessun invio durante la richiesta');
        $this->assertNull(self::$db->value('SELECT reset_token_hash FROM admin_users'), 'nemmeno la ricerca dell\'account');
        $this->assertSame(1, $this->app()->afterResponse()->pending());
        $this->app()->afterResponse()->run();
        $this->assertSame(['titolare@salone.test'], array_column($this->mailer()->sent, 'to'));

        $unknown = $this->request('POST', '/admin/password-reset', ['_csrf' => $this->csrf(), 'email' => 'nessuno@salone.test'], runDeferred: false);
        $this->assertSame(1, $this->app()->afterResponse()->pending(), 'stesso lavoro rimandato per un account inesistente');
        $this->app()->afterResponse()->run();
        $this->assertCount(1, $this->mailer()->sent);
        $this->assertSame($known->status, $unknown->status);
        $this->assertSame(
            str_replace($this->csrf(), '', $known->body),
            str_replace($this->csrf(), '', $unknown->body),
            'stessa pagina in entrambi i casi'
        );
    }

    public function test_failed_email_does_not_change_the_page(): void
    {
        $this->mailer()->failWith(new \RuntimeException('SMTP giù'));
        $r = $this->request('POST', '/admin/password-reset', ['_csrf' => $this->csrf(), 'email' => 'titolare@salone.test']);
        $this->assertSame(200, $r->status);
        $this->assertStringNotContainsString('SMTP', $r->body);
    }

    public function test_sent_page_says_to_retry_after_an_hour_if_the_email_does_not_arrive(): void
    {
        $r = $this->request('POST', '/admin/password-reset', ['_csrf' => $this->csrf(), 'email' => 'titolare@salone.test']);
        $this->assertStringContainsString("Se l'email non arriva, controlla la posta indesiderata; puoi chiedere un nuovo link tra un'ora, quando questo scade.", $r->body);
    }

    public function test_reset_request_needs_csrf(): void
    {
        foreach ([[], ['_csrf' => 'sbagliato'], ['_csrf' => ['x']]] as $token) {
            $r = $this->request('POST', '/admin/password-reset', $token + ['email' => 'titolare@salone.test'], runDeferred: false);
            $this->assertSame(403, $r->status);
            $this->assertStringContainsString('Sessione scaduta. Riprova.', $r->body);
            $this->assertSame(0, $this->app()->afterResponse()->pending());
        }
        $this->assertSame([], $this->mailer()->sent);
        $this->assertNull(self::$db->value('SELECT reset_token_hash FROM admin_users'));
    }

    public function test_new_password_submit_needs_csrf(): void
    {
        $this->request('POST', '/admin/password-reset', ['_csrf' => $this->csrf(), 'email' => 'titolare@salone.test']);
        $this->assertSame(1, preg_match('~token=([0-9a-f]{64})~', $this->mailer()->sent[0]['html'], $m));
        $hash = self::$db->value('SELECT password_hash FROM admin_users');

        $r = $this->request('POST', '/admin/reset', ['_csrf' => 'sbagliato', 'token' => $m[1], 'password' => 'nuovapassword1', 'password2' => 'nuovapassword1']);
        $this->assertSame(403, $r->status);
        $this->assertStringContainsString('Sessione scaduta. Riprova.', $r->body);
        $this->assertSame($hash, self::$db->value('SELECT password_hash FROM admin_users'));
        $this->assertTrue($this->app()->adminAuth()->resetTokenValid($m[1]));

        $ok = $this->request('POST', '/admin/reset', ['_csrf' => $this->csrf(), 'token' => $m[1], 'password' => 'nuovapassword1', 'password2' => 'nuovapassword1']);
        $this->assertSame('/admin/login', $ok->headers['Location']);
        $this->assertNotSame($hash, self::$db->value('SELECT password_hash FROM admin_users'));
    }

    public function test_completed_reset_logs_out_an_open_admin_session(): void
    {
        $this->loginAdmin(Role::Owner);
        $this->assertSame(200, $this->request('GET', '/admin')->status);
        $this->app()->adminAuth()->startReset('owner@salone.test');
        preg_match('~token=([0-9a-f]{64})~', $this->mailer()->sent[0]['html'], $m);
        $this->assertTrue($this->app()->adminAuth()->completeReset($m[1], 'nuovapassword1'));

        $r = $this->request('GET', '/admin');
        $this->assertSame(302, $r->status);
        $this->assertSame('/admin/login', $r->headers['Location']);
    }

    public function test_cron_run_purges_old_login_attempts(): void
    {
        // Ora fissa 15/12 08:00: le righe più vecchie di 15 minuti non servono più a nessun blocco.
        self::$db->insert('login_attempts', ['email' => 'a@x.it', 'ip' => '1.1.1.1', 'attempted_at' => '2026-12-15 07:40:00']);
        self::$db->insert('login_attempts', ['email' => 'a@x.it', 'ip' => '1.1.1.1', 'attempted_at' => '2026-12-15 07:50:00']);

        $this->assertNotNull($this->app()->pseudoCron()->runNow($this->clock()->now()));

        $this->assertSame(['2026-12-15 07:50:00'], array_column(self::$db->all('SELECT attempted_at FROM login_attempts'), 'attempted_at'));
    }
}
