<?php

namespace Tests\Feature;

use App\Services\ModuleAccountRepository;
use App\Services\PortalAccess;
use App\Services\PortalScopedUsers;
use Getms\PortalHandoff;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class PortalScopedUsersTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Scoped-temporary-password!42';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $sources = ['getms' => ['name' => 'Gateway Property', 'connection' => 'sqlite', 'identifiers' => ['username', 'email'], 'role_columns' => ['user_type'], 'login_mode' => 'central']];
        foreach (['dealer-concern', 'pms', 'it-asset'] as $source) {
            $name = 'scoped_'.str_replace('-', '_', $source);
            config(['database.connections.'.$name => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
            DB::purge($name);
            $sources[$source] = ['name' => $source, 'connection' => $name,
                'identifiers' => $source === 'pms' ? ['username'] : ['email'],
                'role_columns' => $source === 'dealer-concern' ? ['system_role'] : ['role']];
            Schema::connection($name)->create('users', function (Blueprint $table) use ($source) {
                $table->id();
                $table->string('name');
                $table->string('email')->nullable();
                $table->string('username')->nullable();
                $table->string('password');
                if ($source === 'dealer-concern') {
                    $table->string('system_role');
                    $table->string('account_status')->default('active');
                    $table->string('department')->nullable();
                    $table->unsignedBigInteger('branch_id')->nullable();
                    $table->unsignedBigInteger('area_id')->nullable();
                } elseif ($source === 'pms') {
                    $table->string('role');
                    $table->boolean('is_active')->default(true);
                    $table->timestamp('deleted_at')->nullable();
                    $table->unsignedBigInteger('dealer_id')->nullable();
                } else {
                    $table->boolean('is_admin')->default(false);
                    $table->string('assigned_region')->nullable();
                }
            });
        }
        config(['portal.sources' => $sources]);
        $gdc = Schema::connection('scoped_dealer_concern');
        $gdc->create('departments', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code');
        });
        $gdc->create('areas', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        $gdc->create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('address')->nullable();
        });
        $gdc->create('user_branch_assignments', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('branch_id');
        });
        Schema::connection('scoped_pms')->create('dealers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('area');
            $table->string('address')->nullable();
        });
        DB::connection('scoped_dealer_concern')->table('departments')->insert([
            ['id' => 1, 'name' => 'Information Technology', 'code' => 'IT'], ['id' => 2, 'name' => 'Treasury', 'code' => 'TREASURY'],
        ]);
        DB::connection('scoped_dealer_concern')->table('areas')->insert([['id' => 1, 'name' => 'NCR'], ['id' => 2, 'name' => 'South Luzon']]);
        DB::connection('scoped_dealer_concern')->table('branches')->insert([
            ['id' => 1, 'name' => 'Mitsubishi Pasig', 'address' => '1 Example Street, Pasig City'],
            ['id' => 2, 'name' => 'Kodak Bldg', 'address' => '2247 Chino Roces Ave, Makati City, 1231 Metro Manila'],
        ]);
        DB::connection('scoped_pms')->table('dealers')->insert([
            ['id' => 1, 'name' => 'Mitsubishi Pasig', 'area' => 'Metro Manila', 'address' => '1 Example Street, Pasig City'],
            ['id' => 2, 'name' => 'Omoda Jaecoo', 'area' => 'Metro Manila', 'address' => "Pasong Tamo\t2247 Chino Roces Ave, Makati City, 1231 Metro Manila"],
        ]);
        $this->native('dealer-concern', 101, ['name' => 'IT Support', 'system_role' => 'it_support', 'department' => 'Information Technology']);
        $this->native('dealer-concern', 102, ['name' => 'Treasury Support', 'system_role' => 'department_support', 'department' => 'Treasury']);
        $this->native('dealer-concern', 201, ['name' => 'Same Person', 'system_role' => 'dealer_user', 'branch_id' => 1, 'area_id' => 1]);
        $this->native('dealer-concern', 202, ['name' => 'Same Person', 'system_role' => 'dealer_user', 'branch_id' => 2, 'area_id' => 2]);
        DB::connection('scoped_dealer_concern')->table('user_branch_assignments')->insert([
            ['user_id' => 201, 'branch_id' => 1], ['user_id' => 201, 'branch_id' => 2], ['user_id' => 202, 'branch_id' => 2],
        ]);
        $this->native('pms', 301, ['name' => 'Same Person', 'username' => 'mitsubishipasig', 'role' => 'dealer', 'dealer_id' => 1]);
        $this->native('pms', 302, ['name' => 'Same Person', 'username' => 'OJmakati', 'role' => 'dealer', 'dealer_id' => 2]);
        $this->native('it-asset', 401, ['name' => 'NCR Technician', 'assigned_region' => 'NCR']);
        $this->native('it-asset', 402, ['name' => 'Visayas Technician', 'assigned_region' => 'Visayas']);
    }

    public function test_plan_keeps_departments_branches_and_technician_regions_separate(): void
    {
        $plan = app(PortalScopedUsers::class)->plan();
        $this->assertSame([], $plan['warnings']);
        $entries = collect($plan['entries'])->keyBy('username');
        $this->assertCount(6, $entries);
        $this->assertSame('Information Technology', $entries['Gateway.DEPTSUPPORT.IT']['scope_label']);
        $this->assertSame(['dealer-concern' => 101], $entries['Gateway.DEPTSUPPORT.IT']['mappings']);
        $this->assertSame(['dealer-concern' => 102], $entries['Gateway.DEPTSUPPORT.TREASURY']['mappings']);
        $this->assertSame(['pms' => 301, 'dealer-concern' => 201], $entries['Gateway.DEALER.mitsubishipasig']['mappings']);
        $this->assertSame(['pms' => 302, 'dealer-concern' => 202], $entries['Gateway.DEALER.OJmakati']['mappings']);
        $this->assertStringContainsString('2 assigned branches', $entries['Gateway.DEALER.mitsubishipasig']['scope_label']);
        $this->assertSame(['it-asset' => 402], $entries['Gateway.TECHNICIAN.VISAYAS']['mappings']);
        $this->assertSame('Visayas', $entries['Gateway.TECHNICIAN.VISAYAS']['scope_label']);
    }

    public function test_provisioned_users_change_password_then_launch_their_exact_scoped_accounts(): void
    {
        $users = app(PortalScopedUsers::class);
        $snapshots = $this->nativeSnapshots();
        $this->assertSame(['created' => 6, 'preserved' => 0], $users->provision($users->plan(), self::PASSWORD));
        foreach (['Gateway.DEPTSUPPORT.IT' => ['dealer-concern' => 101], 'Gateway.DEALER.OJmakati' => ['pms' => 302, 'dealer-concern' => 202], 'Gateway.TECHNICIAN.VISAYAS' => ['it-asset' => 402]] as $username => $mappings) {
            $this->post('/login', ['identifier' => $username, 'password' => self::PASSWORD])->assertRedirect(route('password.change'));
            $this->get('/modules/'.array_key_first($mappings))->assertRedirect(route('password.change'));
            $this->post('/account/password', ['current_password' => self::PASSWORD, 'password' => 'Personal-new-password!42', 'password_confirmation' => 'Personal-new-password!42'])
                ->assertSessionHasNoErrors()->assertRedirect(route('portal'));
            $account = app(ModuleAccountRepository::class)->find('getms', session('portal.account.id'));
            $this->assertEqualsCanonicalizing(array_keys($mappings), app(PortalAccess::class)->allowedCardsFor($account));
            $this->get('/')->assertSee($account['scope_label']);
            foreach ($mappings as $source => $id) {
                $response = $this->get('/modules/'.$source)->assertRedirect();
                $this->assertSame(1, preg_match('~/getms-sso/([a-f0-9]{64})$~', $response->headers->get('Location'), $matches));
                require_once base_path('bootstrap/portal-handoff.php');
                $this->assertSame((string) $id, PortalHandoff::consume($matches[1], $source)['user_id']);
            }
            $this->post('/logout');
        }
        $this->assertEquals($snapshots, $this->nativeSnapshots());
    }

    public function test_repeat_import_preserves_passwords_custom_edits_and_removed_assignments(): void
    {
        $users = app(PortalScopedUsers::class);
        $plan = $users->plan();
        $users->provision($plan, self::PASSWORD);
        $id = DB::table('users')->where('username', 'Gateway.TECHNICIAN.NCR')->value('id');
        $hash = Hash::make('Personal-password-after-import!42');
        DB::table('users')->where('id', $id)->update(['password' => $hash, 'name' => 'Edited Name', 'is_active' => false, 'must_change_password' => false]);
        DB::table('portal_module_accounts')->where('user_id', $id)->delete();
        $this->assertSame(['created' => 0, 'preserved' => 6], $users->provision($plan, 'Different-temporary-password!42'));
        $this->assertDatabaseHas('users', ['id' => $id, 'password' => $hash, 'name' => 'Edited Name', 'is_active' => false, 'must_change_password' => false]);
        $this->assertDatabaseMissing('portal_module_accounts', ['user_id' => $id]);
        $this->assertDatabaseCount('users', 6);
    }

    public function test_ambiguous_dealer_matches_do_not_connect_the_wrong_account(): void
    {
        DB::connection('scoped_dealer_concern')->table('branches')->insert(['id' => 3, 'name' => 'Mitsubishi Pasig']);
        $this->native('dealer-concern', 203, ['name' => 'Different Person', 'system_role' => 'dealer_user', 'branch_id' => 3, 'area_id' => 2]);
        $plan = app(PortalScopedUsers::class)->plan();
        $dealer = collect($plan['entries'])->firstWhere('username', 'Gateway.DEALER.mitsubishipasig');
        $this->assertSame(['pms' => 301], $dealer['mappings']);
        $this->assertNotEmpty($plan['warnings']);
    }

    public function test_dry_run_and_inactive_native_users_do_not_create_portal_users(): void
    {
        DB::connection('scoped_dealer_concern')->table('users')->where('id', 102)->update(['account_status' => 'inactive']);
        DB::connection('scoped_pms')->table('users')->where('id', 302)->update(['deleted_at' => now()]);
        $this->artisan('portal:import-scoped-users', ['--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseCount('users', 0);
        $entries = collect(app(PortalScopedUsers::class)->plan()['entries'])->keyBy('username');
        $this->assertFalse($entries->has('Gateway.DEPTSUPPORT.TREASURY'));
        $this->assertFalse($entries->has('Gateway.DEALER.OJmakati'));
    }

    public function test_identity_collision_rolls_back_the_entire_import(): void
    {
        DB::table('users')->insert(['name' => 'Manual user', 'username' => 'Gateway.DEPTSUPPORT.TREASURY', 'email' => 'manual@example.test', 'password' => Hash::make(self::PASSWORD), 'user_type' => 'USER', 'is_active' => true]);
        try {
            $users = app(PortalScopedUsers::class);
            $users->provision($users->plan(), self::PASSWORD);
            $this->fail('The conflicting identity must be rejected.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('already exists outside this import', $error->getMessage());
        }
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('portal_module_accounts', 0);
    }

    public function test_legacy_administrator_role_is_removed_and_accounts_are_consolidated(): void
    {
        $migration = require base_path('database/migrations/2026_10_14_000008_add_scoped_portal_users.php');
        $migration->down();
        $hash = Hash::make(self::PASSWORD);
        foreach (['Gateway.ADMIN' => 'ADMIN', 'Gateway.DEPTHEAD' => 'DEPT HEAD SYSTEM ADMIN', 'Custom.Admin' => 'department_head_system_admin'] as $username => $role) {
            DB::table('users')->insert(['name' => $username, 'username' => $username, 'email' => $username.'@example.test', 'password' => $hash, 'user_type' => $role, 'is_active' => true]);
        }
        $legacyId = DB::table('users')->where('username', 'Gateway.DEPTHEAD')->value('id');
        $adminId = DB::table('users')->where('username', 'Gateway.ADMIN')->value('id');
        DB::table('portal_module_accounts')->insert(['user_id' => $legacyId, 'source' => 'dealer-concern', 'native_user_id' => 999, 'expected_native_user_type' => 'DEPT HEAD SYSTEM ADMIN']);
        $migration->up();
        $this->assertDatabaseMissing('users', ['username' => 'Gateway.DEPTHEAD']);
        $this->assertDatabaseHas('users', ['username' => 'Custom.Admin', 'user_type' => 'ADMIN', 'password' => $hash]);
        $this->assertDatabaseHas('portal_module_accounts', ['user_id' => $adminId, 'source' => 'dealer-concern', 'expected_native_user_type' => 'ADMIN']);
        $this->assertNotContains('DEPT HEAD SYSTEM ADMIN', config('portal.user_roles'));
        $this->assertSame('ADMIN', app(PortalAccess::class)->canonicalRole('department_head_system_admin'));
    }

    private function native(string $source, int $id, array $data): void
    {
        app(ModuleAccountRepository::class)->connection($source)->table('users')->insert($data + [
            'id' => $id, 'email' => $source.'.'.$id.'@native.test', 'password' => Hash::make('Native-only-password!42'),
        ]);
    }

    private function nativeSnapshots(): array
    {
        $snapshots = [];
        foreach (['dealer-concern', 'pms', 'it-asset'] as $source) {
            $snapshots[$source] = app(ModuleAccountRepository::class)->connection($source)->table('users')->orderBy('id')->get();
        }

        return $snapshots;
    }
}
