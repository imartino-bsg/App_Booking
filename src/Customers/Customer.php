<?php

declare(strict_types=1);

namespace App\Customers;

use DateTimeImmutable;

final class Customer
{
    public function __construct(
        public readonly ?int $id,
        public readonly string $name,
        public readonly ?string $email,
        public readonly ?string $phone,
        public readonly ?string $googleSub,
        public readonly ?DateTimeImmutable $privacyConsentAt,
    ) {
    }
}
