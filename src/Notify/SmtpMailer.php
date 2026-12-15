<?php

declare(strict_types=1);

namespace App\Notify;

use App\Config\InstallConfig;
use PHPMailer\PHPMailer\PHPMailer;

final class SmtpMailer implements Mailer
{
    public function __construct(private readonly InstallConfig $config)
    {
    }

    public function send(string $toEmail, string $toName, string $subject, string $html, string $text, array $attachments): void
    {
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
            $m->addStringAttachment($a['content'], $a['name'], PHPMailer::ENCODING_BASE64, $a['mime']);
        }
        $m->send();
    }
}
