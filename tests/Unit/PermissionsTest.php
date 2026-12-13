<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\Permissions;
use PHPUnit\Framework\TestCase;

class PermissionsTest extends TestCase
{
    public function testOnlyAdministratorsReadTheAuditLog(): void
    {
        $this->assertTrue(Permissions::forRole('administrateur')['view_audit_log']);
        $this->assertFalse(Permissions::forRole('gestionnaire')['view_audit_log']);
        $this->assertFalse(Permissions::forRole('utilisateur')['view_audit_log']);
    }

    public function testOnlyAdministratorsManageUsers(): void
    {
        $this->assertTrue(Permissions::forRole('ADMINISTRATEUR')['manage_users']);
        $this->assertFalse(Permissions::forRole('GESTIONNAIRE')['manage_users']);
    }

    public function testUnknownOrMissingRoleGetsNothing(): void
    {
        foreach ([Permissions::forRole(null), Permissions::forRole('pirate')] as $permissions) {
            $this->assertNotContains(true, $permissions);
        }
    }

    public function testManagerKeepsTheHistoricalPermissionSet(): void
    {
        $permissions = Permissions::forRole('gestionnaire');

        $this->assertTrue($permissions['manage_clients']);
        $this->assertTrue($permissions['delete_clients']);
        $this->assertTrue($permissions['manage_products']);
        $this->assertTrue($permissions['manage_categories']);
        $this->assertTrue($permissions['manage_orders']);
        $this->assertTrue($permissions['view_dashboard']);
    }
}
