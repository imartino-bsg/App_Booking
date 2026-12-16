<?php

declare(strict_types=1);

namespace App\Notify;

use App\Config\InstallConfig;
use PHPMailer\PHPMailer\PHPMailer;
use RuntimeException;

/**
 * Invio via SMTP con PHPMailer. Solo in sviluppo (app.env = 'dev') l'host speciale "file" non invia nulla
 * e scrive ogni messaggio in $mailDir come file .eml; in produzione quell'host viene rifiutato.
 */
final class SmtpMailer implements Mailer
{
    public const FILE_HOST = 'file';

    private readonly string $mailDir;

    public function __construct(private readonly InstallConfig $config, ?string $mailDir = null)
    {
        $this->mailDir = $mailDir ?? (string) $config->get('paths.data', dirname(__DIR__, 2) . '/data') . '/mail';
    }

    public function send(string $toEmail, string $toName, string $subject, string $html, string $text, array $attachments): void
    {
        $toFile = $this->config->get('smtp.host') === self::FILE_HOST;
        if ($toFile && !$this->config->isDev()) {
            throw new MailerConfigError('Il server SMTP «file» funziona solo in sviluppo: inserisci il server SMTP del tuo provider di posta.');
        }
        $m = new PHPMailer(true); // lancia eccezioni
        $m->CharSet = PHPMailer::CHARSET_UTF8;
        $m->isSMTP();
        $m->Host = (string) $this->config->get('smtp.host', '');
        $m->Port = (int) $this->config->get('smtp.port', 587);
        $user = (string) $this->config->get('smtp.user', '');
        $m->SMTPAuth = $user !== '';
        $m->Username = $user;
        $m->Password = (string) $this->config->get('smtp.pass', '');
        $secure = (string) $this->config->get('smtp.secure', '');
        $m->SMTPSecure = match ($secure) {
            'ssl' => PHPMailer::ENCRYPTION_SMTPS,
            'tls' => PHPMailer::ENCRYPTION_STARTTLS,
            default => '',
        };
        $m->SMTPAutoTLS = $secure !== '';
        $m->Timeout = 10;
        $m->setFrom(
            (string) $this->config->get('smtp.from_email', ''),
            (string) $this->config->get('smtp.from_name', '')
        );
        $m->addAddress($toEmail, $toName);
        $m->isHTML(true);
        $m->Subject = $subject;
        $m->Body = $html;
        $m->AltBody = $text;
        foreach ($attachments as $a) {
            if (isset($a['cid'])) {
                $m->addStringEmbeddedImage($a['content'], $a['cid'], $a['name'], PHPMailer::ENCODING_BASE64, $a['mime']);
            } else {
                $m->addStringAttachment($a['content'], $a['name'], PHPMailer::ENCODING_BASE64, $a['mime']);
            }
        }
        if ($toFile) {
            $m->preSend(); // compone il messaggio completo (intestazioni To/Subject comprese) senza inviarlo
            $this->writeEml($m->getSentMIMEMessage());

            return;
        }
        $m->send();
    }

    private function writeEml(string $mime): void
    {
        if (!is_dir($this->mailDir) && !@mkdir($this->mailDir, 0775, true) && !is_dir($this->mailDir)) {
            throw new RuntimeException("Cartella delle email non creabile: {$this->mailDir}");
        }
        $path = $this->mailDir . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.eml';
        if (@file_put_contents($path, $mime) === false) {
            throw new RuntimeException("Impossibile salvare {$path}");
        }
    }
}
