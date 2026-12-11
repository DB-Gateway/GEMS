<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class EnforcePasswordChangeTest extends TestCase
{
    use RefreshDatabase;

    public function test_enforces_must_change_password_on_all_users(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'must_change_password' => false]);
        $dealer = User::factory()->create(['role' => 'dealer', 'must_change_password' => false]);

        $this->artisan('users:enforce-password-change')
            ->assertSuccessful();

        $this->assertTrue($admin->fresh()->must_change_password);
        $this->assertTrue($dealer->fresh()->must_change_password);
    }

    public function test_enforces_must_change_password_with_role_specific_password_resets(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'must_change_password' => false, 'password' => 'OldPassword123!']);
        $dealer = User::factory()->create(['role' => 'dealer', 'must_change_password' => false, 'password' => 'OldPassword123!']);

        $this->artisan('users:enforce-password-change --reset-passwords')
            ->assertSuccessful();

        $this->assertTrue($admin->fresh()->must_change_password);
        $this->assertTrue(Hash::check(User::defaultPasswordForRole('admin'), $admin->fresh()->password));

        $this->assertTrue($dealer->fresh()->must_change_password);
        $this->assertTrue(Hash::check(User::defaultPasswordForRole('dealer'), $dealer->fresh()->password));
    }
}
