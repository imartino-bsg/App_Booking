<?php

declare(strict_types=1);

namespace App\Auth;

final class GoogleOAuth implements GoogleOAuthProvider
{
    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const USERINFO_URL = 'https://openidconnect.googleapis.com/v1/userinfo';

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $redirectUri,
    ) {
    }

    public function authorizationUrl(string $state): string
    {
        return self::AUTH_URL . '?' . http_build_query([
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function identityFromCode(string $code): GoogleIdentity
    {
        $token = $this->http->postForm(self::TOKEN_URL, [
            'code' => $code,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'redirect_uri' => $this->redirectUri,
            'grant_type' => 'authorization_code',
        ]);
        $accessToken = $token['access_token'] ?? null;
        if (!is_string($accessToken) || $accessToken === '') {
            throw new GoogleAuthError('Google non ha restituito un access token');
        }

        $info = $this->http->getJson(self::USERINFO_URL, ['Authorization' => 'Bearer ' . $accessToken]);
        $sub = $info['sub'] ?? null;
        $email = $info['email'] ?? null;
        if (!is_string($sub) || $sub === '' || !is_string($email) || $email === '') {
            throw new GoogleAuthError('Profilo Google incompleto');
        }
        if (($info['email_verified'] ?? false) !== true) {
            throw new GoogleAuthError('Email Google non verificata');
        }
        $name = trim((string) ($info['name'] ?? ''));

        return new GoogleIdentity($sub, $email, $name === '' ? $email : $name, true);
    }
}
