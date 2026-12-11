<?php

namespace Tests\Feature;

use App\Models\User;
use Getms\PortalHandoff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GetmsSsoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        require_once dirname(base_path(), 2).'/bootstrap/portal-handoff.php';
    }

    public function test_verified_ticket_logs_in_the_exact_native_user_once(): void
    {
        $user = User::factory()->create(['status' => 'active', 'must_change_password' => false]);
        $ticket = $this->ticket($user);

        $this->get('/getms-sso/'.$ticket)
            ->assertRedirect(route('dashboard'))
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertAuthenticatedAs($user);

        $this->get('/getms-sso/'.$ticket)->assertForbidden();
    }

    public function test_inactive_native_account_is_rejected(): void
    {
        $user = User::factory()->create(['status' => 'inactive']);

        $this->get('/getms-sso/'.$this->ticket($user))->assertForbidden();

        $this->assertGuest();
    }

    public function test_password_change_invalidates_an_issued_ticket(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $ticket = $this->ticket($user);
        $user->forceFill(['password' => 'changed-native-password'])->save();

        $this->get('/getms-sso/'.$ticket)->assertForbidden();

        $this->assertGuest();
    }

    public function test_ticket_for_another_module_cannot_authenticate(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $ticket = PortalHandoff::issue('pms', $user->id, hash('sha256', $user->getAuthPassword()));

        $this->get('/getms-sso/'.$ticket)->assertForbidden();

        $this->assertGuest();
    }

    public function test_temporary_password_account_must_change_its_native_password(): void
    {
        $user = User::factory()->create(['status' => 'active', 'must_change_password' => true]);

        $this->get('/getms-sso/'.$this->ticket($user))->assertRedirect(route('password.change'));
        $this->assertAuthenticatedAs($user);
        $this->get('/dashboard')->assertRedirect(route('password.change'));
    }

    public function test_portal_launch_can_replace_an_existing_temporary_password_session(): void
    {
        $current = User::factory()->create(['status' => 'active', 'must_change_password' => true]);
        $selected = User::factory()->create(['status' => 'active', 'must_change_password' => false]);

        $this->actingAs($current)->get('/getms-sso/'.$this->ticket($selected))
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($selected);
    }

    public function test_nested_module_launch_keeps_the_current_host_and_portal_return_link(): void
    {
        $user = User::factory()->create(['status' => 'active', 'must_change_password' => false]);
        $baseUrl = 'http://10.0.20.100:8004/modules/GLPS/public';
        $this->withServerVariables([
            'SCRIPT_NAME' => '/modules/GLPS/public/index.php',
            'SCRIPT_FILENAME' => public_path('index.php'),
        ]);

        $this->get($baseUrl.'/getms-sso/'.$this->ticket($user))
            ->assertRedirect($baseUrl.'/dashboard');
        $this->get($baseUrl.'/dashboard')
            ->assertOk()
            ->assertSee('href="http://10.0.20.100:8004/"', false)
            ->assertSeeText('Back to Module');
    }

    private function ticket(User $user): string
    {
        return PortalHandoff::issue('glps', $user->id, hash('sha256', $user->getAuthPassword()));
    }
}
