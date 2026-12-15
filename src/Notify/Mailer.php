<?php

declare(strict_types=1);

namespace App\Notify;

interface Mailer
{
    /** @param list<array{name:string,content:string,mime:string}> $attachments */
    public function send(string $toEmail, string $toName, string $subject, string $html, string $text, array $attachments): void;
}
