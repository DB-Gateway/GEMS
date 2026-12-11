<?php

namespace Tests\Feature;

use App\Models\User;
use Getms\SystemHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ModuleNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_login_and_logout_urls_return_to_portal_and_keep_current_session(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user)->withSession(['module-state' => 'preserved']);

        foreach (['/login', '/logout'] as $path) {
            $this->get($path)->assertRedirect(SystemHub::url(request()))->assertSessionHas('module-state', 'preserved');
            $this->post($path, [])->assertRedirect(SystemHub::url(request()))->assertSessionHas('module-state', 'preserved');
            $this->assertAuthenticatedAs($user);
        }
    }

    public function test_stale_legacy_auth_forms_only_navigate_without_changing_authentication(): void
    {
        $this->app->instance('env', 'local');
        $user = User::factory()->create(['must_change_password' => true]);
        $this->actingAs($user)->withSession(['_token' => 'current-session-token']);

        foreach (['/login', '/logout'] as $path) {
            $this->post($path, ['_token' => 'stale-token'])
                ->assertRedirect(SystemHub::url(request()))
                ->assertSessionHas('_token', 'current-session-token');
            $this->assertAuthenticatedAs($user);
        }
        $this->get('/dashboard')->assertRedirect(route('password.change.edit'));
    }

    public function test_native_credentials_cannot_create_a_module_session(): void
    {
        $user = User::factory()->create(['password' => 'KnownPassword!']);
        $this->get('/')->assertRedirect(SystemHub::url(request()));
        $this->get('/login')->assertRedirect(SystemHub::url(request()));
        $this->post('/login', ['username' => $user->username, 'password' => 'KnownPassword!'])
            ->assertRedirect(SystemHub::url(request()));
        $this->post('/login', [])->assertRedirect(SystemHub::url(request()));
        $this->assertGuest();
    }

    public function test_dashboard_navigation_returns_to_module_without_logout_forms(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))->get('/dashboard')
            ->assertOk()->assertSeeText('Back to Module')
            ->assertSee('href="'.SystemHub::url(request()).'"', false)
            ->assertDontSee('action="'.route('logout').'"', false)
            ->assertDontSeeText('Log Out')->assertDontSeeText('Sign out');
    }
}
