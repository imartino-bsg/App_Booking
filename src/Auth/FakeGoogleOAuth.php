<?php

declare(strict_types=1);

namespace App\Auth;

/** Solo sviluppo/test: nessuna chiamata di rete, il "codice" porta email e nome scelti nel modulo finto. */
final class FakeGoogleOAuth implements GoogleOAuthProvider
{
    public function __construct(private readonly string $redirectUri)
    {
    }

    public function authorizationUrl(string $state): string
    {
        return $this->redirectUri . '?' . http_build_query(['fake' => '1', 'state' => $state], '', '&', PHP_QUERY_RFC3986);
    }

    public static function code(string $email, string $name): string
    {
        return base64_encode(json_encode(['email' => $email, 'name' => $name], JSON_THROW_ON_ERROR));
    }

    public function identityFromCode(string $code): GoogleIdentity
    {
        $data = json_decode((string) base64_decode($code, true), true);
        $email = is_array($data) && is_string($data['email'] ?? null) ? trim($data['email']) : '';
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new GoogleAuthError('Email finta non valida');
        }
        if (!is_string($data['name'] ?? '')) {
            throw new GoogleAuthError('Nome finto non valido');
        }
        $name = trim($data['name'] ?? '');

        return new GoogleIdentity('fake-' . sha1(strtolower($email)), $email, $name === '' ? $email : $name, true);
    }
}
