<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\User;
use App\Models\WebPushSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Shuchkin\SimpleXLSX;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_and_edit_accounts_with_one_role_designation(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $dealer = $this->dealer();

        $this->get(route('admin.users'))->assertOk()
            ->assertSee('Role / Designation')->assertSee('Create User')
            ->assertDontSee('<th>Status</th>', false)->assertDontSee('<th>Designation</th>', false);
        $this->get(route('admin.users.create'))->assertOk()->assertSee(User::defaultPasswordForRole('dealer'));

        foreach (User::ROLES as $role => $label) {
            $data = ['name' => 'New '.$label, 'username' => $role.'_user', 'role' => $role, 'dealer_id' => $dealer->id, 'admin_password' => 'password'];
            $this->post(route('admin.users.store'), [...$data, 'password' => 'IgnoredPassword!', 'must_change_password' => false])
                ->assertRedirect(route('admin.users'))->assertSessionHasNoErrors();

            $user = User::where('username', $data['username'])->firstOrFail();
            $this->assertTrue(Hash::check(User::defaultPasswordForRole($role), $user->password));
            $this->assertTrue($user->must_change_password);
            $this->assertTrue($user->is_active);
            $this->assertSame($label, $user->designation);
            $this->assertSame($role === 'dealer' ? $dealer->id : null, $user->dealer_id);
            $this->assertDatabaseHas('audit_logs', ['action' => 'user_created', 'subject_id' => $user->id]);

            $hash = $user->password;
            $this->get(route('admin.users.edit', $user))->assertOk()->assertSee($data['username']);
            $this->put(route('admin.users.update', $user), [
                ...$data, 'name' => 'Edited '.$label, 'role' => 'pm_manager', 'dealer_id' => '', 'password' => 'IgnoredAgain!',
            ])->assertRedirect(route('admin.users'))->assertSessionHasNoErrors();
            $this->assertDatabaseHas('users', ['id' => $user->id, 'name' => 'Edited '.$label, 'role' => 'pm_manager', 'designation' => 'PM Manager', 'dealer_id' => null]);
            $this->assertSame($hash, $user->fresh()->password);
            $this->assertTrue($user->fresh()->must_change_password);
        }
    }

    public function test_dealer_fields_and_information_edit_option_are_available_on_user_forms(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $dealer = $this->dealer();
        $dealer->update([
            'address' => '123 Test Avenue',
            'point_person_1' => 'Juan Dela Cruz',
            'contact_1' => '0917 123 4567',
        ]);
        $dealerUser = User::factory()->create(['role' => 'dealer', 'dealer_id' => $dealer->id]);

        $this->actingAs($admin)->get(route('admin.users.create'))
            ->assertOk()
            ->assertSee('Dealer / Branch')
            ->assertSee('This determines which branch and requests the user can access.')
            ->assertSee($dealer->name)
            ->assertDontSee('Edit Dealer Information');

        $this->get(route('admin.users.edit', $dealerUser))
            ->assertOk()
            ->assertSee('Edit Dealer Information')
            ->assertSee(route('dealers.edit', $dealer), false)
            ->assertSee('123 Test Avenue')
            ->assertSee('Juan Dela Cruz');
    }

    public function test_renamed_username_matches_user_list_edit_form_profile_and_login(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create([
            'name' => 'Account To Rename', 'username' => 'original_account',
            'role' => 'dealer', 'dealer_id' => $this->dealer()->id,
            'password' => 'ExistingPassword!', 'must_change_password' => false,
        ]);
        $password = $user->password;
        $draftId = (string) Str::uuid();
        DB::table('password_reset_tokens')->insert([
            'username' => $user->username, 'token' => 'old-reset-token', 'created_at' => now(),
        ]);

        $editBefore = $this->actingAs($admin)->get(route('admin.users.edit', $user))
            ->assertOk()->assertSee('data-draft-version=', false);
        $this->assertSame(1, preg_match('/data-draft-version="([^"]+)"/', $editBefore->getContent(), $versionBefore));
        $this->put(route('admin.users.update', $user), [
            'name' => $user->name, 'username' => ' renamed_account ',
            'role' => $user->role, 'dealer_id' => $user->dealer_id,
            'admin_password' => 'password',
            '_pms_draft_id' => $draftId,
        ])->assertRedirect(route('admin.users'))->assertSessionHasNoErrors()
            ->assertSessionHas('pms_completed_drafts', [$draftId]);

        $this->get(route('admin.users', ['search' => 'renamed_account']))
            ->assertOk()->assertSee('renamed_account')->assertDontSee('original_account');
        $editAfter = $this->get(route('admin.users.edit', $user))->assertOk()
            ->assertSee('name="username" type="text" value="renamed_account"', false)
            ->assertDontSee('original_account');
        $this->assertSame(1, preg_match('/data-draft-version="([^"]+)"/', $editAfter->getContent(), $versionAfter));
        $this->assertNotSame($versionBefore[1], $versionAfter[1]);

        // Saving other account information with the current username must remain valid.
        $this->put(route('admin.users.update', $user), [
            'name' => 'Updated Account Name', 'username' => 'renamed_account',
            'role' => $user->role, 'dealer_id' => $user->dealer_id,
            'admin_password' => 'password',
        ])->assertRedirect(route('admin.users'))->assertSessionHasNoErrors();
        $user->refresh();
        $this->assertSame($password, $user->password);
        $this->assertFalse($user->must_change_password);
        $this->assertTrue($user->is_active);
        $this->assertSame('dealer', $user->role);
        $this->assertDatabaseMissing('password_reset_tokens', ['username' => 'original_account']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user_updated', 'subject_id' => $user->id]);

        $this->actingAs($user)->get(route('profile.edit'))->assertOk()
            ->assertSee('renamed_account')->assertDontSee('original_account');
        Auth::logout();
        Auth::forgetGuards();
        $this->post(route('login.attempt'), ['username' => 'original_account', 'password' => 'ExistingPassword!'])
            ->assertSessionHasErrors('username');
        $this->post(route('login.attempt'), ['username' => 'renamed_account', 'password' => 'ExistingPassword!'])
            ->assertRedirect(route('dashboard'))->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
    }

    public function test_guests_and_non_admins_cannot_manage_users(): void
    {
        $target = User::factory()->create();
        $routes = [
            ['GET', route('admin.users')], ['GET', route('admin.users.export')], ['GET', route('admin.users.create')],
            ['POST', route('admin.users.store')], ['GET', route('admin.users.edit', $target)],
            ['PUT', route('admin.users.update', $target)],
            ['POST', route('admin.users.password.email', $target)], ['PATCH', route('admin.users.password.update', $target)],
            ['DELETE', route('admin.users.destroy', $target)],
        ];
        foreach ($routes as [$method, $url]) {
            $this->call($method, $url)->assertRedirect(route('login'));
        }
        foreach (['dealer', 'pm_manager', 'dial_a', 'pm_support', 'dial_lead'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));
            foreach ($routes as [$method, $url]) {
                $this->call($method, $url)->assertForbidden();
            }
        }
        $this->assertNotSoftDeleted($target);
    }

    public function test_validation_rejects_duplicate_username_invalid_role_and_missing_or_invalid_branch(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $data = ['name' => 'New User', 'username' => 'newuser', 'role' => 'dealer', 'admin_password' => 'password'];
        $this->post(route('admin.users.store'), [...$data, 'name' => '', 'username' => $admin->username, 'role' => 'invalid'])
            ->assertSessionHasErrors(['name', 'username', 'role']);
        $this->post(route('admin.users.store'), [...$data, 'username' => $admin->username, 'role' => 'pm_manager'])
            ->assertSessionHasErrors('username');
        $this->post(route('admin.users.store'), $data)->assertSessionHasErrors('dealer_id');
        $this->post(route('admin.users.store'), [...$data, 'dealer_id' => 999999])->assertSessionHasErrors('dealer_id');
        $this->post(route('admin.users.store'), [...$data, 'role' => 'pm_manager'])->assertSessionHasNoErrors();
        $target = User::where('username', $data['username'])->firstOrFail();
        $this->put(route('admin.users.update', $target), [...$data, 'role' => 'admin', 'username' => $admin->username])
            ->assertSessionHasErrors('username');
        $this->assertDatabaseCount('users', 2);
    }

    public function test_admin_cannot_delete_or_demote_their_own_account(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->delete(route('admin.users.destroy', $admin), ['admin_password' => 'password'])->assertSessionHasErrors('user');
        $this->put(route('admin.users.update', $admin), [
            'name' => $admin->name, 'username' => $admin->username, 'role' => 'pm_manager', 'admin_password' => 'password',
        ])->assertSessionHasErrors('role');
        $this->assertNotSoftDeleted($admin);
        $this->assertSame('admin', $admin->fresh()->role);
    }

    public function test_deletion_blocks_login_removes_devices_and_preserves_request_and_audit_history(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create(['password' => 'UserPassword!', 'dealer_id' => $this->dealer()->id]);
        $request = PropertyRequest::withoutEvents(fn () => PropertyRequest::create([
            'reference_no' => 'GPM-USER-DELETE', 'dealer_id' => $user->dealer_id,
            'submitted_by' => $user->id, 'assigned_support_id' => $user->id, 'assigned_manager_id' => $user->id,
            'submitter_name' => $user->name, 'designation' => 'Dealer', 'branch' => 'Pasig', 'area' => 'Metro Manila',
            'request_type' => 'General Repairs', 'priority' => 'regular', 'description' => 'Preserve this request.',
            'request_date' => today(), 'due_date' => today()->addDays(3), 'status' => 'completed', 'completed_at' => now(),
        ]));
        $log = AuditLog::create(['user_id' => $user->id, 'action' => 'login', 'description' => 'Historical sign in.']);
        WebPushSubscription::create([
            'user_id' => $user->id, 'endpoint_hash' => hash('sha256', 'test-device'), 'endpoint' => 'https://example.com/push',
            'public_key' => 'test', 'auth_token' => 'test', 'device_token_hash' => hash('sha256', 'device'),
        ]);
        DB::table('password_reset_tokens')->insert(['username' => $user->username, 'token' => 'test', 'created_at' => now()]);

        $this->actingAs($admin)->delete(route('admin.users.destroy', $user), ['admin_password' => 'password'])->assertRedirect(route('admin.users'));
        $this->assertSoftDeleted($user);
        $this->assertNull(User::find($user->id));
        $this->assertDatabaseHas('property_requests', ['id' => $request->id, 'submitted_by' => $user->id]);
        $this->assertSame($user->name, $request->fresh()->submitter->name);
        $this->assertSame($user->name, $request->fresh()->assignedSupport->name);
        $this->assertSame($user->name, $request->fresh()->assignedManager->name);
        $this->assertSame($user->name, $log->fresh()->user->name);
        $this->assertDatabaseMissing('web_push_subscriptions', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('password_reset_tokens', ['username' => $user->username]);
        $this->get(route('admin.users', ['search' => $user->username]))->assertOk()->assertSee('No users match your search.');
        $this->get(route('admin.users.edit', $user))->assertNotFound();
        $this->post(route('logout'));
        $this->post(route('login.attempt'), ['username' => $user->username, 'password' => 'UserPassword!'])
            ->assertSessionHasErrors('username');
        $this->assertGuest();
    }

    public function test_deleted_database_sessions_are_removed_and_existing_guard_sessions_cannot_resume(): void
    {
        config(['session.driver' => 'database']);
        $user = User::factory()->create();
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->delete(route('admin.users.destroy', $user), ['admin_password' => 'password'])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->post(route('logout'));
        Auth::forgetGuards();
        $this->withSession([Auth::guard()->getName() => $user->id])->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_every_account_mutation_requires_the_signed_in_administrators_password(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'password' => 'SignedInAdminPassword!']);
        User::factory()->create(['role' => 'admin', 'password' => 'OtherAdminPassword!']);
        $user = User::factory()->create(['role' => 'pm_manager', 'password' => 'OriginalUserPassword!']);
        $original = $user->fresh()->getAttributes();
        $deleted = User::factory()->create(['username' => 'reusable_deleted_account']);
        $deleted->delete();
        DB::table('password_reset_tokens')->insert([
            ['username' => $user->username, 'token' => 'user-token', 'created_at' => now()],
            ['username' => $deleted->username, 'token' => 'deleted-token', 'created_at' => now()],
        ]);
        WebPushSubscription::create([
            'user_id' => $user->id, 'endpoint_hash' => hash('sha256', 'unchanged-device'),
            'endpoint' => 'https://example.com/unchanged-device', 'public_key' => 'test', 'auth_token' => 'test',
            'device_token_hash' => hash('sha256', 'unchanged-device-token'),
        ]);
        $this->actingAs($admin);

        foreach ([[], ['admin_password' => 'WrongPassword!'], ['admin_password' => 'OtherAdminPassword!']] as $credentials) {
            $this->postJson(route('admin.users.store'), [
                'name' => 'Unauthorized Create', 'username' => $deleted->username,
                'role' => 'pm_manager', ...$credentials,
            ])->assertUnprocessable()->assertJsonValidationErrors('admin_password');
            $this->putJson(route('admin.users.update', $user), [
                'name' => 'Unauthorized Edit', 'username' => $deleted->username,
                'role' => 'pm_manager', ...$credentials,
            ])->assertUnprocessable()->assertJsonValidationErrors('admin_password');
            $this->deleteJson(route('admin.users.destroy', $user), $credentials)
                ->assertUnprocessable()->assertJsonValidationErrors('admin_password');
            $this->patchJson(route('admin.users.password.update', $user), [
                'password' => 'UnauthorizedNewPassword!', 'password_confirmation' => 'UnauthorizedNewPassword!',
                ...$credentials,
            ])->assertUnprocessable()->assertJsonValidationErrors('admin_password');

            $this->assertSame($original, $user->fresh()->getAttributes());
            $this->assertSame('reusable_deleted_account', $deleted->fresh()->username);
            $this->assertDatabaseCount('users', 4);
            $this->assertDatabaseCount('audit_logs', 0);
            $this->assertDatabaseHas('password_reset_tokens', ['username' => $user->username, 'token' => 'user-token']);
            $this->assertDatabaseHas('password_reset_tokens', ['username' => $deleted->username, 'token' => 'deleted-token']);
            $this->assertDatabaseHas('web_push_subscriptions', ['user_id' => $user->id]);
        }
    }

    public function test_deleted_username_can_be_recreated_as_a_new_account_without_changing_history(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create([
            'name' => 'Historical User', 'username' => 'recreated_account',
            'role' => 'pm_manager', 'password' => 'HistoricalPassword!',
        ]);
        $history = AuditLog::create(['user_id' => $user->id, 'action' => 'login', 'description' => 'Historical login.']);
        $request = $this->historicalRequest($user);
        $this->actingAs($admin)->delete(route('admin.users.destroy', $user), ['admin_password' => 'password'])
            ->assertRedirect(route('admin.users'))->assertSessionHasNoErrors();

        $this->post(route('admin.users.store'), [
            'name' => 'New Account Owner', 'username' => 'recreated_account',
            'role' => 'pm_manager', 'admin_password' => 'password',
        ])->assertRedirect(route('admin.users'))->assertSessionHasNoErrors();

        $replacement = User::where('username', 'recreated_account')->sole();
        $archived = User::withTrashed()->findOrFail($user->id);
        $this->assertNotSame($user->id, $replacement->id);
        $this->assertTrue($archived->trashed());
        $this->assertFalse($archived->is_active);
        $this->assertNotSame('recreated_account', $archived->username);
        $this->assertTrue(Hash::check('HistoricalPassword!', $archived->password));
        $this->assertSame('Historical User', $history->fresh()->user->name);
        $this->assertSame($user->id, $request->fresh()->submitted_by);
        $this->assertSame('Historical User', $request->fresh()->submitter->name);
        $this->assertSame($user->id, $request->fresh()->assigned_support_id);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'user_deleted', 'subject_id' => $user->id,
            'description' => 'Deleted user Historical User (recreated_account).',
        ]);
        $this->get(route('admin.users', ['search' => 'recreated_account']))
            ->assertOk()->assertSee('New Account Owner')->assertDontSee('Historical User');
        $this->get(route('admin.users.edit', $replacement))->assertOk()->assertSee('recreated_account');

        Auth::logout();
        Auth::forgetGuards();
        $this->post(route('login.attempt'), ['username' => 'recreated_account', 'password' => 'HistoricalPassword!'])
            ->assertSessionHasErrors('username');
        $this->post(route('login.attempt'), [
            'username' => 'recreated_account', 'password' => User::defaultPasswordForRole('pm_manager'),
        ])->assertRedirect(route('password.change.edit'))->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($replacement);
    }

    public function test_administrator_password_confirmation_preserves_significant_whitespace(): void
    {
        $password = ' Administrator Password! ';
        $admin = User::factory()->create(['role' => 'admin', 'password' => $password]);
        $this->actingAs($admin)->postJson(route('admin.users.store'), [
            'name' => 'Whitespace Password Account', 'username' => 'whitespace_password_account',
            'role' => 'pm_manager', 'admin_password' => $password,
        ])->assertOk()->assertJson(['success' => true, 'redirect' => route('admin.users')]);
        $this->assertDatabaseHas('users', ['username' => 'whitespace_password_account']);
    }

    public function test_create_and_edit_can_claim_legacy_soft_deleted_usernames_without_reviving_accounts(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $target = User::factory()->create(['role' => 'pm_manager']);
        $legacy = [];
        foreach (['legacy_create', 'legacy_edit'] as $username) {
            $deleted = User::factory()->create(['name' => 'Archived '.$username, 'username' => $username]);
            $deleted->delete();
            $legacy[$username] = $deleted;
            DB::table('password_reset_tokens')->insert(['username' => $username, 'token' => 'old-token', 'created_at' => now()]);
        }

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'New Legacy Account', 'username' => ' legacy_create ',
            'role' => 'pm_manager', 'admin_password' => 'password',
        ])->assertRedirect(route('admin.users'))->assertSessionHasNoErrors();
        $this->put(route('admin.users.update', $target), [
            'name' => 'Renamed Legacy Account', 'username' => 'legacy_edit',
            'role' => 'pm_manager', 'admin_password' => 'password',
        ])->assertRedirect(route('admin.users'))->assertSessionHasNoErrors();

        foreach ($legacy as $username => $deleted) {
            $archived = User::withTrashed()->findOrFail($deleted->id);
            $this->assertTrue($archived->trashed());
            $this->assertNotSame($username, $archived->username);
            $this->assertSame($deleted->name, $archived->name);
            $this->assertSame($deleted->password, $archived->password);
            $this->assertNotSame($deleted->id, User::where('username', $username)->sole()->id);
            $this->assertDatabaseMissing('password_reset_tokens', ['username' => $username]);
        }
        $this->assertSame('legacy_edit', $target->fresh()->username);
        $this->assertDatabaseCount('users', 5);
    }

    public function test_active_duplicate_usernames_remain_blocked_without_mutating_accounts(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $existing = User::factory()->create(['username' => 'already_assigned', 'role' => 'pm_manager']);
        $target = User::factory()->create(['role' => 'pm_manager']);
        $original = $target->fresh()->getAttributes();
        $payload = [
            'name' => 'Attempted Name', 'username' => 'already_assigned',
            'role' => 'pm_manager', 'admin_password' => 'password',
        ];

        $this->actingAs($admin)->postJson(route('admin.users.store'), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors(['username' => 'This username is already assigned to an account.']);
        $this->putJson(route('admin.users.update', $target), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('username');
        $this->assertSame($original, $target->fresh()->getAttributes());
        $this->assertSame('already_assigned', $existing->fresh()->username);
        $this->assertDatabaseCount('users', 3);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_database_username_collision_rolls_back_archived_account_release_and_cleanup(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('This regression uses a SQLite trigger to reproduce a database uniqueness collision.');
        }

        $admin = User::factory()->create(['role' => 'admin']);
        $archived = User::factory()->create(['name' => 'Archived Collision Account', 'username' => 'collision_account']);
        $archived->delete();
        $original = $archived->fresh()->getAttributes();
        DB::table('password_reset_tokens')->insert([
            'username' => 'collision_account', 'token' => 'preserved-token', 'created_at' => now(),
        ]);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER user_creation_username_collision
            BEFORE INSERT ON users
            WHEN NEW.username = 'collision_account'
            BEGIN
                SELECT RAISE(ABORT, 'UNIQUE constraint failed: users.username');
            END
            SQL);

        try {
            $this->actingAs($admin)->postJson(route('admin.users.store'), [
                'name' => 'Attempted Replacement', 'username' => 'collision_account', 'role' => 'pm_manager',
                'admin_password' => 'password', '_pms_draft_id' => (string) Str::uuid(),
            ])->assertUnprocessable()
                ->assertJsonValidationErrors(['username' => 'This username is already assigned to an account.'])
                ->assertSessionMissing('pms_completed_drafts');
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS user_creation_username_collision');
        }

        $this->assertSame($original, $archived->fresh()->getAttributes());
        $this->assertSoftDeleted($archived);
        $this->assertDatabaseHas('password_reset_tokens', ['username' => 'collision_account', 'token' => 'preserved-token']);
        $this->assertSame(0, User::where('username', 'collision_account')->count());
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_administrator_editing_their_own_information_sees_saved_values_in_the_same_session(): void
    {
        $admin = User::factory()->create(['name' => 'Old Administrator Name', 'username' => 'old_administrator', 'role' => 'admin']);
        $this->actingAs($admin)->put(route('admin.users.update', $admin), [
            'name' => 'Updated Administrator Name', 'username' => 'updated_administrator',
            'role' => 'admin', 'admin_password' => 'password',
        ])->assertRedirect(route('admin.users'))->assertSessionHasNoErrors();

        $this->get(route('profile.edit'))->assertOk()
            ->assertSee('Updated Administrator Name')->assertSee('updated_administrator')
            ->assertDontSee('Old Administrator Name')->assertDontSee('old_administrator');
        $this->get(route('admin.users.edit', $admin))->assertOk()
            ->assertSee('name="username" type="text" value="updated_administrator"', false)
            ->assertSee('Your account must keep its Administrator role.');
        $this->get(route('admin.users', ['search' => 'updated_administrator']))->assertOk()->assertSee('Updated Administrator Name');
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'name' => 'Updated Administrator Name', 'username' => 'updated_administrator', 'role' => 'admin']);
        $this->assertTrue(Hash::check('password', $admin->fresh()->password));
    }

    public function test_account_modals_receive_json_success_redirects_for_all_mutations(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $createDraft = (string) Str::uuid();
        $editDraft = (string) Str::uuid();
        $this->actingAs($admin)->postJson(route('admin.users.store'), [
            'name' => 'JSON Account', 'username' => 'json_account', 'role' => 'pm_manager',
            'admin_password' => 'password', '_pms_draft_id' => $createDraft,
        ])->assertOk()->assertJson(['success' => true, 'redirect' => route('admin.users')])
            ->assertSessionHas('pms_completed_drafts', [$createDraft]);
        $user = User::where('username', 'json_account')->sole();

        $this->putJson(route('admin.users.update', $user), [
            'name' => 'Updated JSON Account', 'username' => 'updated_json_account', 'role' => 'pm_manager',
            'admin_password' => 'password', '_pms_draft_id' => $editDraft,
        ])->assertOk()->assertJson(['success' => true, 'redirect' => route('admin.users')])
            ->assertSessionHas('pms_completed_drafts', [$createDraft, $editDraft]);
        $this->patchJson(route('admin.users.password.update', $user), [
            'admin_password' => 'password', 'password' => 'JsonTemporaryPassword!',
            'password_confirmation' => 'JsonTemporaryPassword!', 'require_password_change' => true,
        ])->assertOk()->assertJson(['success' => true, 'redirect' => route('admin.users.edit', $user)]);
        $this->assertTrue(Hash::check('JsonTemporaryPassword!', $user->fresh()->password));
        $this->assertTrue($user->fresh()->must_change_password);
        $this->deleteJson(route('admin.users.destroy', $user), ['admin_password' => 'password'])
            ->assertOk()->assertJson(['success' => true, 'redirect' => route('admin.users')]);
        $this->assertSoftDeleted($user);
        foreach (['user_created', 'user_updated', 'password_changed_by_admin', 'user_deleted'] as $action) {
            $this->assertSame(1, AuditLog::where('action', $action)->where('subject_id', $user->id)->count());
        }
    }

    public function test_failed_account_actions_never_flash_administrator_or_user_passwords(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create(['role' => 'pm_manager']);
        $payload = [
            'name' => 'Attempted Name', 'username' => 'attempted_username', 'role' => 'pm_manager',
            'admin_password' => 'PrivateAdminPassword!', 'password' => 'PrivateUserPassword!',
            'password_confirmation' => 'PrivateUserPassword!',
        ];
        $this->actingAs($admin);
        foreach ([
            ['POST', route('admin.users.store')], ['PUT', route('admin.users.update', $user)],
            ['DELETE', route('admin.users.destroy', $user)], ['PATCH', route('admin.users.password.update', $user)],
        ] as [$method, $url]) {
            $this->call($method, $url, $payload)->assertSessionHasErrors('admin_password');
            $oldInput = session()->getOldInput();
            foreach (['admin_password', 'password', 'password_confirmation'] as $credential) {
                $this->assertArrayNotHasKey($credential, $oldInput);
            }
            $this->assertStringNotContainsString('PrivateAdminPassword!', json_encode(session()->all(), JSON_THROW_ON_ERROR));
            $this->assertStringNotContainsString('PrivateUserPassword!', json_encode(session()->all(), JSON_THROW_ON_ERROR));
        }
    }

    public function test_failed_edit_old_input_is_restored_only_on_the_account_that_was_submitted(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $target = User::factory()->create(['name' => 'First Account', 'username' => 'first_account', 'role' => 'pm_manager']);
        $other = User::factory()->create(['name' => 'Second Account', 'username' => 'second_account', 'role' => 'pm_manager']);
        $payload = [
            'name' => 'Attempted Account Name', 'username' => 'attempted_account', 'role' => 'pm_manager',
            'admin_password' => 'WrongPassword!', '_account_context' => 'edit:'.$target->id,
        ];
        $this->actingAs($admin)->from(route('admin.users.edit', $target))
            ->put(route('admin.users.update', $target), $payload)->assertSessionHasErrors('admin_password');
        $this->get(route('admin.users.edit', $other))->assertOk()
            ->assertSee('name="username" type="text" value="second_account"', false)
            ->assertDontSee('attempted_account')->assertDontSee('Attempted Account Name');
        $this->put(route('admin.users.update', $target), $payload)->assertSessionHasErrors('admin_password');
        $this->get(route('admin.users.create'))->assertOk()
            ->assertDontSee('attempted_account')->assertDontSee('Attempted Account Name');
        $this->put(route('admin.users.update', $target), $payload)->assertSessionHasErrors('admin_password');
        $this->get(route('admin.users.edit', $target))->assertOk()
            ->assertSee('name="username" type="text" value="attempted_account"', false)
            ->assertSee('Attempted Account Name');
        $this->put(route('admin.users.update', $target), $payload)->assertSessionHasErrors('admin_password');
        $this->get(route('profile.edit'))->assertOk()
            ->assertSee('id="name" name="name" value="'.e($admin->name).'"', false)
            ->assertDontSee('value="Attempted Account Name"', false);
        $this->assertSame('first_account', $target->fresh()->username);
        $this->assertSame('second_account', $other->fresh()->username);
    }

    public function test_malformed_account_names_return_validation_errors_without_database_changes(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $target = User::factory()->create(['role' => 'pm_manager']);
        $original = $target->fresh()->getAttributes();
        $payload = ['name' => ['invalid'], 'username' => ['invalid'], 'role' => 'pm_manager', 'admin_password' => 'password'];

        $this->actingAs($admin)->postJson(route('admin.users.store'), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'username']);
        $this->putJson(route('admin.users.update', $target), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'username']);
        $this->assertSame($original, $target->fresh()->getAttributes());
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_deleting_or_changing_the_role_of_dial_a_does_not_block_open_requests(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $dealer = $this->dealer();
        foreach (['delete', 'change_role'] as $operation) {
            $support = User::factory()->create(['role' => 'dial_a']);
            $propertyRequest = PropertyRequest::withoutEvents(fn () => PropertyRequest::create([
                'reference_no' => 'GPM-RELEASE-'.$operation, 'dealer_id' => $dealer->id,
                'submitted_by' => $admin->id, 'assigned_support_id' => $support->id,
                'submitter_name' => $admin->name, 'designation' => 'Dealer', 'branch' => 'Pasig', 'area' => 'Metro Manila',
                'request_type' => 'General Repairs', 'priority' => 'regular', 'description' => 'Continue this request.',
                'request_date' => today(), 'due_date' => today()->addDays(3), 'status' => 'pending',
            ]));
            $this->actingAs($admin);
            if ($operation === 'delete') {
                $this->delete(route('admin.users.destroy', $support), ['admin_password' => 'password'])->assertSessionHasNoErrors();
            } else {
                $this->put(route('admin.users.update', $support), [
                    'name' => $support->name, 'username' => $support->username, 'role' => 'pm_manager', 'admin_password' => 'password',
                ])->assertSessionHasNoErrors();
            }
            $this->assertNull($propertyRequest->fresh()->assigned_support_id);
            $replacement = User::factory()->create(['role' => 'dial_a']);
            $this->actingAs($replacement)->patch(route('requests.assign', $propertyRequest))->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($replacement->id, $propertyRequest->fresh()->assigned_support_id);
        }
    }

    public function test_dial_a_filter_includes_legacy_role_names(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        foreach (['dial_a', 'pm_support', 'dial_lead'] as $role) {
            User::factory()->create(['role' => $role, 'name' => 'Filter '.$role]);
        }
        $this->get(route('admin.users', ['role' => 'dial_a']))->assertOk()
            ->assertSee('Filter dial_a')->assertSee('Filter pm_support')->assertSee('Filter dial_lead');
    }

    public function test_admin_can_export_all_users_matching_the_current_filters(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        foreach (range(1, 22) as $number) {
            User::factory()->create([
                'name' => 'Export Target '.str_pad((string) $number, 2, '0', STR_PAD_LEFT),
                'username' => 'export_target_'.$number,
                'role' => $number % 2 === 0 ? 'dial_a' : 'pm_support',
            ]);
        }
        User::factory()->create(['name' => 'Different Dial-A User', 'role' => 'dial_a']);
        User::factory()->create(['name' => 'Export Target Manager', 'role' => 'pm_manager']);

        $response = $this->get(route('admin.users.export', [
            'search' => 'Export Target',
            'role' => 'dial_a',
            'page' => 2,
        ]))->assertOk()->assertDownload()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $workbook = SimpleXLSX::parseData($response->getContent());
        $this->assertNotFalse($workbook);
        $this->assertSame('Users', $workbook->sheetName(0));
        $rows = $workbook->rows();
        $this->assertCount(23, $rows);
        $this->assertSame(['Name', 'Username', 'Role / Designation', 'Dealer / Branch'], $rows[0]);
        $this->assertSame('Export Target 01', $rows[1][0]);
        $this->assertSame('Dial-A', $rows[1][2]);
        $this->assertSame('All areas', $rows[1][3]);
        $this->assertStringNotContainsString('Export Target Manager', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    private function dealer(): Dealer
    {
        return Dealer::create(['source_no' => 1, 'name' => 'Test Dealer', 'city' => 'Pasig', 'area' => 'Metro Manila', 'brand' => 'Test']);
    }

    private function historicalRequest(User $user): PropertyRequest
    {
        $dealer = $this->dealer();

        return PropertyRequest::withoutEvents(fn () => PropertyRequest::create([
            'reference_no' => 'GPM-RECREATED-USER', 'dealer_id' => $dealer->id,
            'submitted_by' => $user->id, 'assigned_support_id' => $user->id, 'assigned_manager_id' => $user->id,
            'submitter_name' => $user->name, 'designation' => 'PM Manager', 'branch' => 'Pasig', 'area' => 'Metro Manila',
            'request_type' => 'General Repairs', 'priority' => 'regular', 'description' => 'Preserve this account history.',
            'request_date' => today(), 'due_date' => today()->addDays(3), 'status' => 'completed', 'completed_at' => now(),
        ]));
    }
}
