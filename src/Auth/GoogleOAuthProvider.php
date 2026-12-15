<?php

declare(strict_types=1);

namespace App\Auth;

interface GoogleOAuthProvider
{
    public function authorizationUrl(string $state): string;

    /** @throws GoogleAuthError se l'identità non è valida o non verificata */
    public function identityFromCode(string $code): GoogleIdentity;
}
