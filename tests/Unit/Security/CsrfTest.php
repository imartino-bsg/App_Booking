<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use App\Security\Csrf;
use App\Security\Session;
use PHPUnit\Framework\TestCase;

final class CsrfTest extends TestCase
{
    public function test_csrf_accepts_own_token_only(): void
    {
        $csrf = new Csrf(Session::forTesting());
        $token = $csrf->token();

        $this->assertTrue($csrf->check($token));
        $this->assertFalse($csrf->check('x'));
        $this->assertFalse($csrf->check(null));
        $this->assertFalse($csrf->check(''));
    }

    public function test_token_is_stable_within_a_session_and_differs_between_sessions(): void
    {
        $a = new Csrf(Session::forTesting());
        $b = new Csrf(Session::forTesting());

        $this->assertSame($a->token(), $a->token());
        $this->assertNotSame($a->token(), $b->token());
        $this->assertFalse($b->check($a->token()));
    }
}
