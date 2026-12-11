<?php

namespace Tests\Unit;

use App\Services\PortalAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PortalAccessCentralRolesTest extends TestCase
{
    #[DataProvider('webRoles')]
    public function test_central_roles_without_assignments_do_not_grant_module_access(string $role, array $expected): void
    {
        $actual = app(PortalAccess::class)->allowedCardsFor(['source' => 'getms', 'user_type' => $role]);

        $this->assertSame([], $actual);
        $this->assertNotContains('gac-mobile', $actual);
        $this->assertNotContains('pdi-mobile', $actual);
    }

    public static function webRoles(): array
    {
        $all = ['pms', 'nvpdi', 'gac', 'it-asset', 'dealer-concern', 'glps'];
        $management = ['gac', 'dealer-concern', 'nvpdi', 'pms'];

        return [
            'admin' => ['ADMIN', $all],
            'department head' => ['DEPT HEAD SYSTEM ADMIN', $all],
            'IT manager' => ['ITMANAGER', $all],
            'IT division head' => ['ITDIVISIONHEAD', $all],
            'GM' => ['GM', [...$management, 'glps']],
            'GRM' => ['GRM', $management],
            'BOM' => ['BOM', $management],
            'PM manager' => ['PM MANAGER', ['pms']],
            'Dial-A' => ['DIAL-A', ['pms', 'dealer-concern']],
            'department support' => ['DEPT SUPPORT', ['dealer-concern']],
            'dealer' => ['DEALER', ['pms', 'dealer-concern', 'glps']],
            'LTO supervisor' => ['LTO SUPERVISOR', ['glps']],
            'LTO staff' => ['LTO STAFF', ['glps']],
            'LTO admin' => ['LTO ADMIN', ['glps']],
            'technician' => ['TECHNICIAN USERS', ['it-asset']],
        ];
    }
}
