<?php

declare(strict_types=1);

namespace App\Availability;

use App\Config\Settings;

final class Rules
{
    public function __construct(
        public readonly int $gridMinutes,
        public readonly int $minNoticeMinutes,
        public readonly int $maxWindowDays,
    ) {
    }

    public static function fromSettings(Settings $s): self
    {
        return new self(
            $s->int('grid_minutes'),
            $s->int('min_notice_minutes'),
            $s->int('max_window_days'),
        );
    }
}
