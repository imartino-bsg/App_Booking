<?php

declare(strict_types=1);

namespace App\Security;

final class Csrf
{
    private const KEY = '_csrf';

    public function __construct(private readonly Session $session)
    {
    }

    public function token(): string
    {
        $t = $this->session->get(self::KEY);
        if (!is_string($t) || $t === '') {
            $t = bin2hex(random_bytes(32));
            $this->session->set(self::KEY, $t);
        }

        return $t;
    }

    public function check(?string $token): bool
    {
        if ($token === null || $token === '') {
            return false;
        }
        $own = $this->session->get(self::KEY);

        return is_string($own) && $own !== '' && hash_equals($own, $token);
    }
}
