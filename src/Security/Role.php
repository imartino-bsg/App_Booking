<?php

declare(strict_types=1);

namespace App\Security;

enum Role: string
{
    case Owner = 'owner';
    case Installer = 'installer';

    /** Il ruolo installatore vede tutto ciò che vede il titolare. */
    public function allows(Role $required): bool
    {
        return $this === self::Installer || $this === $required;
    }
}
