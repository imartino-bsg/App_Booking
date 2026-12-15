<?php

declare(strict_types=1);

namespace App\Notify;

final class EmailChannel implements NotificationChannel
{
    public function __construct(private readonly Mailer $mailer)
    {
    }

    public function name(): string
    {
        return 'email';
    }

    public function canSend(Recipient $r): bool
    {
        return $r->email !== null && $r->email !== '';
    }

    public function send(Message $m): void
    {
        $this->mailer->send((string) $m->to->email, $m->to->name, $m->subject, $m->html, $m->text, $m->attachments);
    }
}
