<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use App\Security\Csrf;
use App\Security\Role;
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

    public function test_session_flash_is_read_once(): void
    {
        $s = Session::forTesting();
        $s->flash('msg', 'ciao');

        $this->assertSame('ciao', $s->flash('msg'));
        $this->assertNull($s->flash('msg'));
    }

    public function test_session_get_set_remove(): void
    {
        $s = Session::forTesting();
        $this->assertSame('d', $s->get('k', 'd'));
        $s->set('k', 5);
        $this->assertSame(5, $s->get('k'));
        $s->remove('k');
        $this->assertNull($s->get('k'));
    }

    public function test_installer_allows_owner_but_not_vice_versa(): void
    {
        $this->assertTrue(Role::Installer->allows(Role::Owner));
        $this->assertTrue(Role::Installer->allows(Role::Installer));
        $this->assertTrue(Role::Owner->allows(Role::Owner));
        $this->assertFalse(Role::Owner->allows(Role::Installer));
    }
}
