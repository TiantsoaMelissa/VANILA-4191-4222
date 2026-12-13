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

    /**
     * Le niveau 3-2 réserve la suppression définitive à l'administrateur :
     * le gestionnaire ne voit même pas la corbeille.
     */
    public function testOnlyAdministratorsSeeAndEmptyTheTrash(): void
    {
        $admin = Permissions::forRole('administrateur');

        $this->assertTrue($admin['view_trash']);
        $this->assertTrue($admin['restore_items']);
        $this->assertTrue($admin['purge_trash']);

        foreach (['gestionnaire', 'utilisateur'] as $role) {
            $permissions = Permissions::forRole($role);

            $this->assertFalse($permissions['view_trash']);
            $this->assertFalse($permissions['restore_items']);
            $this->assertFalse($permissions['purge_trash']);
        }
    }

    public function testOnlyAdministratorsCreateAndDeactivateStaffAccounts(): void
    {
        $admin = Permissions::forRole('administrateur');

        $this->assertTrue($admin['create_users']);
        $this->assertTrue($admin['toggle_users']);

        foreach (['gestionnaire', 'utilisateur'] as $role) {
            $permissions = Permissions::forRole($role);

            $this->assertFalse($permissions['create_users']);
            $this->assertFalse($permissions['toggle_users']);
        }
    }

    /** L'administrateur a tout ce qu'a le gestionnaire, et rien de moins. */
    public function testAdministratorHoldsEveryManagerPermission(): void
    {
        $admin = Permissions::forRole('administrateur');

        foreach (Permissions::forRole('gestionnaire') as $key => $granted) {
            if ($granted) {
                $this->assertTrue($admin[$key], $key);
            }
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
