<?php

namespace Tests\Feature;

use App\Services\ModuleAccountRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PortalPasswordLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_PASSWORD = 'Administrator-password!42';

    private const TEMPORARY_PASSWORD = 'Temporary-user-password!42';

    private const PERSONAL_PASSWORD = 'Personal-user-password!84';

    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['portal.sources' => [
            'getms' => ['name' => 'Gateway Property', 'connection' => 'sqlite', 'identifiers' => ['username', 'email'], 'role_columns' => ['user_type']],
        ]]);
        $this->adminId = $this->user('Gateway.ADMIN', 'ADMIN', false, self::ADMIN_PASSWORD);
    }

    #[DataProvider('managementUserRoles')]
    public function test_management_users_have_no_request_workflow_and_cannot_assign_modules(string $role): void
    {
        $id = $this->user('Gateway.'.$role, $role);
        $this->login($id);
        $this->get('/')->assertOk()->assertDontSee('Request module access')->assertDontSee('Connect account requests')->assertDontSee('User Management');
        $this->get('/admin/users')->assertForbidden();
        $this->post('/admin/users/read', ['tab' => 'users', 'admin_password' => self::ADMIN_PASSWORD])->assertForbidden();
        $this->get('/accounts/access-requests')->assertNotFound();
        $this->post('/accounts/access-requests/it-asset', ['reason' => 'Access'])->assertNotFound();
    }

    public static function managementUserRoles(): array
    {
        return [['GM'], ['GRM'], ['BOM'], ['ITMANAGER'], ['ITDIVISIONHEAD']];
    }

    public function test_administrator_sees_user_management_and_password_generation_controls(): void
    {
        $this->login($this->adminId);
        $this->get('/')->assertOk()->assertSee('ADMINISTRATOR')->assertSee('href="'.route('admin.users.index').'"', false);
        $this->get('/admin/users')->assertOk()->assertSee('Generate password')->assertSee('data-password-generator', false);
    }

    public function test_new_user_creation_requires_password_change_and_cannot_be_overridden_by_the_payload(): void
    {
        $this->login($this->adminId);
        $this->post('/admin/users', [
            'name' => 'New Portal User', 'username' => 'New.User', 'email' => 'new.user@portal.test',
            'user_type' => 'USER', 'is_active' => 1, 'password' => self::TEMPORARY_PASSWORD,
            'password_confirmation' => self::TEMPORARY_PASSWORD, 'must_change_password' => false,
            'admin_password' => self::ADMIN_PASSWORD,
        ])->assertRedirect();
        $this->assertDatabaseHas('users', ['username' => 'New.User', 'must_change_password' => true]);
        $this->post('/logout');
        $this->post('/login', ['identifier' => 'New.User', 'password' => self::TEMPORARY_PASSWORD])->assertRedirect(route('password.change'));
        $this->get('/account/password')->assertOk()->assertSee('<dialog open', false)->assertSee('Choose your new password')->assertSee('New Portal User');
    }

    public function test_required_password_change_cannot_be_bypassed_by_direct_module_admin_or_request_routes(): void
    {
        $id = $this->user('New.Admin', 'ADMIN', true);
        $this->login($id);
        foreach (['/', '/modules/pms', '/mobile/pdi-mobile/open', '/mobile/pdi-mobile/download', '/admin/users'] as $uri) {
            $this->get($uri)->assertRedirect(route('password.change'))->assertHeader('Cache-Control', 'no-store, private');
        }
        $this->post('/admin/users/read', ['tab' => 'users', 'admin_password' => self::TEMPORARY_PASSWORD])->assertRedirect(route('password.change'));
        $this->assertFalse(Schema::hasTable('portal_access_requests'));
        $this->assertFalse(DB::table('portal_admin_audits')->exists());
    }

    public function test_personal_password_change_clears_requirement_keeps_user_signed_in_and_invalidates_old_sessions(): void
    {
        $id = $this->user('New.User', 'USER', true);
        $this->login($id);
        $oldAccount = session('portal.account');
        $this->post('/account/password', $this->passwordData())->assertRedirect(route('portal'));
        $this->assertDatabaseHas('users', ['id' => $id, 'must_change_password' => false]);
        $this->assertNotNull(DB::table('users')->where('id', $id)->value('password_changed_at'));
        $hash = DB::table('users')->where('id', $id)->value('password');
        $this->assertTrue(Hash::check(self::PERSONAL_PASSWORD, $hash));
        $this->assertFalse(Hash::check(self::TEMPORARY_PASSWORD, $hash));
        $this->get('/')->assertOk();
        $this->assertStringNotContainsString(self::PERSONAL_PASSWORD, json_encode(session()->all()));
        $this->assertStringNotContainsString(self::TEMPORARY_PASSWORD, json_encode(session()->all()));
        $this->assertSame(1, count(session('portal.verified')));
        $this->withSession(['portal.account' => $oldAccount]);
        $this->get('/')->assertRedirect(route('login'));
        $this->post('/login', ['identifier' => 'New.User', 'password' => self::PERSONAL_PASSWORD])->assertRedirect(route('portal'));
    }

    public function test_password_change_rejects_wrong_current_password_reuse_mismatch_short_and_overlong_passwords(): void
    {
        $id = $this->user('New.User', 'USER', true);
        $this->login($id);
        $this->post('/account/password', $this->passwordData(['current_password' => 'Wrong-temp-password!42']))
            ->assertSessionHasErrors('current_password')->assertRedirect(route('password.change'));
        foreach ([
            ['password' => self::TEMPORARY_PASSWORD, 'password_confirmation' => self::TEMPORARY_PASSWORD],
            ['password_confirmation' => 'Different-password!42'],
            ['password' => 'short', 'password_confirmation' => 'short'],
            ['password' => str_repeat('a', 73), 'password_confirmation' => str_repeat('a', 73)],
            ['password' => str_repeat('é', 40), 'password_confirmation' => str_repeat('é', 40)],
        ] as $change) {
            $this->post('/account/password', $this->passwordData($change))->assertSessionHasErrors('password');
        }
        $this->assertDatabaseHas('users', ['id' => $id, 'must_change_password' => true]);
        foreach (['current_password', 'password', 'password_confirmation'] as $field) {
            $this->assertNull(session('_old_input.'.$field));
        }
    }

    public function test_admin_password_reset_requires_admin_password_then_forces_user_to_change_it(): void
    {
        $id = $this->user('Existing.User', 'USER');
        $this->login($id);
        $oldSession = session('portal.account');
        $this->login($this->adminId);
        $read = $this->post('/admin/users/'.$id.'/read', ['admin_password' => self::ADMIN_PASSWORD])
            ->assertOk()->assertSee('Change user password');
        $data = ['version' => $read->viewData('version'), 'password' => 'Reset-temporary-password!99', 'password_confirmation' => 'Reset-temporary-password!99'];
        $this->post('/admin/users/'.$id.'/password', $data)->assertSessionHasErrors('admin_password');
        $this->post('/admin/users/'.$id.'/password', $data + ['admin_password' => self::ADMIN_PASSWORD])->assertRedirect();
        $this->assertDatabaseHas('users', ['id' => $id, 'must_change_password' => true]);
        $this->assertDatabaseHas('portal_admin_audits', ['action' => 'user.password.reset', 'subject_id' => (string) $id]);
        $this->withSession(['portal.account' => $oldSession]);
        $this->get('/')->assertRedirect(route('login'));
        $this->post('/login', ['identifier' => 'Existing.User', 'password' => 'Reset-temporary-password!99'])->assertRedirect(route('password.change'));
    }

    public function test_an_ordinary_user_cannot_reset_other_users_password_and_existing_users_are_not_forced(): void
    {
        $id = $this->user('Existing.GM', 'GM');
        $this->login($id);
        $this->get('/')->assertOk();
        $this->get('/account/password')->assertRedirect(route('portal'));
        $this->post('/account/password', $this->passwordData())->assertForbidden();
        $this->post('/admin/users/'.$this->adminId.'/password', $this->passwordData())->assertForbidden();
    }

    public function test_administrator_can_change_their_own_password_and_is_signed_out(): void
    {
        $this->login($this->adminId);
        $read = $this->post('/admin/users/'.$this->adminId.'/read', ['admin_password' => self::ADMIN_PASSWORD])->assertOk();
        $this->post('/admin/users/'.$this->adminId.'/password', [
            'version' => $read->viewData('version'), 'password' => self::PERSONAL_PASSWORD,
            'password_confirmation' => self::PERSONAL_PASSWORD, 'admin_password' => self::ADMIN_PASSWORD,
        ])->assertRedirect(route('login'));
        $this->assertNull(session('portal.account'));
        $this->assertDatabaseHas('users', ['id' => $this->adminId, 'must_change_password' => false]);
        $this->post('/login', ['identifier' => 'Gateway.ADMIN', 'password' => self::PERSONAL_PASSWORD])->assertRedirect(route('portal'));
    }

    public function test_a_stale_password_reset_is_rejected_even_when_changes_happen_in_the_same_second(): void
    {
        $this->freezeTime();
        $id = $this->user('Existing.User', 'USER', true);
        $this->login($this->adminId);
        $read = $this->post('/admin/users/'.$id.'/read', ['admin_password' => self::ADMIN_PASSWORD])->assertOk();
        $data = ['version' => $read->viewData('version'), 'password' => self::PERSONAL_PASSWORD,
            'password_confirmation' => self::PERSONAL_PASSWORD, 'admin_password' => self::ADMIN_PASSWORD];
        $this->post('/admin/users/'.$id.'/password', $data)->assertRedirect();
        $this->post('/admin/users/'.$id.'/password', $data)->assertSessionHasErrors('version');
    }

    public function test_guest_cannot_change_password_and_forced_user_can_sign_out(): void
    {
        $this->get('/account/password')->assertRedirect(route('login'));
        $this->post('/account/password', $this->passwordData())->assertRedirect(route('login'));
        $this->login($this->user('New.User', 'USER', true));
        $this->post('/logout')->assertRedirect(route('login'));
        $this->assertNull(session('portal.account'));
    }

    public function test_password_change_attempts_are_limited(): void
    {
        $this->login($this->user('New.User', 'USER', true));
        for ($index = 0; $index < 5; $index++) {
            $this->post('/account/password', $this->passwordData(['current_password' => 'Wrong-password!42']))->assertSessionHasErrors('current_password');
        }
        $this->post('/account/password', $this->passwordData())->assertSessionHasErrors('current_password');
        $this->assertStringContainsString('Too many password attempts', session('errors')->first('current_password'));
    }

    public function test_account_selection_still_requires_the_new_central_user_to_change_password(): void
    {
        $id = $this->user('Shared.User', 'USER', true);
        config(['database.connections.lifecycle_native' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('lifecycle_native');
        Schema::connection('lifecycle_native')->create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('username');
            $table->string('password');
            $table->string('user_type');
        });
        DB::connection('lifecycle_native')->table('users')->insert([
            'name' => 'Shared Native User', 'username' => 'Shared.User', 'password' => Hash::make(self::TEMPORARY_PASSWORD), 'user_type' => 'PM MANAGER',
        ]);
        config(['portal.sources.pms' => ['name' => 'PMS', 'connection' => 'lifecycle_native', 'identifiers' => ['username'], 'role_columns' => ['user_type']]]);
        $this->post('/login', ['identifier' => 'Shared.User', 'password' => self::TEMPORARY_PASSWORD])->assertRedirect(route('login.accounts'));
        $key = collect(session('portal.pending.accounts'))->search(fn ($candidate) => $candidate['source'] === 'getms');
        $this->post('/login/accounts', ['account' => $key])->assertRedirect(route('password.change'));
        $this->assertSame((string) $id, session('portal.account.id'));
    }

    private function user(string $username, string $role, bool $mustChange = false, string $password = self::TEMPORARY_PASSWORD): int
    {
        return DB::table('users')->insertGetId([
            'name' => $username, 'username' => $username, 'email' => strtolower(str_replace(' ', '.', $username)).'@portal.test',
            'user_type' => $role, 'is_active' => true, 'password' => Hash::make($password), 'must_change_password' => $mustChange,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function login(int $id): void
    {
        $account = app(ModuleAccountRepository::class)->find('getms', $id);
        $this->withSession(['portal.account' => array_intersect_key($account, array_flip(['source', 'id', 'credential_fingerprint']))]);
    }

    private function passwordData(array $changes = []): array
    {
        return array_replace(['current_password' => self::TEMPORARY_PASSWORD, 'password' => self::PERSONAL_PASSWORD, 'password_confirmation' => self::PERSONAL_PASSWORD], $changes);
    }
}
