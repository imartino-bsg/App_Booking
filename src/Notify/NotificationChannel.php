<?php

declare(strict_types=1);

namespace App\Notify;

/** Canale di invio (oggi solo email; interfaccia per futuri moduli SMS/WhatsApp). */
interface NotificationChannel
{
    public function name(): string;

    public function canSend(Recipient $r): bool;

    public function send(Message $m): void;
}
