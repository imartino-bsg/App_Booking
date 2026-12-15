<?php

declare(strict_types=1);

namespace App\Catalog;

final class Operator
{
    /** @param array<int> $serviceIds */
    public function __construct(
        public readonly ?int $id,
        public readonly string $name,
        public readonly ?string $photo,
        public readonly bool $active,
        public readonly int $sortOrder,
        public readonly array $serviceIds,
    ) {
    }
}
