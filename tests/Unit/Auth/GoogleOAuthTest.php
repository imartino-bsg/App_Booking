<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Auth\GoogleAuthError;
use App\Auth\GoogleOAuth;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeHttpClient;

final class GoogleOAuthTest extends TestCase
{
    private FakeHttpClient $http;
    private GoogleOAuth $g;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->g = new GoogleOAuth($this->http, 'cid', 'secret', 'https://salone.test/auth/google/callback');
    }

    public function test_authorization_url_parameters(): void
    {
        $url = $this->g->authorizationUrl('st4te');
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('cid', $q['client_id']);
        $this->assertSame('code', $q['response_type']);
        $this->assertSame('openid email profile', $q['scope']);
        $this->assertSame('st4te', $q['state']);
        $this->assertSame('select_account', $q['prompt']);
        $this->assertSame('https://salone.test/auth/google/callback', $q['redirect_uri']);
    }

    public function test_identity_from_code_exchanges_and_reads_userinfo(): void
    {
        $this->http->queue(['access_token' => 'AT'], ['sub' => 'g-1', 'email' => 'a@b.it', 'name' => 'Anna', 'email_verified' => true]);
        $id = $this->g->identityFromCode('CODE');
        $this->assertSame('g-1', $id->sub);
        $this->assertSame('a@b.it', $id->email);
        $this->assertSame('Anna', $id->name);
        $this->assertTrue($id->emailVerified);
        $this->assertSame('https://oauth2.googleapis.com/token', $this->http->requests[0]['url']);
        $this->assertSame([
            'code' => 'CODE', 'client_id' => 'cid', 'client_secret' => 'secret',
            'redirect_uri' => 'https://salone.test/auth/google/callback', 'grant_type' => 'authorization_code',
        ], $this->http->requests[0]['fields']);
        $this->assertSame('https://openidconnect.googleapis.com/v1/userinfo', $this->http->requests[1]['url']);
        $this->assertSame('Bearer AT', $this->http->requests[1]['headers']['Authorization']);
    }

    public function test_unverified_email_rejected(): void
    {
        $this->http->queue(['access_token' => 'AT'], ['sub' => 'g-1', 'email' => 'a@b.it', 'name' => 'Anna', 'email_verified' => false]);
        $this->expectException(GoogleAuthError::class);
        $this->g->identityFromCode('CODE');
    }

    public function test_missing_access_token_rejected(): void
    {
        $this->http->queue(['error' => 'invalid_grant']);
        $this->expectException(GoogleAuthError::class);
        $this->g->identityFromCode('CODE');
    }

    public function test_userinfo_without_sub_or_email_rejected(): void
    {
        $this->http->queue(['access_token' => 'AT'], ['email_verified' => true]);
        $this->expectException(GoogleAuthError::class);
        $this->g->identityFromCode('CODE');
    }
}
