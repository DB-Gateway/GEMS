<?php

namespace Tests\Feature;

use App\Services\ModuleAccountRepository;
use App\Services\PortalAccess;
use Database\Seeders\PortalModuleAccountSeeder;
use DOMDocument;
use DOMXPath;
use Getms\PortalHandoff;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PortalUserManagementTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_PASSWORD = 'Administrator-password!42';

    private const USER_PASSWORD = 'Portal-user-password!42';

    private int $adminId;

    private int $userId;

    private int $nativeId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $database = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true];
        config(['database.connections.management_native' => $database]);
        DB::purge('management_native');
        Schema::connection('management_native')->create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->string('user_type');
            $table->boolean('is_active')->default(true);
        });
        config(['portal.sources' => [
            'getms' => ['name' => 'Gateway Property', 'connection' => 'sqlite', 'identifiers' => ['username', 'email'], 'role_columns' => ['user_type']],
            'it-asset' => ['name' => 'IT Inventory', 'connection' => 'management_native', 'identifiers' => ['email'], 'role_columns' => ['user_type']],
        ]]);
        $this->adminId = $this->centralUser('Gateway.ADMIN', 'ADMIN', self::ADMIN_PASSWORD);
        $this->userId = $this->centralUser('Test.Technician', 'TECHNICIAN USERS', self::USER_PASSWORD);
        $this->nativeId = DB::connection('management_native')->table('users')->insertGetId([
            'name' => 'Assigned Module Technician', 'email' => 'technician@native.test',
            'password' => Hash::make('Native-only-password!42'), 'user_type' => 'TECHNICIAN USERS',
        ]);
    }

    public function test_only_the_central_administrator_can_access_every_management_route(): void
    {
        $this->get('/admin/users')->assertRedirect(route('login'));
        $this->login($this->userId);
        $this->get('/')->assertDontSee('User Management');
        foreach ($this->protectedActions() as [$method, $uri, $data]) {
            $this->{$method}($uri, $data)->assertForbidden();
        }
        $this->get('/admin/users')->assertForbidden();

        DB::connection('management_native')->table('users')->where('id', $this->nativeId)->update(['user_type' => 'ADMIN']);
        $native = app(ModuleAccountRepository::class)->find('it-asset', $this->nativeId);
        $this->withSession(['portal.account' => $this->sessionAccount($native)]);
        $this->get('/admin/users')->assertForbidden();
    }

    public function test_workspace_tabs_are_removed_and_admin_management_is_only_in_the_profile_dropdown(): void
    {
        $this->login($this->userId);
        $this->get('/')->assertOk()->assertDontSee('portal-tabs')->assertDontSee('User Management');

        $this->login($this->adminId);
        $portal = $this->get('/')->assertOk()->assertDontSee('portal-tabs');
        $html = $portal->getContent();
        preg_match('/<details class="profile".*?<\/details>/s', $html, $profile);
        $this->assertStringContainsString('href="'.route('admin.users.index').'"', $profile[0]);
        $this->assertSame(1, substr_count($html, 'User Management'));
        $this->get('/admin/users')->assertOk()->assertDontSee('portal-tabs');
        $this->post('/admin/users/'.$this->userId.'/read', ['admin_password' => self::ADMIN_PASSWORD])
            ->assertOk()->assertDontSee('portal-tabs');
        $this->assertFileDoesNotExist(resource_path('views/partials/portal-tabs.blade.php'));
    }

    public function test_administrator_password_fields_exist_only_in_one_modal_on_all_management_screens(): void
    {
        $this->login($this->adminId);
        $responses = [
            $this->get('/admin/users')->assertOk(),
            $this->post('/admin/users/read', ['admin_password' => self::ADMIN_PASSWORD])->assertOk(),
            $this->post('/admin/users/'.$this->userId.'/read', ['admin_password' => self::ADMIN_PASSWORD])->assertOk(),
        ];
        foreach ($responses as $response) {
            $document = new DOMDocument;
            $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($document);
            $this->assertSame(1, $xpath->query('//dialog[@data-admin-confirm-dialog]')->length);
            $this->assertSame(1, $xpath->query('//input[@name="admin_password"]')->length);
            $this->assertSame(1, $xpath->query('//dialog[@data-admin-confirm-dialog]//input[@name="admin_password"]')->length);
            $this->assertSame(0, $xpath->query('//main//input[@name="admin_password"]')->length);
            foreach ($xpath->query('//main//form') as $form) {
                $this->assertTrue($form->hasAttribute('data-admin-confirm'));
            }
        }
    }

    public function test_modal_password_check_authenticates_only_the_current_request(): void
    {
        $this->login($this->userId);
        $this->postJson('/admin/password/confirm', ['admin_password' => self::ADMIN_PASSWORD])->assertForbidden();
        $this->login($this->adminId);
        $this->postJson('/admin/password/confirm', ['admin_password' => 'Wrong-password!42'])
            ->assertUnprocessable()->assertJsonValidationErrors('admin_password');
        $this->postJson('/admin/password/confirm', ['admin_password' => self::ADMIN_PASSWORD])
            ->assertOk()->assertExactJson(['confirmed' => true])->assertHeader('Cache-Control', 'no-store, private');
        $this->assertFalse(DB::table('portal_admin_audits')->exists());
        $this->post('/admin/users/read')->assertSessionHasErrors('admin_password');
        $this->assertStringNotContainsString(self::ADMIN_PASSWORD, json_encode(session()->all()));
    }

    public function test_password_is_required_for_all_reads_mutations_and_reviews_without_being_flashed(): void
    {
        $this->login($this->adminId);
        $this->get('/admin/users')->assertOk()->assertDontSee('Test.Technician');
        foreach ($this->protectedActions() as [$method, $uri, $data]) {
            $this->{$method}($uri, $data + ['admin_password' => 'Wrong-admin-password!42'])->assertSessionHasErrors('admin_password');
        }
        $this->assertFalse(DB::table('portal_admin_audits')->exists());
        $this->assertSame(2, DB::table('users')->count());
        $this->assertNull(session('_old_input.admin_password'));
        $this->assertStringNotContainsString('Wrong-admin-password!42', json_encode(session()->all()));
    }

    public function test_read_returns_safe_user_records_and_does_not_unlock_the_next_action(): void
    {
        $this->login($this->adminId);
        $storedHash = DB::table('users')->where('id', $this->userId)->value('password');
        $this->post('/admin/users/read', ['tab' => 'users', 'admin_password' => self::ADMIN_PASSWORD])
            ->assertOk()->assertSee('Test.Technician')->assertDontSee($storedHash)
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->post('/admin/users/'.$this->userId.'/read')->assertSessionHasErrors('admin_password');
        $this->assertDatabaseHas('portal_admin_audits', ['action' => 'users.read', 'administrator_id' => $this->adminId]);
    }

    public function test_directory_displays_the_connected_database_without_reading_users_or_exposing_sqlite_paths(): void
    {
        $this->login($this->adminId);
        $this->get('/admin/users')->assertOk()
            ->assertViewHas('databaseName', DB::connection('sqlite')->getDatabaseName())
            ->assertViewHas('users', null)
            ->assertViewHas('summary', ['total' => 2, 'active' => 2, 'inactive' => 0, 'password_changes' => 0]);

        $connection = DB::connection('sqlite');
        $originalName = $connection->getDatabaseName();
        try {
            $connection->setDatabaseName('C:\\private\\tenant\\portal-users.sqlite');
            $this->get('/admin/users')->assertOk()
                ->assertViewHas('databaseName', 'portal-users.sqlite')
                ->assertDontSee('C:\\private\\tenant');
        } finally {
            $connection->setDatabaseName($originalName);
        }
        $this->assertFalse(DB::table('portal_admin_audits')->exists());
    }

    public function test_confirmed_directory_pagination_is_ordered_and_clamps_pages_after_the_last_result(): void
    {
        for ($index = 1; $index <= 24; $index++) {
            $this->centralUser(sprintf('Directory.%03d', $index), 'USER', self::USER_PASSWORD);
        }
        $this->login($this->adminId);
        $data = ['admin_password' => self::ADMIN_PASSWORD];
        $first = $this->post('/admin/users/read', $data)->assertOk()
            ->assertViewHas('page', 1)->assertViewHas('lastPage', 3)->assertViewHas('total', 26);
        $this->assertCount(10, $first->viewData('users'));
        $this->assertSame('Directory.001', $first->viewData('users')->first()->name);

        $second = $this->post('/admin/users/read', $data + ['page' => 2])->assertOk();
        $this->assertCount(10, $second->viewData('users'));
        $this->assertEmpty(array_intersect(
            $first->viewData('users')->pluck('id')->all(),
            $second->viewData('users')->pluck('id')->all()
        ));
        $third = $this->post('/admin/users/read', $data + ['page' => 3])->assertOk();
        $this->assertCount(6, $third->viewData('users'));
        $last = $this->post('/admin/users/read', $data + ['page' => 100000])->assertOk()
            ->assertViewHas('page', 3)->assertViewHas('lastPage', 3);
        $this->assertSame($third->viewData('users')->pluck('id')->all(), $last->viewData('users')->pluck('id')->all());
    }

    public function test_summary_cards_are_visible_before_reading_and_filter_accounts_after_confirmation(): void
    {
        DB::table('users')->where('id', $this->userId)->update(['is_active' => false, 'must_change_password' => true]);
        $pending = $this->centralUser('Pending.Password.User', 'USER', self::USER_PASSWORD);
        DB::table('users')->where('id', $pending)->update(['must_change_password' => true]);
        $summary = ['total' => 3, 'active' => 2, 'inactive' => 1, 'password_changes' => 2];
        $this->login($this->adminId);
        $this->get('/admin/users')->assertOk()->assertViewHas('summary', $summary)
            ->assertViewHas('users', null)->assertSee('management-summary-grid')->assertDontSee('Pending.Password.User');
        foreach ([
            'all' => [$this->adminId, $this->userId, $pending],
            'active' => [$this->adminId, $pending],
            'inactive' => [$this->userId],
            'password_changes' => [$this->userId, $pending],
        ] as $filter => $expected) {
            $this->post('/admin/users/read', ['filter' => $filter])->assertSessionHasErrors('admin_password');
            $response = $this->post('/admin/users/read', ['filter' => $filter, 'admin_password' => self::ADMIN_PASSWORD])
                ->assertOk()->assertViewHas('summary', $summary)->assertViewHas('filter', $filter);
            $this->assertEqualsCanonicalizing($expected, $response->viewData('users')->pluck('id')->all());
        }
        $this->post('/admin/users/read', ['filter' => 'invalid', 'admin_password' => self::ADMIN_PASSWORD])
            ->assertSessionHasErrors('filter');
    }

    public function test_filtered_pagination_keeps_search_and_user_rows_open_the_confirmed_read(): void
    {
        for ($index = 1; $index <= 13; $index++) {
            $id = $this->centralUser(sprintf('Filtered.User.%02d', $index), 'USER', self::USER_PASSWORD);
            if ($index === 13) {
                DB::table('users')->where('id', $id)->update(['is_active' => false]);
            }
        }
        $this->login($this->adminId);
        $response = $this->post('/admin/users/read', [
            'filter' => 'active', 'search' => 'Filtered.User', 'page' => 2, 'admin_password' => self::ADMIN_PASSWORD,
        ])->assertOk()->assertViewHas('total', 12)->assertViewHas('perPage', 10)->assertViewHas('lastPage', 2);
        $this->assertCount(2, $response->viewData('users'));
        $document = new DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $forms = $xpath->query('//nav//form[contains(@class,"management-pagination-form")]');
        $this->assertSame(2, $forms->length);
        foreach ($forms as $form) {
            $this->assertSame(route('admin.users.read').'#user-results', $form->getAttribute('action'));
            $this->assertSame('active', $xpath->query('.//input[@name="filter"]', $form)->item(0)->getAttribute('value'));
            $this->assertSame('Filtered.User', $xpath->query('.//input[@name="search"]', $form)->item(0)->getAttribute('value'));
        }
        foreach ($response->viewData('users') as $user) {
            $form = $xpath->query('//form[@id="manage-user-'.$user->id.'"]')->item(0);
            $this->assertSame(route('admin.users.show', ['user' => $user->id]), $form->getAttribute('action'));
            $this->assertTrue($form->hasAttribute('data-admin-confirm'));
            $this->assertSame(1, $xpath->query('//button[@form="manage-user-'.$user->id.'"]')->length);
        }
    }

    public function test_directory_search_fetches_names_and_scopes_while_summary_counts_all_portal_users(): void
    {
        DB::table('users')->where('id', $this->userId)->update([
            'name' => 'Regional Fleet Coordinator', 'scope_label' => 'Visayas Fleet',
            'is_active' => false, 'must_change_password' => true,
        ]);
        $this->centralUser('Another.User', 'USER', self::USER_PASSWORD);
        $this->login($this->adminId);
        foreach (['Visayas Fleet', 'Regional Fleet Coordinator'] as $search) {
            $response = $this->post('/admin/users/read', ['search' => $search, 'admin_password' => self::ADMIN_PASSWORD])
                ->assertOk()->assertViewHas('total', 1)
                ->assertViewHas('summary', ['total' => 3, 'active' => 2, 'inactive' => 1, 'password_changes' => 1]);
            $this->assertSame([$this->userId], $response->viewData('users')->pluck('id')->all());
        }
        $empty = $this->post('/admin/users/read', [
            'search' => 'No matching portal account', 'page' => 9, 'admin_password' => self::ADMIN_PASSWORD,
        ])->assertOk()->assertViewHas('total', 0)->assertViewHas('page', 1)->assertViewHas('lastPage', 1);
        $this->assertCount(0, $empty->viewData('users'));
    }

    public function test_admin_can_create_read_update_and_delete_a_portal_user_with_audit_entries(): void
    {
        $this->login($this->adminId);
        $data = $this->userData('Created.User') + ['admin_password' => self::ADMIN_PASSWORD];
        $this->post('/admin/users', $data)->assertRedirect(route('admin.users.index'));
        $id = DB::table('users')->where('username', 'Created.User')->value('id');
        $this->assertTrue(Hash::check(self::USER_PASSWORD, DB::table('users')->where('id', $id)->value('password')));
        $version = $this->readUser($id);
        $this->put('/admin/users/'.$id, array_replace($data, ['name' => 'Updated User', 'version' => $version, 'password' => '', 'password_confirmation' => '']))
            ->assertRedirect(route('admin.users.index'));
        $this->assertDatabaseHas('users', ['id' => $id, 'name' => 'Updated User']);
        $this->delete('/admin/users/'.$id, ['version' => $this->readUser($id), 'admin_password' => self::ADMIN_PASSWORD])
            ->assertRedirect(route('admin.users.index'));
        $this->assertDatabaseMissing('users', ['id' => $id]);
        foreach (['user.create', 'user.read', 'user.update', 'user.delete'] as $action) {
            $this->assertDatabaseHas('portal_admin_audits', ['action' => $action, 'subject_id' => (string) $id]);
        }
    }

    public function test_validation_protects_credentials_and_rejects_duplicate_case_insensitive_identity(): void
    {
        $this->login($this->adminId);
        $this->post('/admin/users', $this->userData('gateway.admin') + ['admin_password' => self::ADMIN_PASSWORD])
            ->assertSessionHasErrors('username')->assertRedirect(route('admin.users.index'));
        $this->post('/admin/users', array_replace($this->userData('New.User'), ['password_confirmation' => 'Different-password!42', 'admin_password' => self::ADMIN_PASSWORD]))
            ->assertSessionHasErrors('password');
        foreach (['password', 'password_confirmation', 'admin_password'] as $field) {
            $this->assertNull(session('_old_input.'.$field));
        }
        $this->assertStringNotContainsString(self::ADMIN_PASSWORD, json_encode(session()->all()));
        $this->assertStringNotContainsString(self::USER_PASSWORD, json_encode(session()->all()));
    }

    public function test_admin_cannot_delete_disable_or_demote_their_own_account(): void
    {
        $this->login($this->adminId);
        $version = $this->readUser($this->adminId);
        $this->delete('/admin/users/'.$this->adminId, ['version' => $version, 'admin_password' => self::ADMIN_PASSWORD])->assertStatus(422);
        foreach ([['is_active' => 0, 'user_type' => 'ADMIN'], ['is_active' => 1, 'user_type' => 'USER']] as $change) {
            $this->put('/admin/users/'.$this->adminId, array_replace($this->userData('Gateway.ADMIN'), $change,
                ['version' => $version, 'admin_password' => self::ADMIN_PASSWORD, 'password' => '', 'password_confirmation' => '']))
                ->assertSessionHasErrors('user_type');
        }
        $this->assertDatabaseHas('users', ['id' => $this->adminId, 'user_type' => 'ADMIN', 'is_active' => true]);
    }

    public function test_stale_user_changes_and_get_read_bypasses_are_rejected(): void
    {
        $this->login($this->adminId);
        $version = $this->readUser($this->userId);
        DB::table('users')->where('id', $this->userId)->update(['name' => 'Changed by another admin']);
        $this->put('/admin/users/'.$this->userId, $this->userData('Test.Technician') + ['version' => $version, 'admin_password' => self::ADMIN_PASSWORD])
            ->assertSessionHasErrors('version');
        $this->get('/admin/users/'.$this->userId.'/read')->assertStatus(405);
    }

    public function test_module_assignments_require_password_and_only_use_existing_permitted_accounts(): void
    {
        DB::table('users')->where('id', $this->userId)->update(['user_type' => 'TECHNICIAN USERS']);
        $this->login($this->adminId);
        $version = $this->readUser($this->userId);
        $this->post('/admin/users/'.$this->userId.'/connections', ['source' => 'it-asset', 'native_user_id' => $this->nativeId,
            'version' => $version, 'admin_password' => self::ADMIN_PASSWORD])->assertRedirect();
        $this->assertDatabaseHas('portal_module_accounts', ['user_id' => $this->userId, 'source' => 'it-asset', 'native_user_id' => $this->nativeId]);
        $this->delete('/admin/users/'.$this->userId.'/connections/it-asset', ['version' => $version, 'admin_password' => self::ADMIN_PASSWORD])->assertRedirect();
        $this->assertDatabaseMissing('portal_module_accounts', ['user_id' => $this->userId, 'source' => 'it-asset']);
    }

    public function test_password_confirmation_is_throttled_and_administrator_password_changes_end_the_session(): void
    {
        $this->login($this->adminId);
        for ($i = 0; $i < 5; $i++) {
            $this->post('/admin/users/read', ['tab' => 'users', 'admin_password' => 'Wrong-password!42'])->assertSessionHasErrors('admin_password');
        }
        $response = $this->post('/admin/users/read', ['tab' => 'users', 'admin_password' => self::ADMIN_PASSWORD]);
        $response->assertSessionHasErrors('admin_password');
        $this->assertStringContainsString('Too many password attempts', session('errors')->first('admin_password'));
        DB::table('users')->where('id', $this->adminId)->update(['password' => Hash::make('Changed-admin-password!42')]);
        $this->get('/admin/users')->assertRedirect(route('login'));
    }

    public function test_a_module_users_password_cannot_confirm_an_administrator_action(): void
    {
        $this->login($this->adminId);
        $this->post('/admin/users/read', ['tab' => 'users', 'admin_password' => self::USER_PASSWORD])
            ->assertSessionHasErrors('admin_password');
        $this->assertFalse(DB::table('portal_admin_audits')->exists());
    }

    public function test_administrator_assignments_control_visible_cards_and_direct_launch_access(): void
    {
        $this->login($this->userId);
        $this->get('/')->assertOk()->assertDontSee('<h2>'.e(config('portal.cards.it-asset.title')).'</h2>', false);
        $this->get('/modules/it-asset')->assertForbidden();
        $userSession = session('portal.account');
        $this->login($this->adminId);
        $version = $this->readUser($this->userId);
        $data = ['source' => 'it-asset', 'native_user_id' => $this->nativeId, 'version' => $version];
        $this->post('/admin/users/'.$this->userId.'/connections', $data)->assertSessionHasErrors('admin_password');
        $this->post('/admin/users/'.$this->userId.'/connections', $data + ['admin_password' => self::ADMIN_PASSWORD])->assertRedirect();
        $this->withSession(['portal.account' => $userSession]);
        $portal = $this->get('/')->assertOk()->assertSee('<h2>'.e(config('portal.cards.it-asset.title')).'</h2>', false);
        foreach (['pms', 'gac', 'nvpdi', 'dealer-concern'] as $slug) {
            $portal->assertDontSee('<h2>'.e(config('portal.cards.'.$slug.'.title')).'</h2>', false);
            $this->get('/modules/'.$slug)->assertForbidden();
        }
        $launch = $this->get('/modules/it-asset')->assertRedirect();
        preg_match('~/getms-sso/([a-f0-9]{64})$~', $launch->headers->get('Location'), $matches);
        require_once base_path('bootstrap/portal-handoff.php');
        $ticket = PortalHandoff::consume($matches[1], 'it-asset');
        $this->assertSame((string) $this->nativeId, $ticket['user_id']);
        $this->assertDatabaseHas('users', ['id' => $this->userId, 'user_type' => 'TECHNICIAN USERS']);
        $this->login($this->adminId);
        $this->delete('/admin/users/'.$this->userId.'/connections/it-asset', ['version' => $version, 'admin_password' => self::ADMIN_PASSWORD])->assertRedirect();
        $this->withSession(['portal.account' => $userSession, 'portal.verified' => [app(ModuleAccountRepository::class)->find('it-asset', $this->nativeId)]]);
        $this->get('/')->assertOk()->assertDontSee('<h2>'.e(config('portal.cards.it-asset.title')).'</h2>', false);
        $this->get('/modules/it-asset')->assertForbidden();
    }

    public function test_broad_roles_do_not_make_unassigned_cards_visible_even_to_an_administrator(): void
    {
        foreach (['ADMIN', 'GM', 'GRM', 'BOM', 'DEPT HEAD SYSTEM ADMIN', 'ITMANAGER', 'ITDIVISIONHEAD'] as $role) {
            $id = $this->centralUser('Unassigned.'.str_replace(' ', '.', $role), $role, self::USER_PASSWORD);
            $this->login($id);
            $portal = $this->get('/')->assertOk()->assertSee('No systems assigned');
            foreach (array_keys(config('portal.cards')) as $slug) {
                $portal->assertDontSee('<h2>'.e(config('portal.cards.'.$slug.'.title')).'</h2>', false);
                $this->get('/modules/'.$slug)->assertForbidden();
            }
        }
    }

    public function test_invalid_or_changed_native_accounts_cannot_grant_visible_cards(): void
    {
        $this->login($this->adminId);
        $data = ['source' => 'it-asset', 'version' => $this->readUser($this->userId), 'admin_password' => self::ADMIN_PASSWORD];
        $this->post('/admin/users/'.$this->userId.'/connections', $data + ['native_user_id' => 999])->assertSessionHasErrors('native_user_id');
        $this->post('/admin/users/'.$this->userId.'/connections', $data + ['native_user_id' => $this->nativeId])->assertRedirect();
        $this->login($this->userId);
        DB::connection('management_native')->table('users')->where('id', $this->nativeId)->update(['is_active' => false]);
        $this->get('/')->assertOk()->assertDontSee('<h2>'.e(config('portal.cards.it-asset.title')).'</h2>', false);
        $this->get('/modules/it-asset')->assertForbidden();
        DB::connection('management_native')->table('users')->where('id', $this->nativeId)->update(['is_active' => true, 'user_type' => 'ADMIN']);
        $this->get('/modules/it-asset')->assertForbidden();
    }

    public function test_request_and_self_service_connection_workflows_are_completely_removed(): void
    {
        $this->login($this->adminId);
        $this->get('/admin/users')->assertOk()->assertDontSee('Connect account requests')->assertDontSee('Request module access');
        foreach (['/accounts/access-requests', '/accounts/connections', '/modules/it-asset/connect'] as $uri) {
            $this->get($uri)->assertNotFound();
        }
        foreach (['/accounts/access-requests/it-asset', '/modules/it-asset/connect', '/admin/access-requests/1/review'] as $uri) {
            $this->post($uri, ['admin_password' => self::ADMIN_PASSWORD])->assertNotFound();
        }
        $this->assertFalse(Schema::hasTable('portal_access_requests'));
    }

    public function test_central_role_changes_preserve_administrator_assigned_system_access(): void
    {
        $this->login($this->adminId);
        $this->post('/admin/users/'.$this->userId.'/connections', ['source' => 'it-asset', 'native_user_id' => $this->nativeId,
            'version' => $this->readUser($this->userId), 'admin_password' => self::ADMIN_PASSWORD])->assertRedirect();
        $this->login($this->userId);
        $this->get('/')->assertOk()->assertSee('<h2>'.e(config('portal.cards.it-asset.title')).'</h2>', false);
        DB::table('users')->where('id', $this->userId)->update(['user_type' => 'GM']);
        $portal = $this->get('/')->assertOk()->assertSee('<h2>'.e(config('portal.cards.it-asset.title')).'</h2>', false);
        $portal->assertDontSee('<h2>'.e(config('portal.cards.pms.title')).'</h2>', false);
        $this->get('/modules/it-asset')->assertRedirect();
        $this->assertDatabaseHas('portal_module_accounts', ['user_id' => $this->userId, 'source' => 'it-asset', 'native_user_id' => $this->nativeId]);
        DB::table('users')->where('id', $this->userId)->update(['user_type' => 'TECHNICIAN USERS']);
        $this->get('/')->assertOk()->assertSee('<h2>'.e(config('portal.cards.it-asset.title')).'</h2>', false);
    }

    public function test_administrator_can_assign_a_system_regardless_of_the_users_portal_role(): void
    {
        foreach (config('portal.user_roles') as $role) {
            DB::table('users')->where('id', $this->userId)->update(['user_type' => $role]);
            $this->login($this->adminId);
            $response = $this->post('/admin/users/'.$this->userId.'/read', ['admin_password' => self::ADMIN_PASSWORD])->assertOk();
            $this->assertSame(config('portal.central_web_cards'), $response->viewData('availableCards'));
            $this->assertSame((string) $this->nativeId, $response->viewData('candidates')['it-asset'][0]['id']);
            $response->assertSee('Assign '.config('portal.cards.it-asset.title').' to Test.Technician')
                ->assertDontSee("This user's portal role does not allow access")
                ->assertDontSee('Role restricted');
            $this->post('/admin/users/'.$this->userId.'/connections', [
                'source' => 'it-asset', 'native_user_id' => $this->nativeId,
                'version' => $response->viewData('version'), 'admin_password' => self::ADMIN_PASSWORD,
            ])->assertSessionHasNoErrors()->assertRedirect();
            $this->assertDatabaseHas('portal_module_accounts', ['user_id' => $this->userId, 'source' => 'it-asset']);
            $this->login($this->userId);
            $this->get('/')->assertOk()->assertSee('<h2>'.e(config('portal.cards.it-asset.title')).'</h2>', false);
            $this->get('/modules/it-asset')->assertRedirect();
        }
    }

    public function test_listed_operational_roles_can_be_created_in_user_management(): void
    {
        $this->login($this->adminId);
        foreach (['CE SERVICE', 'JOB CONTROLLER', 'SALES MANAGER', 'WORKSHOP SUP', 'ASM', 'PARTS SUPERVISOR', '5S USERS', 'PICKUP PERSONNEL', 'SECURITY OIC', 'SECURITY GUARD'] as $index => $role) {
            $username = 'Operational.User.'.$index;
            $this->post('/admin/users', array_replace($this->userData($username), [
                'user_type' => $role, 'admin_password' => self::ADMIN_PASSWORD,
            ]))->assertSessionHasNoErrors()->assertRedirect(route('admin.users.index'));
            $this->assertDatabaseHas('users', ['username' => $username, 'user_type' => $role]);
        }
    }

    public function test_removal_migration_preserves_approved_central_assignments_and_drops_requests(): void
    {
        $migration = require base_path('database/migrations/2026_10_14_000007_remove_module_access_requests.php');
        $migration->down();
        DB::table('portal_access_requests')->insert([
            'requester_source' => 'getms', 'requester_id' => (string) $this->userId,
            'requester_user_type' => 'USER', 'card' => 'it-asset', 'reason' => 'Previously reviewed.',
            'status' => 'approved', 'native_user_id' => (string) $this->nativeId,
            'expected_native_user_type' => 'TECHNICIAN USERS',
        ]);
        $migration->up();
        $this->assertFalse(Schema::hasTable('portal_access_requests'));
        $this->assertTrue(Schema::hasTable('portal_admin_audits'));
        $this->assertDatabaseHas('portal_module_accounts', ['user_id' => $this->userId, 'source' => 'it-asset', 'native_user_id' => $this->nativeId]);
        $this->login($this->userId);
        $this->get('/')->assertOk()->assertSee('<h2>'.e(config('portal.cards.it-asset.title')).'</h2>', false);
    }

    public function test_bootstrap_seeder_preserves_admin_assignments_and_does_not_grant_other_users_modules(): void
    {
        DB::table('portal_module_accounts')->insert([
            'user_id' => $this->adminId, 'source' => 'it-asset', 'native_user_id' => $this->nativeId,
            'expected_native_user_type' => 'TECHNICIAN USERS', 'match_type' => 'administrator',
        ]);
        $seeder = app(PortalModuleAccountSeeder::class);
        $seeder->run(app(ModuleAccountRepository::class), app(PortalAccess::class));
        $this->assertDatabaseHas('portal_module_accounts', ['user_id' => $this->adminId, 'source' => 'it-asset', 'native_user_id' => $this->nativeId]);
        $this->assertDatabaseMissing('portal_module_accounts', ['user_id' => $this->userId]);
    }

    private function centralUser(string $username, string $role, string $password): int
    {
        return DB::table('users')->insertGetId([
            'name' => $username, 'username' => $username, 'email' => strtolower($username).'@portal.test',
            'password' => Hash::make($password), 'user_type' => $role, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function login(int $id): void
    {
        $this->withSession(['portal.account' => $this->sessionAccount(app(ModuleAccountRepository::class)->find('getms', $id))]);
    }

    private function sessionAccount(array $account): array
    {
        return array_intersect_key($account, array_flip(['source', 'id', 'credential_fingerprint']));
    }

    private function userData(string $username): array
    {
        return ['name' => $username, 'username' => $username, 'email' => strtolower($username).'@portal.test',
            'password' => self::USER_PASSWORD, 'password_confirmation' => self::USER_PASSWORD, 'user_type' => 'USER', 'is_active' => 1];
    }

    private function readUser(int $id): string
    {
        $response = $this->post('/admin/users/'.$id.'/read', ['admin_password' => self::ADMIN_PASSWORD])->assertOk();

        return $response->viewData('version');
    }

    private function protectedActions(): array
    {
        return [
            ['post', '/admin/password/confirm', []],
            ['post', '/admin/users/read', ['tab' => 'users']],
            ['post', '/admin/users/'.$this->userId.'/read', []],
            ['post', '/admin/users', $this->userData('Unauthorized.User')],
            ['put', '/admin/users/'.$this->userId, $this->userData('Test.Technician')],
            ['post', '/admin/users/'.$this->userId.'/password', ['password' => self::USER_PASSWORD, 'password_confirmation' => self::USER_PASSWORD]],
            ['delete', '/admin/users/'.$this->userId, []],
            ['post', '/admin/users/'.$this->userId.'/connections', ['source' => 'it-asset', 'native_user_id' => $this->nativeId]],
            ['delete', '/admin/users/'.$this->userId.'/connections/it-asset', []],
        ];
    }
}
