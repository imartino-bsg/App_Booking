<?php

declare(strict_types=1);

namespace App\Notify;

final class Message
{
    /** @param list<array{name:string,content:string,mime:string}> $attachments */
    public function __construct(
        public readonly Kind $kind,
        public readonly Recipient $to,
        public readonly string $subject,
        public readonly string $html,
        public readonly string $text,
        public readonly array $attachments = [],
    ) {
    }
}
