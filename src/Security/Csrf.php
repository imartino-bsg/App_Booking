<?php

declare(strict_types=1);

namespace App\Security;

final class Csrf
{
    /** Chiave in sessione: chi fa un accesso la toglie, così il token cambia con la sessione autenticata. */
    public const SESSION_KEY = '_csrf';

    public function __construct(private readonly Session $session)
    {
    }

    public function token(): string
    {
        $t = $this->session->get(self::SESSION_KEY);
        if (!is_string($t) || $t === '') {
            $t = bin2hex(random_bytes(32));
            $this->session->set(self::SESSION_KEY, $t);
        }

        return $t;
    }

    public function check(?string $token): bool
    {
        if ($token === null || $token === '') {
            return false;
        }
        $own = $this->session->get(self::SESSION_KEY);

        return is_string($own) && $own !== '' && hash_equals($own, $token);
    }
}
