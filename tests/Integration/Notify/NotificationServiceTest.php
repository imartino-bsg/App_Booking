<?php

declare(strict_types=1);

namespace Tests\Integration\Notify;

use App\Config\InstallConfig;
use App\Config\Settings;
use App\Notify\EmailChannel;
use App\Notify\IcsGenerator;
use App\Notify\Kind;
use App\Notify\MessageFactory;
use App\Notify\NotificationChannel;
use App\Notify\NotificationLog;
use App\Notify\NotificationService;
use App\Notify\Recipient;
use App\Notify\Message;
use App\View;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Tests\Support\AppointmentFactory;
use Tests\Support\ArrayMailer;
use Tests\Support\DbTestCase;
use Tests\Support\FixedClock;

final class NotificationServiceTest extends DbTestCase
{
    private ArrayMailer $mailer;
    private NotificationService $svc;
    private Settings $settings;
    private string $cfgPath;
    private string|false $oldErrorLog = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->oldErrorLog = ini_set('error_log', '/dev/null'); // i canali che non possono inviare finiscono nel registro
        $this->cfgPath = sys_get_temp_dir() . '/ncfg_' . bin2hex(random_bytes(5)) . '.php';
        InstallConfig::write($this->cfgPath, [
            'app' => ['base_url' => 'https://salonegiulia.it', 'timezone' => 'Europe/Rome'],
            'branding' => ['salon_name' => 'Salone Giulia', 'color_primary' => '#aa0000'],
            'smtp' => ['from_email' => 'noreply@salonegiulia.it', 'from_name' => 'Salone Giulia'],
        ]);
        $config = InstallConfig::load($this->cfgPath);
        $this->settings = new Settings(self::$db);
        $this->settings->set('salon_address', 'Via Roma 1, Milano');
        $this->settings->set('salon_phone', '02 1234567');
        $this->mailer = new ArrayMailer();
        $this->svc = $this->service($config, [new EmailChannel($this->mailer)]);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->oldErrorLog);
        @unlink($this->cfgPath);
    }

    private function service(InstallConfig $config, array $channels): NotificationService
    {
        $view = new View(__DIR__ . '/../../../templates');
        $factory = new MessageFactory($view, $config, $this->settings, new IcsGenerator(), new FixedClock('2026-12-15 18:00'));
        return new NotificationService($channels, $factory, new NotificationLog(self::$db, new FixedClock('2026-12-15 18:07:09'), 'smtp-utente', 'P4ss!segreta'));
    }

    public function test_confirmation_mail_to_customer_with_ics(): void
    {
        $this->svc->notify(Kind::BookingConfirmed, AppointmentFactory::make());
        $this->assertCount(1, $this->mailer->sent);
        $m = $this->mailer->sent[0];
        $this->assertSame('anna@example.com', $m['to']);
        $this->assertSame('Prenotazione confermata – Salone Giulia', $m['subject']);
        $this->assertSame('appuntamento.ics', $m['attachments'][0]['name']);
        $this->assertSame('text/calendar; charset=utf-8; method=PUBLISH', $m['attachments'][0]['mime']);
        foreach ([$m['html'], $m['text']] as $body) {
            $this->assertStringContainsString('mercoledì 16 dicembre 2026', $body);
            $this->assertStringContainsString('10:00', $body);
            $this->assertStringContainsString('Taglio', $body);
            $this->assertStringContainsString('Via Roma 1, Milano', $body);
            $this->assertStringContainsString('02 1234567', $body);
            $this->assertStringContainsString('https://salonegiulia.it/account', $body);
        }
        $this->assertStringContainsString('#aa0000', $m['html']);
        $this->assertStringNotContainsString('<', $m['text']);
        $this->assertSame('sent', self::$db->value('SELECT status FROM notification_log'));
    }

    public function test_salon_logo_is_embedded_inline_when_configured(): void
    {
        $data = sys_get_temp_dir() . '/ndata_' . bin2hex(random_bytes(5));
        mkdir($data . '/uploads', 0775, true);
        $logo = str_repeat('a', 32) . '.png';
        file_put_contents($data . '/uploads/' . $logo, base64_decode(\Tests\Unit\Support\UploadsTest::PNG));
        try {
            $config = InstallConfig::fromArray([
                'app' => ['base_url' => 'https://salonegiulia.it', 'timezone' => 'Europe/Rome'],
                'branding' => ['salon_name' => 'Salone Giulia', 'logo' => $logo],
                'paths' => ['data' => $data],
            ]);
            $this->service($config, [new EmailChannel($this->mailer)])->notify(Kind::BookingConfirmed, AppointmentFactory::make());
        } finally {
            unlink($data . '/uploads/' . $logo);
            rmdir($data . '/uploads');
            rmdir($data);
        }
        $m = $this->mailer->sent[0];
        $inline = array_values(array_filter($m['attachments'], static fn (array $a): bool => isset($a['cid'])));
        $this->assertCount(1, $inline);
        $this->assertSame('logo', $inline[0]['cid']);
        $this->assertSame('image/png', $inline[0]['mime']);
        $this->assertSame(base64_decode(\Tests\Unit\Support\UploadsTest::PNG), $inline[0]['content']);
        $this->assertStringContainsString('<img src="cid:logo" alt="Salone Giulia"', $m['html']);
        $this->assertSame('appuntamento.ics', $m['attachments'][0]['name'], 'il calendario resta un allegato normale');
    }

    public function test_no_inline_logo_without_logo_or_with_a_missing_file(): void
    {
        $this->svc->notify(Kind::BookingConfirmed, AppointmentFactory::make());
        $config = InstallConfig::fromArray([
            'app' => ['base_url' => 'https://salonegiulia.it', 'timezone' => 'Europe/Rome'],
            'branding' => ['salon_name' => 'Salone Giulia', 'logo' => str_repeat('b', 32) . '.png'],
            'paths' => ['data' => sys_get_temp_dir() . '/non-esiste-' . bin2hex(random_bytes(4))],
        ]);
        $this->service($config, [new EmailChannel($this->mailer)])->notify(Kind::BookingConfirmed, AppointmentFactory::make());
        foreach ($this->mailer->sent as $m) {
            $this->assertSame([], array_filter($m['attachments'], static fn (array $a): bool => isset($a['cid'])));
            $this->assertStringNotContainsString('cid:', $m['html']);
        }
    }

    public function test_html_is_escaped(): void
    {
        $a = AppointmentFactory::make();
        $this->settings->set('salon_address', '<script>alert(1)</script>');
        $this->svc->notify(Kind::BookingConfirmed, $a);
        $this->assertStringNotContainsString('<script>', $this->mailer->sent[0]['html']);
    }

    public function test_no_customer_mail_when_send_emails_false_or_no_email(): void
    {
        foreach ([Kind::BookingConfirmed, Kind::ChangedBySalon, Kind::CancelledBySalon] as $kind) {
            $this->svc->notify($kind, AppointmentFactory::make(sendEmails: false));
            $this->svc->notify($kind, AppointmentFactory::make(email: null));
            $this->svc->notify($kind, AppointmentFactory::make(email: ''));
        }
        $this->assertSame([], $this->mailer->sent);
    }

    public function test_salon_receives_new_booking_and_cancellation_mail(): void
    {
        $this->settings->set('salon_email', 'titolare@salonegiulia.it');
        $this->svc->notify(Kind::SalonNewBooking, AppointmentFactory::make());
        $this->svc->notify(Kind::SalonCancellation, AppointmentFactory::make());
        $this->assertCount(2, $this->mailer->sent);
        $this->assertSame('titolare@salonegiulia.it', $this->mailer->sent[0]['to']);
        $this->assertSame('Nuova prenotazione online: Anna Rossi 16/12 10:00', $this->mailer->sent[0]['subject']);
        $this->assertSame('Disdetta online: Anna Rossi 16/12 10:00', $this->mailer->sent[1]['subject']);
    }

    public function test_salon_mail_falls_back_to_smtp_from_email_and_ignores_send_emails(): void
    {
        $this->svc->notify(Kind::SalonNewBooking, AppointmentFactory::make(sendEmails: false, email: null));
        $this->assertSame('noreply@salonegiulia.it', $this->mailer->sent[0]['to']);
    }

    public function test_customer_kinds_subjects(): void
    {
        $a = AppointmentFactory::make(); // 16/12, "oggi" nel test e' 15/12 18:00 => domani
        $expected = [
            [Kind::Reminder, 'Promemoria: domani da Salone Giulia'],
            [Kind::CancelledByCustomer, 'Prenotazione disdetta – Salone Giulia'],
            [Kind::ChangedBySalon, 'Il tuo appuntamento è cambiato – Salone Giulia'],
            [Kind::CancelledBySalon, 'Appuntamento annullato – Salone Giulia'],
        ];
        foreach ($expected as [$kind, $subject]) {
            $this->mailer->sent = [];
            $this->svc->notify($kind, $a);
            $this->assertSame($subject, $this->mailer->sent[0]['subject']);
        }
    }

    public function test_reminder_subject_when_not_tomorrow(): void
    {
        $this->svc->notify(Kind::Reminder, AppointmentFactory::make(start: '2026-12-18 10:00', end: '2026-12-18 11:00'));
        $this->assertSame('Promemoria appuntamento – Salone Giulia', $this->mailer->sent[0]['subject']);
    }

    public function test_reminder_is_sent_once(): void
    {
        $a = AppointmentFactory::make();
        $this->svc->notify(Kind::Reminder, $a);
        $this->svc->notify(Kind::Reminder, $a);
        $this->assertCount(1, $this->mailer->sent);
    }

    public function test_changed_by_salon_is_repeatable(): void
    {
        $a = AppointmentFactory::make();
        $this->svc->notify(Kind::ChangedBySalon, $a);
        $this->svc->notify(Kind::ChangedBySalon, $a);
        $this->assertCount(2, $this->mailer->sent);
        $this->assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM notification_log WHERE status = 'sent'"));
    }

    public function test_mailer_failure_is_logged_not_thrown(): void
    {
        $this->mailer->failWith(new RuntimeException('SMTP down'));
        $this->svc->notify(Kind::BookingConfirmed, AppointmentFactory::make());
        $this->assertSame('failed', self::$db->value('SELECT status FROM notification_log'));
        $this->assertSame('SMTP down', self::$db->value('SELECT error FROM notification_log'));
    }

    public function test_failed_does_not_block_retry_and_repeated_failure_does_not_throw(): void
    {
        $a = AppointmentFactory::make();
        $this->mailer->failWith(new RuntimeException('SMTP down'));
        $this->svc->notify(Kind::BookingConfirmed, $a);
        $this->svc->notify(Kind::BookingConfirmed, $a);
        $this->assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM notification_log WHERE status = 'failed'"));
        $this->mailer->failWith(null);
        $this->svc->notify(Kind::BookingConfirmed, $a);
        $this->assertCount(1, $this->mailer->sent);
        $this->svc->notify(Kind::BookingConfirmed, $a);
        $this->assertCount(1, $this->mailer->sent);
    }

    public function test_channel_that_cannot_send_is_skipped_and_one_failing_channel_does_not_stop_others(): void
    {
        $bad = new class implements NotificationChannel {
            public function name(): string { return 'bad'; }
            public function canSend(Recipient $r): bool { return true; }
            public function send(Message $m): void { throw new RuntimeException('boom'); }
        };
        $never = new class implements NotificationChannel {
            public function name(): string { return 'never'; }
            public function canSend(Recipient $r): bool { return false; }
            public function send(Message $m): void { throw new RuntimeException('no'); }
        };
        $svc = $this->service(InstallConfig::load($this->cfgPath), [$bad, $never, new EmailChannel($this->mailer)]);
        $svc->notify(Kind::BookingConfirmed, AppointmentFactory::make());
        $this->assertCount(1, $this->mailer->sent);
        $this->assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM notification_log WHERE channel = 'bad' AND status = 'failed'"));
        $this->assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM notification_log WHERE channel = 'never'"));
    }

    public function test_log_time_comes_from_the_injected_clock(): void
    {
        $this->svc->notify(Kind::BookingConfirmed, AppointmentFactory::make());
        $this->assertSame('2026-12-15 18:07:09', self::$db->value('SELECT created_at FROM notification_log'));
    }

    public function test_saved_smtp_error_is_one_line_short_and_without_credentials(): void
    {
        $this->mailer->failWith(new RuntimeException(
            "SMTP Error: Could not authenticate.\r\nSMTP server error: 535 user smtp-utente pass P4ss!segreta rejected\n" . str_repeat('x', 400)
        ));
        $this->svc->notify(Kind::BookingConfirmed, AppointmentFactory::make());
        $error = (string) self::$db->value('SELECT error FROM notification_log');

        $this->assertStringStartsWith('SMTP Error: Could not authenticate. SMTP server error: 535 user *** pass *** rejected x', $error);
        $this->assertStringNotContainsString("\n", $error);
        $this->assertStringNotContainsString("\r", $error);
        $this->assertLessThanOrEqual(255, mb_strlen($error));
        $this->assertStringNotContainsString('smtp-utente', $error);
        $this->assertStringNotContainsString('P4ss!segreta', $error);
    }

    /** Il dialogo SMTP riportato da PHPMailer contiene le credenziali codificate (AUTH LOGIN e AUTH PLAIN). */
    public function test_encoded_credentials_are_masked_too(): void
    {
        $user = 'smtp-utente';
        $pass = 'P4ss!segreta';
        $forms = [
            base64_encode($user), base64_encode($pass), base64_encode("\0" . $user . "\0" . $pass),
            rawurlencode($pass), urlencode($pass), rawurlencode($user . ':' . $pass),
        ];
        $this->mailer->failWith(new RuntimeException('CLIENT -> SERVER: ' . implode(' | ', $forms)));
        $this->svc->notify(Kind::BookingConfirmed, AppointmentFactory::make());
        $error = (string) self::$db->value('SELECT error FROM notification_log');

        foreach ($forms as $form) {
            $this->assertStringNotContainsString($form, $error);
        }
        $this->assertStringNotContainsString('P4ss', $error);
        $this->assertStringStartsWith('CLIENT -> SERVER: ***', $error);
    }

    public function test_channel_that_cannot_send_is_reported_in_the_error_log(): void
    {
        $never = new class implements NotificationChannel {
            public function name(): string { return 'never'; }
            public function canSend(Recipient $r): bool { return false; }
            public function send(Message $m): void { throw new RuntimeException('no'); }
        };
        $log = sys_get_temp_dir() . '/nlog_' . bin2hex(random_bytes(5)) . '.log';
        ini_set('error_log', $log);
        try {
            $this->service(InstallConfig::load($this->cfgPath), [$never])->notify(Kind::BookingConfirmed, AppointmentFactory::make(id: 42));
            $written = (string) @file_get_contents($log);
        } finally {
            ini_set('error_log', '/dev/null');
            @unlink($log);
        }
        $this->assertStringContainsString('booking_confirmed', $written);
        $this->assertStringContainsString('appuntamento 42', $written);
        $this->assertStringContainsString('never', $written);
    }

    /** Un errore del registro delle notifiche (es. migrazione non applicata) non blocca nulla ma finisce nel log. */
    public function test_failure_inside_delivery_is_written_to_the_error_log(): void
    {
        $log = sys_get_temp_dir() . '/nlog_' . bin2hex(random_bytes(5)) . '.log';
        ini_set('error_log', $log);
        self::$db->exec('RENAME TABLE notification_log TO notification_log_spostata');
        try {
            $this->svc->notify(Kind::BookingConfirmed, AppointmentFactory::make(id: 42));
            $written = (string) @file_get_contents($log);
        } finally {
            self::$db->exec('RENAME TABLE notification_log_spostata TO notification_log');
            ini_set('error_log', '/dev/null');
            @unlink($log);
        }
        $this->assertStringContainsString('booking_confirmed', $written);
        $this->assertStringContainsString('appuntamento 42', $written);
        $this->assertStringContainsString('PDOException', $written);
        $this->assertStringContainsString('notification_log', $written);
        $this->assertStringNotContainsString('#0 ', $written, 'niente stack trace');
        $this->assertSame(1, substr_count(trim($written), "\n") + 1, 'una sola riga');
    }

    public function test_pending_row_exists_while_sending_and_is_replaced_by_the_outcome(): void
    {
        $seen = null;
        $probe = new class (self::$db, $seen) implements NotificationChannel {
            public function __construct(private \App\Db\Database $db, public ?array &$seen)
            {
            }
            public function name(): string { return 'email'; }
            public function canSend(Recipient $r): bool { return true; }
            public function send(Message $m): void
            {
                $this->seen = array_column($this->db->all('SELECT status FROM notification_log'), 'status');
            }
        };
        $this->service(InstallConfig::load($this->cfgPath), [$probe])->notify(Kind::BookingConfirmed, AppointmentFactory::make());

        $this->assertSame(['pending'], $seen, 'traccia visibile durante l\'invio');
        $this->assertSame(['sent'], array_column(self::$db->all('SELECT status FROM notification_log'), 'status'));
    }

    public function test_pending_row_is_removed_after_a_failure(): void
    {
        $this->mailer->failWith(new RuntimeException('SMTP down'));
        $this->svc->notify(Kind::BookingConfirmed, AppointmentFactory::make());
        $this->assertSame(['failed'], array_column(self::$db->all('SELECT status FROM notification_log'), 'status'));
    }

    /** Invio interrotto (processo ucciso): la riga pending recente blocca un doppione, una vecchia di 15 minuti no. */
    public function test_reminder_with_recent_pending_is_skipped_and_with_stale_pending_is_retried(): void
    {
        $a = AppointmentFactory::make();
        $pending = fn (string $at) => self::$db->exec(
            "INSERT INTO notification_log (appointment_id, kind, channel, ref, status, created_at) VALUES (?, 'reminder', 'email', ?, 'pending', ?)",
            [$a->id, $a->start->format('Y-m-d H:i'), $at]
        );

        $pending('2026-12-15 17:55:00'); // 12 minuti prima dell'orologio (18:07:09)
        $this->svc->notify(Kind::Reminder, $a);
        $this->assertSame([], $this->mailer->sent);

        self::$db->exec("UPDATE notification_log SET created_at = '2026-12-15 17:50:00'"); // ormai 17 minuti
        $this->svc->notify(Kind::Reminder, $a);
        $this->assertCount(1, $this->mailer->sent);
        $this->assertSame(['sent'], array_column(self::$db->all('SELECT status FROM notification_log'), 'status'));
    }
}
