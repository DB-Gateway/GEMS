<?php

namespace Tests\Feature;

use App\Services\ModuleAccountRepository;
use App\Services\PortalAccess;
use Getms\PortalHandoff;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class GlpsPortalIntegrationTest extends TestCase
{
    private const PASSWORD = 'Existing-GLPS-password!42';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $sources = [];
        foreach (['getms', 'glps'] as $source) {
            $connection = 'glps_integration_'.$source;
            config(['database.connections.'.$connection => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
            ]]);
            DB::purge($connection);
            $sources[$source] = [
                'name' => strtoupper($source), 'connection' => $connection,
                'identifiers' => ['username', 'email'],
                'role_columns' => [$source === 'glps' ? 'role' : 'user_type'],
            ];
            Schema::connection($connection)->create('users', function (Blueprint $table) use ($source): void {
                $table->id();
                $table->string('name');
                $table->string('username');
                $table->string('email');
                $table->string('password');
                if ($source === 'glps') {
                    $table->string('role');
                    $table->string('status')->default('active');
                    $table->string('region')->nullable();
                    $table->string('brand')->nullable();
                    $table->string('branch')->nullable();
                } else {
                    $table->string('user_type');
                    $table->boolean('is_active')->default(true);
                }
            });
        }
        config(['portal.sources' => $sources]);
        Schema::connection('glps_integration_getms')->create('portal_module_accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('source');
            $table->unsignedBigInteger('native_user_id');
            $table->string('expected_native_user_type');
        });
    }

    public function test_native_glps_dealer_uses_existing_credentials_and_launches_only_glps_on_the_current_host(): void
    {
        $id = $this->user('glps', 'Dealer.Existing', 'Dealers', [
            'region' => 'NCR', 'brand' => 'MG', 'branch' => 'Quezon Avenue',
        ]);
        $before = DB::connection('glps_integration_glps')->table('users')->find($id);
        $this->post('/login', ['identifier' => 'dealer.existing@example.test', 'password' => self::PASSWORD])
            ->assertRedirect(route('portal'));
        $this->get('/')->assertOk()->assertSee('Gateway LTO Processing System')
            ->assertSee('NCR')->assertSee('Quezon Avenue');
        foreach (array_diff(config('portal.central_web_cards'), ['glps']) as $card) {
            $this->get('/modules/'.$card)->assertForbidden();
        }
        config([
            'app.url' => 'http://127.0.0.1:8004',
            'portal.cards.glps.url' => 'http://127.0.0.1:8004/modules/GLPS/public',
        ]);
        $response = $this->get('http://10.0.20.100:8004/modules/glps')->assertRedirect();
        $this->assertStringStartsWith('http://10.0.20.100:8004/modules/GLPS/public/getms-sso/', $response->headers->get('Location'));
        $ticket = basename($response->headers->get('Location'));
        require_once base_path('bootstrap/portal-handoff.php');
        $this->assertSame((string) $id, PortalHandoff::consume($ticket, 'glps')['user_id']);
        $this->assertNull(PortalHandoff::consume($ticket, 'glps'));
        $this->assertEquals($before, DB::connection('glps_integration_glps')->table('users')->find($id));
    }

    public function test_disabling_glps_account_blocks_authentication_mappings_and_existing_portal_sessions(): void
    {
        $id = $this->user('glps', 'LTO.Existing', 'LTO Staff');
        $repository = app(ModuleAccountRepository::class);
        $account = $repository->find('glps', $id);
        $this->post('/login', ['identifier' => 'LTO.Existing', 'password' => self::PASSWORD])->assertRedirect(route('portal'));
        DB::connection('glps_integration_glps')->table('users')->where('id', $id)->update(['status' => 'inactive']);
        $this->assertNull($repository->find('glps', $id));
        $this->assertSame([], $repository->activeAccounts('glps'));
        $this->assertSame([], $repository->findByCanonicalRole('glps', 'LTO STAFF'));
        $this->assertFalse($repository->verifyPassword($account, self::PASSWORD));
        $this->assertSame([], $repository->authenticate('LTO.Existing', self::PASSWORD, 'glps')['accounts']);
        $this->get('/modules/glps')->assertRedirect(route('login'));
    }

    public function test_central_dealer_requires_an_explicit_glps_assignment_and_keeps_its_exact_native_identity(): void
    {
        $centralId = $this->user('getms', 'Gateway.Dealer', 'DEALER');
        $this->user('glps', 'Other.Dealer', 'Dealers');
        $nativeId = $this->user('glps', 'Assigned.Dealer', 'Dealers');
        $this->post('/login', ['identifier' => 'Gateway.Dealer', 'password' => self::PASSWORD])->assertRedirect(route('portal'));
        $this->get('/modules/glps')->assertForbidden();
        DB::connection('glps_integration_getms')->table('portal_module_accounts')->insert([
            'user_id' => $centralId, 'source' => 'glps', 'native_user_id' => $nativeId,
            'expected_native_user_type' => 'DEALER',
        ]);
        $response = $this->get('/modules/glps')->assertRedirect();
        require_once base_path('bootstrap/portal-handoff.php');
        $this->assertSame((string) $nativeId, PortalHandoff::consume(basename($response->headers->get('Location')), 'glps')['user_id']);
        DB::connection('glps_integration_glps')->table('users')->where('id', $nativeId)->update(['role' => 'LTO Admin']);
        $this->get('/modules/glps')->assertForbidden();
    }

    public function test_central_administrator_fallback_uses_an_active_glps_it_admin(): void
    {
        $this->user('getms', 'Gateway.ADMIN', 'ADMIN');
        $this->user('glps', 'Inactive.Admin', 'ITAdmin', ['status' => 'inactive']);
        $id = $this->user('glps', 'Existing.Admin', 'ITAdmin');
        $this->post('/login', ['identifier' => 'Gateway.ADMIN', 'password' => self::PASSWORD])->assertRedirect(route('portal'));
        $response = $this->get('/modules/glps')->assertRedirect();
        require_once base_path('bootstrap/portal-handoff.php');
        $this->assertSame((string) $id, PortalHandoff::consume(basename($response->headers->get('Location')), 'glps')['user_id']);
    }

    public function test_native_lto_roles_keep_module_access_and_distinct_roles(): void
    {
        $access = app(PortalAccess::class);
        foreach (['ITAdmin' => 'ADMIN', 'Dealers' => 'DEALER', 'LTO Manager' => 'LTO SUPERVISOR',
            'LTO Supervisor' => 'LTO SUPERVISOR', 'LTO Staff' => 'LTO STAFF', 'LTO Admin' => 'LTO ADMIN', 'GM' => 'GM'] as $native => $canonical) {
            $id = $this->user('glps', 'User.'.$canonical, $native);
            $account = app(ModuleAccountRepository::class)->find('glps', $id);
            $this->assertSame($canonical, $account['user_type']);
            $this->assertSame(['glps'], $access->allowedCardsFor($account));
        }
        $this->assertNotContains('glps', $access->allowedCards('GRM'));
        $this->assertNotContains('glps', $access->allowedCards('BOM'));
        $this->assertFalse($access->isAdministrator(['source' => 'glps', 'user_type' => 'ADMIN']));
    }

    private function user(string $source, string $username, string $role, array $extra = []): int
    {
        return DB::connection('glps_integration_'.$source)->table('users')->insertGetId(array_merge([
            'name' => $username, 'username' => $username, 'email' => strtolower($username).'@example.test',
            'password' => Hash::make(self::PASSWORD), $source === 'glps' ? 'role' : 'user_type' => $role,
        ], $extra));
    }
}
