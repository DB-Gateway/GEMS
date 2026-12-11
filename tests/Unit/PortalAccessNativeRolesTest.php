<?php

namespace Tests\Unit;

use App\Services\PortalAccess;
use Tests\TestCase;

class PortalAccessNativeRolesTest extends TestCase
{
    public function test_dealer_concern_support_roles_only_see_their_native_system(): void
    {
        $access = app(PortalAccess::class);

        $this->assertSame(['dealer-concern'], $access->allowedCards('it_support'));
        $this->assertSame(['dealer-concern'], $access->allowedCards('it_supervisor'));
    }

    public function test_it_division_head_has_a_distinct_canonical_role_with_manager_access(): void
    {
        $access = app(PortalAccess::class);

        $this->assertSame('ITDIVISIONHEAD', $access->canonicalRole('it_division_head'));
        $this->assertSame('ITDIVISIONHEAD', $access->canonicalRole('IT Division Head'));
        $this->assertSame($access->allowedCards('ITMANAGER'), $access->allowedCards('ITDIVISIONHEAD'));
        $this->assertTrue($access->nativeSupportsCard(['source' => 'dealer-concern', 'user_type' => 'ITDIVISIONHEAD'], 'dealer-concern'));
        $this->assertFalse($access->isAdministrator(['source' => 'getms', 'user_type' => 'ITDIVISIONHEAD']));
    }
}
