<?php

declare(strict_types=1);

namespace Tests\Unit\Notify;

use App\Config\InstallConfig;
use App\Notify\SmtpMailer;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SmtpMailerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mail_' . bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    private function mailer(string $env): SmtpMailer
    {
        return new SmtpMailer(InstallConfig::fromArray([
            'app' => ['env' => $env],
            'smtp' => ['host' => 'file', 'port' => 25, 'from_email' => 'salone@example.test', 'from_name' => 'Salone Giulia'],
        ]), $this->dir);
    }

    public function test_file_mode_in_dev_writes_each_message_as_eml(): void
    {
        $mailer = $this->mailer('dev');
        $mailer->send('anna@example.test', 'Anna', 'Prenotazione confermata – Salone Giulia', '<p>Ciao</p>', 'Ciao', [
            ['name' => 'appuntamento.ics', 'content' => "BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n", 'mime' => 'text/calendar'],
        ]);
        $mailer->send('marco@example.test', 'Marco', 'Seconda', '<p>Due</p>', 'Due', []);

        $files = glob($this->dir . '/*.eml') ?: [];
        $this->assertCount(2, $files);
        foreach ($files as $f) {
            $this->assertMatchesRegularExpression('/^\d{8}-\d{6}-[0-9a-f]+\.eml$/', basename($f));
        }
        $all = implode("\n", array_map('file_get_contents', $files));
        $this->assertStringContainsString('To: Anna <anna@example.test>', $all);
        preg_match_all('/^Subject: (.*)$/m', $all, $subjects);
        $decoded = array_map(static fn (string $s) => mb_decode_mimeheader(trim($s)), $subjects[1]);
        sort($decoded);
        $this->assertSame(['Prenotazione confermata – Salone Giulia', 'Seconda'], $decoded);
        $this->assertStringContainsString('appuntamento.ics', $all);
    }

    public function test_attachment_with_cid_is_embedded_inline(): void
    {
        $png = base64_decode(\Tests\Unit\Support\UploadsTest::PNG);
        $this->mailer('dev')->send('anna@example.test', 'Anna', 'Oggetto', '<p><img src="cid:logo" alt=""></p>', 'x', [
            ['name' => 'logo.png', 'content' => $png, 'mime' => 'image/png', 'cid' => 'logo'],
            ['name' => 'appuntamento.ics', 'content' => "BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n", 'mime' => 'text/calendar; charset=utf-8; method=PUBLISH'],
        ]);
        $raw = (string) file_get_contents((glob($this->dir . '/*.eml') ?: [''])[0]);
        $this->assertStringContainsString('multipart/related', $raw);
        $this->assertMatchesRegularExpression('/^Content-ID: <logo>/mi', $raw);
        $this->assertMatchesRegularExpression('/^Content-Disposition: inline; filename=logo\.png/mi', $raw);
        $this->assertMatchesRegularExpression('/^Content-Disposition: attachment; filename=appuntamento\.ics/mi', $raw);
    }

    public function test_file_mode_is_refused_outside_dev(): void
    {
        $this->expectException(\App\Notify\MailerConfigError::class);
        $this->expectExceptionMessage('Il server SMTP «file» funziona solo in sviluppo: inserisci il server SMTP del tuo provider di posta.');
        try {
            $this->mailer('prod')->send('anna@example.test', 'Anna', 'Oggetto', '<p>x</p>', 'x', []);
        } finally {
            $this->assertDirectoryDoesNotExist($this->dir);
        }
    }
}
