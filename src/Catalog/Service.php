<?php

declare(strict_types=1);

namespace App\Catalog;

final class Service
{
    public function __construct(
        public readonly ?int $id,
        public readonly string $category,
        public readonly string $name,
        public readonly int $durationMinutes,
        public readonly ?int $priceFromCents,
        public readonly bool $active,
        public readonly int $sortOrder,
    ) {
    }
}
