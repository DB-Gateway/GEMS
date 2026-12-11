<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VersionDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_displays_version_at_bottom_left(): void
    {
        $response = $this->get('/login');

        $response->assertOk();
        $response->assertSee('class="login-version"', false);
        $response->assertSee('v1.0');
    }

    public function test_sidebar_displays_version_at_bottom_left_for_authenticated_users(): void
    {
        $user = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('class="sidebar-version"', false);
        $response->assertSee('v1.0');
    }
}
