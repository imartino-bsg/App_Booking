<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use App\Security\Role;
use PHPUnit\Framework\TestCase;

final class RoleTest extends TestCase
{
    public function test_installer_allows_owner_but_not_vice_versa(): void
    {
        $this->assertTrue(Role::Installer->allows(Role::Owner));
        $this->assertTrue(Role::Installer->allows(Role::Installer));
        $this->assertTrue(Role::Owner->allows(Role::Owner));
        $this->assertFalse(Role::Owner->allows(Role::Installer));
    }
}
