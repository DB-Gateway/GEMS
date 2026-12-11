<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PasswordRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_cannot_send_password_reset_email_when_email_is_decommissioned(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create();

        $this->actingAs($admin)->from(route('admin.users.edit', $user))
            ->post(route('admin.users.password.email', $user))
            ->assertRedirect(route('admin.users.edit', $user))
            ->assertSessionHasErrors('password_email');
    }

    public function test_forgot_password_informs_user_to_contact_administrator(): void
    {
        $user = User::factory()->create();

        $this->from(route('password.request'))->post(route('password.email'), ['username' => $user->username])
            ->assertRedirect(route('password.request'))
            ->assertSessionHasErrors(['username' => 'Direct password recovery is currently handled by your administrator. Please contact IT or your system administrator to reset your password.']);
    }

    public function test_admin_can_manually_set_a_password_only_after_confirming_their_password(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'password' => 'AdminPassword!']);
        $user = User::factory()->create(['password' => 'OldUserPassword!', 'must_change_password' => false]);
        DB::table('password_reset_tokens')->insert(['username' => $user->username, 'token' => 'old-token', 'created_at' => now()]);

        $payload = [
            'password' => 'TemporaryPassword2026!',
            'password_confirmation' => 'TemporaryPassword2026!',
            'require_password_change' => '1',
        ];

        $this->actingAs($admin)
            ->patch(route('admin.users.password.update', $user), [...$payload, 'admin_password' => 'WrongPassword!'])
            ->assertSessionHasErrors('admin_password');
        $this->assertTrue(Hash::check('OldUserPassword!', $user->fresh()->password));

        $this->patch(route('admin.users.password.update', $user), [...$payload, 'admin_password' => 'AdminPassword!'])
            ->assertRedirect(route('admin.users.edit', $user))
            ->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('TemporaryPassword2026!', $user->fresh()->password));
        $this->assertTrue($user->fresh()->must_change_password);
        $this->assertDatabaseMissing('password_reset_tokens', ['username' => $user->username]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'password_changed_by_admin', 'subject_id' => $user->id]);
    }

    public function test_admin_cannot_change_their_own_password_through_user_management(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'password' => 'AdminPassword!']);

        $this->actingAs($admin)->post(route('admin.users.password.email', $admin))->assertSessionHasErrors('user');
        $this->patch(route('admin.users.password.update', $admin), [
            'admin_password' => 'AdminPassword!',
            'password' => 'AnotherPassword2026!',
            'password_confirmation' => 'AnotherPassword2026!',
        ])->assertSessionHasErrors('user');

        $this->assertTrue(Hash::check('AdminPassword!', $admin->fresh()->password));
    }

    public function test_admin_can_reset_each_user_type_to_its_saved_role_preset(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'password' => 'AdminPassword!']);
        $this->actingAs($admin);

        foreach ([...array_keys(User::ROLES), 'pm_support', 'dial_lead'] as $role) {
            $user = User::factory()->create(['role' => $role, 'password' => 'CustomUserPassword!', 'must_change_password' => false]);
            $presetRole = $user->isDialA() ? 'dial_a' : $role;
            $preset = User::defaultPasswordForRole($presetRole);
            $rememberToken = $user->remember_token;
            DB::table('password_reset_tokens')->insert(['username' => $user->username, 'token' => 'old-token', 'created_at' => now()]);

            $this->get(route('admin.users.edit', $user))->assertOk()
                ->assertSee('Reset to Preset Password')->assertSee($preset)
                ->assertSee(route('admin.users.password.preset', $user), false)
                ->assertSee('data-admin-confirm="preset-password-user"', false);
            $this->patchJson(route('admin.users.password.preset', $user), [
                'admin_password' => 'AdminPassword!', 'role' => 'admin',
                'password' => 'IgnoredUserPassword!', 'require_password_change' => false,
            ])->assertOk()->assertJson(['success' => true, 'redirect' => route('admin.users.edit', $user)]);

            $fresh = $user->fresh();
            $this->assertTrue(Hash::check($preset, $fresh->password));
            $this->assertTrue($fresh->must_change_password);
            $this->assertNotSame($rememberToken, $fresh->remember_token);
            foreach (['name', 'username', 'role', 'dealer_id', 'is_active'] as $field) {
                $this->assertSame($user->$field, $fresh->$field);
            }
            $this->assertDatabaseMissing('password_reset_tokens', ['username' => $user->username]);
            $this->assertDatabaseHas('audit_logs', ['action' => 'password_changed_by_admin', 'subject_id' => $user->id]);

            // Reapplying the preset is allowed, and still requires a password change.
            $this->patch(route('admin.users.password.preset', $user), ['admin_password' => 'AdminPassword!'])
                ->assertRedirect(route('admin.users.edit', $user))->assertSessionHasNoErrors();
            $this->assertTrue(Hash::check($preset, $user->fresh()->password));
        }
    }

    public function test_preset_reset_requires_the_signed_in_administrators_password_and_protects_own_account(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'password' => 'AdminPassword!']);
        $otherAdmin = User::factory()->create(['role' => 'admin', 'password' => 'OtherAdminPassword!']);
        $user = User::factory()->create(['role' => 'dealer', 'password' => 'CustomUserPassword!', 'must_change_password' => false]);
        $original = $user->fresh()->getAttributes();
        DB::table('password_reset_tokens')->insert(['username' => $user->username, 'token' => 'keep-token', 'created_at' => now()]);

        $this->patchJson(route('admin.users.password.preset', $user))->assertUnauthorized();
        $this->actingAs($user)->patchJson(route('admin.users.password.preset', $otherAdmin), ['admin_password' => 'CustomUserPassword!'])
            ->assertForbidden();
        $this->actingAs($admin);
        foreach ([null, 'WrongPassword!', 'OtherAdminPassword!'] as $password) {
            $this->patchJson(route('admin.users.password.preset', $user), ['admin_password' => $password])
                ->assertUnprocessable()->assertJsonValidationErrors('admin_password');
            $this->assertSame($original, $user->fresh()->getAttributes());
            $this->assertDatabaseHas('password_reset_tokens', ['username' => $user->username, 'token' => 'keep-token']);
        }
        $this->patchJson(route('admin.users.password.preset', $admin), ['admin_password' => 'AdminPassword!'])
            ->assertUnprocessable()->assertJsonValidationErrors('user');
        $this->get(route('admin.users.edit', $admin))->assertOk()->assertDontSee('Reset to Preset Password');
        $this->assertTrue(Hash::check('AdminPassword!', $admin->fresh()->password));
        $this->assertDatabaseCount('audit_logs', 0);
        $user->delete();
        $this->patchJson(route('admin.users.password.preset', $user), ['admin_password' => 'AdminPassword!'])->assertNotFound();
    }

    public function test_preset_reset_invalidates_target_sessions_and_requires_a_new_password_at_login(): void
    {
        config(['session.driver' => 'database']);
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create(['role' => 'pm_manager', 'password' => 'CustomUserPassword!', 'must_change_password' => false]);
        foreach ([$admin, $user] as $account) {
            DB::table('sessions')->insert(['id' => 'test-session-'.$account->id, 'user_id' => $account->id, 'payload' => '', 'last_activity' => time()]);
        }
        $this->actingAs($admin)->patch(route('admin.users.password.preset', $user), ['admin_password' => 'password'])
            ->assertRedirect(route('admin.users.edit', $user))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->assertDatabaseHas('sessions', ['id' => 'test-session-'.$admin->id]);
        $this->post(route('logout'));
        $this->post(route('login.attempt'), ['username' => $user->username, 'password' => 'CustomUserPassword!'])
            ->assertSessionHasErrors('username');
        $this->post(route('login.attempt'), ['username' => $user->username, 'password' => User::defaultPasswordForRole('pm_manager')])
            ->assertRedirect(route('password.change.edit'))->assertSessionHasNoErrors();
    }
}
