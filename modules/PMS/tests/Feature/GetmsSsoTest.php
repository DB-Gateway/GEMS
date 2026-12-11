<?php

namespace Tests\Feature;

use App\Models\User;
use Getms\PortalHandoff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class GetmsSsoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        URL::forceRootUrl('http://localhost');
    }

    public function test_verified_ticket_logs_in_exact_user_once(): void
    {
        require_once dirname(base_path(), 2).'/bootstrap/portal-handoff.php';

        $user = User::factory()->create(['must_change_password' => false]);
        $ticket = PortalHandoff::issue('pms', $user->id, hash('sha256', $user->getAuthPassword()));

        $this->get('/getms-sso/'.$ticket)
            ->assertRedirect(route('dashboard'))
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertAuthenticatedAs($user);
        $this->get('/getms-sso/'.$ticket)->assertForbidden();
    }

    public function test_changed_password_and_inactive_account_are_rejected(): void
    {
        require_once dirname(base_path(), 2).'/bootstrap/portal-handoff.php';

        $user = User::factory()->create();
        $ticket = PortalHandoff::issue('pms', $user->id, hash('sha256', $user->getAuthPassword()));
        $user->forceFill(['password' => 'changed-password'])->save();
        $this->get('/getms-sso/'.$ticket)->assertForbidden();
        $this->assertGuest();

        $user->forceFill(['is_active' => false])->save();
        $ticket = PortalHandoff::issue('pms', $user->id, hash('sha256', $user->getAuthPassword()));
        $this->get('/getms-sso/'.$ticket)->assertForbidden();
        $this->assertGuest();
    }

    public function test_temporary_password_account_goes_to_native_change_screen(): void
    {
        require_once dirname(base_path(), 2).'/bootstrap/portal-handoff.php';

        $user = User::factory()->create(['must_change_password' => true]);
        $ticket = PortalHandoff::issue('pms', $user->id, hash('sha256', $user->getAuthPassword()));

        $this->get('/getms-sso/'.$ticket)->assertRedirect(route('password.change.edit'));
        $this->assertAuthenticatedAs($user);
    }
}
