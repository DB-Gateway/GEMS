<?php

namespace Tests\Feature;

use App\Services\ModuleAccountRepository;
use App\Services\PortalAccess;
use Database\Seeders\PortalModuleAccountSeeder;
use Getms\PortalHandoff;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Tests\TestCase;

class CentralPortalAuthenticationTest extends TestCase
{
    private const PASSWORD = 'Central-password!42';

    private string $centralConnection = 'portal_test_getms';

    private string $linksDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->linksDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'getms_central_links_'.bin2hex(random_bytes(8));
        mkdir($this->linksDirectory, 0700);
        config(['portal.links_directory' => $this->linksDirectory]);

        $database = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true];
        config(['database.connections.'.$this->centralConnection => $database]);
        DB::purge($this->centralConnection);
        Schema::connection($this->centralConnection)->create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('username')->unique();
            $table->string('email')->nullable()->unique();
            $table->string('password');
            $table->string('user_type');
            $table->boolean('is_active')->default(true);
        });
        Schema::connection($this->centralConnection)->create('portal_module_accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('source');
            $table->unsignedBigInteger('native_user_id');
            $table->string('expected_native_user_type');
            $table->string('match_type');
            $table->timestamps();
            $table->unique(['user_id', 'source']);
        });

        $sources = [
            'getms' => [
                'name' => 'Gateway Property',
                'connection' => $this->centralConnection,
                'database' => $database,
                'identifiers' => ['username', 'email'],
                'role_columns' => ['user_type'],
                'login_mode' => 'central',
            ],
        ];

        foreach (['pms', 'gac', 'nvpdi', 'it-asset', 'dealer-concern', 'glps'] as $source) {
            $connection = 'central_test_'.str_replace('-', '_', $source);
            config(['database.connections.'.$connection => $database]);
            DB::purge($connection);
            $sources[$source] = [
                'name' => strtoupper($source).' test accounts',
                'connection' => $connection,
                'database' => $database,
                'identifiers' => in_array($source, ['gac', 'it-asset', 'dealer-concern'], true) ? ['email'] : ['username'],
                'role_columns' => match ($source) {
                    'pms', 'glps' => ['role'],
                    'nvpdi', 'dealer-concern' => ['system_role'],
                    default => ['user_type'],
                },
                'login_mode' => $source === 'nvpdi' ? 'nvpdi' : 'username',
            ];
            Schema::connection($connection)->create('users', function (Blueprint $table) use ($source): void {
                $table->id();
                $table->string('name');
                $table->string(in_array($source, ['gac', 'it-asset', 'dealer-concern'], true) ? 'email' : 'username');
                $table->string('password');
                if ($source === 'it-asset') {
                    $table->boolean('is_admin')->default(false);
                    $table->string('assigned_region')->nullable();
                } else {
                    $table->string(match ($source) {
                        'pms', 'glps' => 'role',
                        'nvpdi', 'dealer-concern' => 'system_role',
                        default => 'user_type',
                    });
                }
                if (in_array($source, ['gac', 'dealer-concern'], true)) {
                    $table->string('account_status')->default('active');
                }
                if ($source === 'nvpdi') {
                    $table->boolean('is_active')->default(true);
                }
                if ($source === 'glps') {
                    $table->string('status')->default('active');
                }
                if ($source === 'pms') {
                    $table->boolean('is_active')->default(true);
                    $table->timestamp('deleted_at')->nullable();
                }
            });
        }

        config(['portal.sources' => $sources]);
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->linksDirectory.DIRECTORY_SEPARATOR.'*.json') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->linksDirectory);

        parent::tearDown();
    }

    public function test_gateway_gm_uses_central_access_and_opens_all_four_mapped_web_systems(): void
    {
        $centralId = $this->centralUser('Gateway.GM', 'GM', 'Gateway GM');
        $nativeIds = [
            'gac' => $this->nativeUser('gac', 'GM', 'gac.gm@example.test', 'GAC-password!42'),
            'dealer-concern' => $this->nativeUser('dealer-concern', 'department_head_system_admin', 'dealer.gm@example.test', 'Dealer-password!42'),
            'nvpdi' => $this->nativeUser('nvpdi', 'gm', 'nvpdi.gm', 'PDI-password!42'),
            'pms' => $this->nativeUser('pms', 'admin', 'pms.gm', 'PMS-password!42'),
        ];
        foreach ($nativeIds as $source => $nativeId) {
            $native = app(ModuleAccountRepository::class)->find($source, $nativeId);
            DB::connection($this->centralConnection)->table('portal_module_accounts')->insert([
                'user_id' => $centralId,
                'source' => $source,
                'native_user_id' => $nativeId,
                'expected_native_user_type' => $native['user_type'],
                'match_type' => $native['user_type'] === 'GM' ? 'exact' : 'fallback',
            ]);
        }

        $this->post('/login', ['identifier' => 'Gateway.GM', 'password' => self::PASSWORD])
            ->assertRedirect(route('portal'));
        $portal = $this->get('/')->assertOk()->assertSee('Gateway GM')->assertSee('GM');
        $this->assertCards($portal, ['gac', 'dealer-concern', 'nvpdi', 'pms']);

        foreach ($nativeIds as $source => $nativeId) {
            $ticket = $this->consumeHandoff($this->get('/modules/'.$source)->assertRedirect(), $source);
            $this->assertSame((string) $nativeId, $ticket['user_id']);
        }

        $this->get('/modules/it-asset')->assertForbidden();
        $this->get('/modules/gac-mobile')->assertForbidden();
        $this->get('/modules/pdi-mobile')->assertForbidden();
    }

    #[DataProviderExternal(PortalAuthenticationTest::class, 'roleAccess')]
    public function test_every_central_role_can_launch_all_explicitly_assigned_web_systems(string $role, array $nativeRoleCards): void
    {
        $expected = config('portal.central_web_cards');
        $centralId = $this->centralUser('Role.Test', $role, 'Role Test User');
        $nativeIds = [];
        foreach (config('portal.central_web_cards') as $source) {
            $nativeId = $this->nativeUser($source, 'ADMIN', $source.'.role@example.test', 'Native-password!42');
            $native = app(ModuleAccountRepository::class)->find($source, $nativeId);
            DB::connection($this->centralConnection)->table('portal_module_accounts')->insert([
                'user_id' => $centralId, 'source' => $source, 'native_user_id' => $nativeId,
                'expected_native_user_type' => $native['user_type'], 'match_type' => 'administrator',
            ]);
            $nativeIds[$source] = $nativeId;
        }
        $this->post('/login', ['identifier' => 'Role.Test', 'password' => self::PASSWORD])->assertRedirect(route('portal'));
        $this->assertCards($this->get('/')->assertOk(), $expected);

        foreach (array_keys(config('portal.cards')) as $source) {
            $response = $this->get('/modules/'.$source);
            if (in_array($source, $expected, true)) {
                $ticket = $this->consumeHandoff($response->assertRedirect(), $source);
                $this->assertSame((string) $nativeIds[$source], $ticket['user_id']);
            } else {
                $response->assertForbidden();
            }
        }
    }

    public function test_operational_roles_can_launch_their_assigned_native_web_accounts(): void
    {
        foreach (['CE SERVICE' => 'gac', 'SECURITY OIC' => 'nvpdi'] as $role => $source) {
            $identifier = 'Operational.'.str_replace(' ', '.', $role);
            $centralId = $this->centralUser($identifier, $role, 'Operational User');
            $nativeId = $this->nativeUser($source, strtolower(str_replace(' ', '_', $role)), $identifier.'.native', 'Native-password!42');
            $native = app(ModuleAccountRepository::class)->find($source, $nativeId);
            DB::connection($this->centralConnection)->table('portal_module_accounts')->insert([
                'user_id' => $centralId, 'source' => $source, 'native_user_id' => $nativeId,
                'expected_native_user_type' => $native['user_type'], 'match_type' => 'administrator',
            ]);
            $this->post('/login', ['identifier' => $identifier, 'password' => self::PASSWORD])->assertRedirect(route('portal'));
            $this->assertCards($this->get('/')->assertOk(), [$source]);
            $ticket = $this->consumeHandoff($this->get('/modules/'.$source)->assertRedirect(), $source);
            $this->assertSame((string) $nativeId, $ticket['user_id']);
            $this->post('/logout')->assertRedirect(route('login'));
        }
    }

    public function test_it_manager_bootstrap_repairs_the_stale_dealer_concern_account_and_launches_all_systems(): void
    {
        $managerId = $this->centralUser('Gateway.ITMANAGER', 'ITMANAGER', 'Gateway IT Manager');
        $staleId = $this->nativeUser('dealer-concern', 'dealer_user', 'old.dealer@example.test', 'Native-password!42');
        $nativeIds = [];
        foreach (config('portal.central_web_cards') as $source) {
            $role = $source === 'dealer-concern' ? 'department_head_system_admin' : 'ADMIN';
            $nativeIds[$source] = $this->nativeUser($source, $role, $source.'.admin@example.test', 'Native-password!42');
        }
        DB::connection($this->centralConnection)->table('portal_module_accounts')->insert([
            'user_id' => $managerId, 'source' => 'dealer-concern', 'native_user_id' => $staleId,
            'expected_native_user_type' => 'ADMIN', 'match_type' => 'fallback',
        ]);
        $this->post('/login', ['identifier' => 'Gateway.ITMANAGER', 'password' => self::PASSWORD])->assertRedirect(route('portal'));
        $this->get('/modules/dealer-concern')->assertForbidden();

        $seeder = app(PortalModuleAccountSeeder::class);
        $seeder->run(app(ModuleAccountRepository::class), app(PortalAccess::class));
        $this->assertCards($this->get('/')->assertOk(), config('portal.central_web_cards'));
        foreach ($nativeIds as $source => $nativeId) {
            $ticket = $this->consumeHandoff($this->get('/modules/'.$source)->assertRedirect(), $source);
            $this->assertSame((string) $nativeId, $ticket['user_id']);
        }
        $mapping = DB::connection($this->centralConnection)->table('portal_module_accounts')
            ->where('user_id', $managerId)->where('source', 'dealer-concern')->first();
        $this->assertSame((string) $nativeIds['dealer-concern'], (string) $mapping->native_user_id);
        $this->assertSame('ADMIN', $mapping->expected_native_user_type);

        $seeder->run(app(ModuleAccountRepository::class), app(PortalAccess::class));
        $this->assertEquals($mapping, DB::connection($this->centralConnection)->table('portal_module_accounts')->where('id', $mapping->id)->first());
    }

    public function test_division_head_bootstrap_maps_a_distinct_native_identity_and_preserves_credentials(): void
    {
        $centralId = $this->centralUser('Gateway.ITDIVISIONHEAD', 'ITDIVISIONHEAD', 'Gateway IT Division Head');
        $adminId = $this->nativeUser('dealer-concern', 'department_head_system_admin', 'admin@example.test', 'Administrator-password!42');
        $headId = $this->nativeUser('dealer-concern', 'it_division_head', 'it.divisionhead@gateway.local', 'Division-head-password!42');
        DB::connection($this->centralConnection)->table('portal_module_accounts')->insert([
            'user_id' => $centralId, 'source' => 'dealer-concern', 'native_user_id' => $adminId,
            'expected_native_user_type' => 'ADMIN', 'match_type' => 'fallback',
        ]);
        foreach (array_diff(config('portal.central_web_cards'), ['dealer-concern']) as $source) {
            $this->nativeUser($source, 'ADMIN', $source.'.admin@example.test', 'Native-password!42');
        }
        $nativeConnection = DB::connection(config('portal.sources.dealer-concern.connection'));
        $hash = $nativeConnection->table('users')->where('id', $headId)->value('password');

        app(PortalModuleAccountSeeder::class)->run(app(ModuleAccountRepository::class), app(PortalAccess::class));
        $this->post('/login', ['identifier' => 'Gateway.ITDIVISIONHEAD', 'password' => self::PASSWORD])->assertRedirect(route('portal'));
        $this->assertCards($this->get('/')->assertOk(), config('portal.central_web_cards'));
        $ticket = $this->consumeHandoff($this->get('/modules/dealer-concern')->assertRedirect(), 'dealer-concern');

        $this->assertSame((string) $headId, $ticket['user_id']);
        $mapping = DB::connection($this->centralConnection)->table('portal_module_accounts')
            ->where('user_id', $centralId)->where('source', 'dealer-concern')->first();
        $this->assertSame('ITDIVISIONHEAD', $mapping->expected_native_user_type);
        $this->assertSame('exact', $mapping->match_type);
        $this->assertSame($hash, $nativeConnection->table('users')->where('id', $headId)->value('password'));
    }

    public function test_division_head_bootstrap_does_not_substitute_a_system_administrator_for_final_signing(): void
    {
        $centralId = $this->centralUser('Gateway.ITDIVISIONHEAD', 'ITDIVISIONHEAD', 'Gateway IT Division Head');
        $this->nativeUser('dealer-concern', 'department_head_system_admin', 'admin@example.test', 'Administrator-password!42');

        app(PortalModuleAccountSeeder::class)->run(app(ModuleAccountRepository::class), app(PortalAccess::class));

        $this->assertNull(DB::connection($this->centralConnection)->table('portal_module_accounts')
            ->where('user_id', $centralId)->where('source', 'dealer-concern')->first());
    }

    public function test_it_manager_bootstrap_preserves_manual_assignments_even_when_their_native_role_changes(): void
    {
        $managerId = $this->centralUser('Gateway.ITMANAGER', 'ITMANAGER', 'Gateway IT Manager');
        $nativeId = $this->nativeUser('dealer-concern', 'department_support', 'support@example.test', 'Native-password!42');
        $this->nativeUser('dealer-concern', 'department_head_system_admin', 'admin@example.test', 'Native-password!42');
        $this->nativeUser('dealer-concern', 'it_supervisor', 'mgmt.it@gateway.local', 'Manager-password!42');
        DB::connection($this->centralConnection)->table('portal_module_accounts')->insert([
            'user_id' => $managerId, 'source' => 'dealer-concern', 'native_user_id' => $nativeId,
            'expected_native_user_type' => 'DEPT SUPPORT', 'match_type' => 'administrator',
        ]);
        $seeder = app(PortalModuleAccountSeeder::class);
        $seeder->run(app(ModuleAccountRepository::class), app(PortalAccess::class));
        $this->post('/login', ['identifier' => 'Gateway.ITMANAGER', 'password' => self::PASSWORD])->assertRedirect(route('portal'));
        $ticket = $this->consumeHandoff($this->get('/modules/dealer-concern')->assertRedirect(), 'dealer-concern');
        $this->assertSame((string) $nativeId, $ticket['user_id']);

        DB::connection(config('portal.sources.dealer-concern.connection'))->table('users')->where('id', $nativeId)->update(['system_role' => 'dealer_user']);
        $seeder->run(app(ModuleAccountRepository::class), app(PortalAccess::class));
        $this->get('/modules/dealer-concern')->assertForbidden();
        $this->assertSame($nativeId, DB::connection($this->centralConnection)->table('portal_module_accounts')
            ->where('user_id', $managerId)->where('source', 'dealer-concern')->value('native_user_id'));
    }

    public function test_it_manager_bootstrap_repairs_admin_fallback_to_native_manager_signing_identity(): void
    {
        $managerId = $this->centralUser('Gateway.ITMANAGER', 'ITMANAGER', 'Gateway IT Manager');
        $adminId = $this->nativeUser('dealer-concern', 'department_head_system_admin', 'admin@example.test', 'Administrator-password!42');
        $nativeManagerId = $this->nativeUser('dealer-concern', 'it_supervisor', 'mgmt.it@gateway.local', 'Existing-manager-password!42');
        $nativeConnection = DB::connection(config('portal.sources.dealer-concern.connection'));
        $hash = $nativeConnection->table('users')->where('id', $nativeManagerId)->value('password');
        DB::connection($this->centralConnection)->table('portal_module_accounts')->insert([
            'user_id' => $managerId, 'source' => 'dealer-concern', 'native_user_id' => $adminId,
            'expected_native_user_type' => 'ADMIN', 'match_type' => 'fallback',
        ]);

        $seeder = app(PortalModuleAccountSeeder::class);
        $seeder->run(app(ModuleAccountRepository::class), app(PortalAccess::class));
        $this->post('/login', ['identifier' => 'Gateway.ITMANAGER', 'password' => self::PASSWORD])->assertRedirect(route('portal'));
        $ticket = $this->consumeHandoff($this->get('/modules/dealer-concern')->assertRedirect(), 'dealer-concern');

        $this->assertSame((string) $nativeManagerId, $ticket['user_id']);
        $this->assertSame('it_supervisor', $nativeConnection->table('users')->where('id', $ticket['user_id'])->value('system_role'));
        $mapping = DB::connection($this->centralConnection)->table('portal_module_accounts')
            ->where('user_id', $managerId)->where('source', 'dealer-concern')->first();
        $this->assertSame('IT SUPERVISOR', $mapping->expected_native_user_type);
        $this->assertSame('exact', $mapping->match_type);
        $this->assertSame($hash, $nativeConnection->table('users')->where('id', $nativeManagerId)->value('password'));
        $this->assertSame(['dealer-concern'], app(PortalAccess::class)->allowedCards('it_supervisor'));

        $seeder->run(app(ModuleAccountRepository::class), app(PortalAccess::class));
        $this->assertEquals($mapping, DB::connection($this->centralConnection)->table('portal_module_accounts')->where('id', $mapping->id)->first());
    }

    public function test_it_manager_bootstrap_does_not_use_an_inactive_dealer_concern_administrator(): void
    {
        $managerId = $this->centralUser('Gateway.ITMANAGER', 'ITMANAGER', 'Gateway IT Manager');
        $staleId = $this->nativeUser('dealer-concern', 'dealer_user', 'old.dealer@example.test', 'Native-password!42');
        $administratorId = $this->nativeUser('dealer-concern', 'department_head_system_admin', 'inactive.admin@example.test', 'Native-password!42');
        DB::connection(config('portal.sources.dealer-concern.connection'))->table('users')->where('id', $administratorId)->update(['account_status' => 'inactive']);
        DB::connection($this->centralConnection)->table('portal_module_accounts')->insert([
            'user_id' => $managerId, 'source' => 'dealer-concern', 'native_user_id' => $staleId,
            'expected_native_user_type' => 'ADMIN', 'match_type' => 'fallback',
        ]);
        app(PortalModuleAccountSeeder::class)->run(app(ModuleAccountRepository::class), app(PortalAccess::class));
        $this->post('/login', ['identifier' => 'Gateway.ITMANAGER', 'password' => self::PASSWORD])->assertRedirect(route('portal'));
        $this->get('/modules/dealer-concern')->assertForbidden();
    }

    public function test_changed_or_inactive_central_user_ends_the_portal_session(): void
    {
        $id = $this->centralUser('Gateway.GM', 'GM', 'Gateway GM');
        $this->post('/login', ['identifier' => 'Gateway.GM', 'password' => self::PASSWORD])
            ->assertRedirect(route('portal'));

        DB::connection($this->centralConnection)->table('users')->where('id', $id)
            ->update(['password' => Hash::make('Changed-password!42')]);
        $this->get('/')->assertRedirect(route('login'));

        DB::connection($this->centralConnection)->table('users')->where('id', $id)
            ->update(['password' => Hash::make(self::PASSWORD), 'is_active' => false]);
        $this->post('/login', ['identifier' => 'Gateway.GM', 'password' => self::PASSWORD])
            ->assertSessionHasErrors('identifier');
    }

    public function test_central_admin_is_restricted_to_web_systems_even_on_direct_mobile_routes(): void
    {
        $this->centralUser('Gateway.ADMIN', 'ADMIN', 'Gateway Administrator');
        $this->post('/login', ['identifier' => 'Gateway.ADMIN', 'password' => self::PASSWORD])
            ->assertRedirect(route('portal'));

        $portal = $this->get('/')->assertOk();
        $this->assertCards($portal, []);
        foreach (['gac-mobile', 'pdi-mobile'] as $slug) {
            $this->get('/modules/'.$slug)->assertForbidden();
            $this->get('/mobile/'.$slug.'/open')->assertForbidden();
            $this->get('/mobile/'.$slug.'/download')->assertForbidden();
        }
    }

    public function test_changed_native_mapping_never_prompts_a_central_user_for_module_credentials(): void
    {
        $centralId = $this->centralUser('Gateway.GM', 'GM', 'Gateway GM');
        $nativeId = $this->nativeUser('gac', 'GM', 'mapped.gm@example.test', 'Native-password!42');
        DB::connection($this->centralConnection)->table('portal_module_accounts')->insert([
            'user_id' => $centralId,
            'source' => 'gac',
            'native_user_id' => $nativeId,
            'expected_native_user_type' => 'GM',
            'match_type' => 'exact',
        ]);
        $this->post('/login', ['identifier' => 'Gateway.GM', 'password' => self::PASSWORD])
            ->assertRedirect(route('portal'));

        DB::connection(config('portal.sources.gac.connection'))->table('users')->where('id', $nativeId)
            ->update(['user_type' => 'BOM']);

        $this->get('/modules/gac')->assertForbidden();
        $this->get('/')->assertOk()
            ->assertDontSee('<h2>'.e(config('portal.cards.gac.title')).'</h2>', false);
        $this->get('/modules/gac/connect')->assertNotFound();
    }

    private function centralUser(string $username, string $role, string $name): int
    {
        return DB::connection($this->centralConnection)->table('users')->insertGetId([
            'name' => $name,
            'username' => $username,
            'email' => strtolower($username).'@gateway.test',
            'password' => Hash::make(self::PASSWORD),
            'user_type' => $role,
            'is_active' => true,
        ]);
    }

    private function nativeUser(string $source, string $role, string $identifier, string $password): int
    {
        $values = [
            'name' => strtoupper($source).' Native User',
            in_array($source, ['gac', 'it-asset', 'dealer-concern'], true) ? 'email' : 'username' => $identifier,
            'password' => Hash::make($password),
        ];
        if ($source === 'it-asset') {
            $values['is_admin'] = $role === 'ADMIN';
            $values['assigned_region'] = $role === 'ADMIN' ? null : 'NCR';
        } else {
            $values[match ($source) {
                'pms', 'glps' => 'role',
                'nvpdi', 'dealer-concern' => 'system_role',
                default => 'user_type',
            }] = $role;
        }

        return DB::connection(config('portal.sources.'.$source.'.connection'))->table('users')->insertGetId($values);
    }

    private function consumeHandoff(TestResponse $response, string $source): array
    {
        $this->assertSame(1, preg_match('~/getms-sso/([a-f0-9]{64})$~', $response->headers->get('Location'), $matches));
        require_once base_path('bootstrap/portal-handoff.php');
        $ticket = PortalHandoff::consume($matches[1], $source);
        $this->assertIsArray($ticket);

        return $ticket;
    }

    private function assertCards(TestResponse $response, array $expected): void
    {
        foreach (array_keys(config('portal.cards')) as $slug) {
            $heading = '<h2>'.e(config('portal.cards.'.$slug.'.title')).'</h2>';
            in_array($slug, $expected, true)
                ? $response->assertSee($heading, false)
                : $response->assertDontSee($heading, false);
        }
    }
}
