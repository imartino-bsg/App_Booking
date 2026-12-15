<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Notify\Mailer;
use Throwable;

final class ArrayMailer implements Mailer
{
    /** @var list<array{to:string,toName:string,subject:string,html:string,text:string,attachments:array}> */
    public array $sent = [];
    private ?Throwable $failure = null;

    public function failWith(?Throwable $e): void
    {
        $this->failure = $e;
    }

    public function send(string $toEmail, string $toName, string $subject, string $html, string $text, array $attachments): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $this->sent[] = [
            'to' => $toEmail,
            'toName' => $toName,
            'subject' => $subject,
            'html' => $html,
            'text' => $text,
            'attachments' => $attachments,
        ];
    }
}
