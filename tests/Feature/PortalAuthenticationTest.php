<?php

namespace Tests\Feature;

use App\Services\PortalAccess;
use Getms\PortalHandoff;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PortalAuthenticationTest extends TestCase
{
    private const PASSWORD = 'Existing-password!42';

    private string $linksDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->linksDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'getms_links_test_'.bin2hex(random_bytes(8));
        mkdir($this->linksDirectory, 0700);
        config(['portal.links_directory' => $this->linksDirectory]);

        $sources = [];

        foreach (['pms', 'gac', 'nvpdi', 'it-asset', 'dealer-concern'] as $source) {
            $connection = 'portal_test_'.str_replace('-', '_', $source);
            $database = [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ];

            config(['database.connections.'.$connection => $database]);
            DB::purge($connection);

            $sources[$source] = [
                'name' => strtoupper($source).' test accounts',
                'connection' => $connection,
                'database' => $database,
                'identifiers' => match ($source) {
                    'gac', 'it-asset', 'dealer-concern' => ['email'],
                    'nvpdi' => ['username', 'name', 'email'],
                    default => ['username'],
                },
                'role_columns' => match ($source) {
                    'pms' => ['role'],
                    'nvpdi', 'dealer-concern' => ['system_role'],
                    default => ['user_type'],
                },
                'login_mode' => match ($source) {
                    'gac', 'it-asset', 'dealer-concern' => 'email',
                    'nvpdi' => 'nvpdi',
                    default => 'username',
                },
            ];

            Schema::connection($connection)->create('users', function (Blueprint $table) use ($source): void {
                $table->id();
                $table->string('name');
                $table->string(in_array($source, ['it-asset', 'gac', 'dealer-concern'], true) ? 'email' : 'username');
                if ($source === 'nvpdi') {
                    $table->string('email')->nullable();
                }
                $table->string('password');

                if ($source === 'it-asset') {
                    $table->boolean('is_admin')->default(false);
                    $table->string('assigned_region')->nullable();
                } else {
                    $table->string(match ($source) {
                        'pms' => 'role',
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

                if ($source === 'pms') {
                    $table->boolean('is_active')->default(true);
                    $table->timestamp('deleted_at')->nullable();
                    $table->boolean('must_change_password')->default(false);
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

    public function test_guests_cannot_open_the_portal_or_launch_a_module(): void
    {
        $this->get('/')->assertRedirect(route('login'));
        $this->get('/modules/pms')->assertRedirect(route('login'));
        $this->get('/mobile/pdi-mobile/download')->assertRedirect(route('login'));
        $this->get('/login')->assertOk()
            ->assertSee('name="identifier"', false)
            ->assertSee('name="password"', false)
            ->assertDontSee('Account system')
            ->assertDontSee('name="source"', false);
    }

    public function test_existing_pms_credentials_show_the_account_profile_and_only_permitted_cards(): void
    {
        $id = $this->account('pms', 'pm.existing', 'pm_manager', 'Maria Existing');
        $original = $this->users('pms')->where('id', $id)->first();

        $this->login('pm.existing')->assertRedirect(route('portal'));

        $response = $this->get('/')->assertOk()->assertSee('Maria Existing')->assertSee('PM MANAGER');
        $this->assertCards($response, ['pms']);
        $this->get('/modules/it-asset')->assertForbidden();

        $this->assertEquals($original, $this->users('pms')->where('id', $id)->first());
        $this->assertSame(1, $this->users('pms')->count());
        $this->assertSessionContainsNoCredentials($original->password);
    }

    public function test_verified_accounts_with_different_roles_require_a_system_choice(): void
    {
        $pmsId = $this->account('pms', 'shared.account@example.test', 'dealer', 'Shared Person');
        $gacId = $this->account('gac', 'shared.account@example.test', 'ADMIN', 'Shared Person');

        $this->login('shared.account@example.test')->assertRedirect(route('login.accounts'));
        $this->assertNull(session('portal.account'));
        $this->get('/login/accounts')->assertOk()->assertSee('Choose a system')->assertSee('Shared Person');

        $pending = session('portal.pending.accounts');
        $this->assertIsArray($pending);
        $this->assertCount(2, $pending);
        $selectedKey = null;

        foreach ($pending as $key => $account) {
            if ($account['source'] === 'pms' && (string) $account['id'] === (string) $pmsId) {
                $selectedKey = $key;
            }
        }

        $this->assertNotNull($selectedKey);
        $this->assertSessionContainsNoCredentials($this->users('pms')->where('id', $pmsId)->value('password'));
        $this->post('/login/accounts', ['account' => $selectedKey])->assertRedirect(route('modules.pms'));
        $this->assertSame('pms', session('portal.account.source'));
        $this->assertNull(session('portal.pending'));
        $this->assertEqualsCanonicalizing(
            [['source' => 'pms', 'id' => (string) $pmsId], ['source' => 'gac', 'id' => (string) $gacId]],
            array_map(fn (array $account) => array_intersect_key($account, array_flip(['source', 'id'])), session('portal.verified'))
        );
        foreach (session('portal.verified') as $verified) {
            $this->assertSame(['source', 'id', 'credential_fingerprint'], array_keys($verified));
        }
        $this->assertSame((string) $pmsId, $this->consumeHandoff($this->get('/modules/pms')->assertRedirect(), 'pms')['user_id']);
        $this->assertSessionContainsNoCredentials($this->users('gac')->where('id', $gacId)->value('password'));
        $this->assertCards($this->get('/')->assertOk(), ['pms']);
        $this->get('/modules/it-asset')->assertForbidden();
        $this->get('/modules/gac')->assertForbidden();
    }

    public function test_verified_native_account_launches_the_correct_module_with_a_single_use_ticket(): void
    {
        $this->account('pms', 'both.systems@example.test', 'admin');
        $gacId = $this->account('gac', 'both.systems@example.test', 'ADMIN', 'GAC Administrator');
        $this->login('both.systems@example.test')->assertRedirect(route('login.accounts'));
        $this->chooseVerifiedSource('pms');

        $this->get('/modules/gac')->assertForbidden();
        $this->login('both.systems@example.test')->assertRedirect(route('login.accounts'));
        $this->chooseVerifiedSource('gac');
        $this->get('/')->assertOk()->assertSee('href="'.route('modules.gac').'"', false);
        $response = $this->get('/modules/gac')->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertSame(1, preg_match('~/getms-sso/([a-f0-9]{64})$~', $location, $matches));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));

        require_once base_path('bootstrap/portal-handoff.php');
        $ticket = PortalHandoff::consume($matches[1], 'gac');
        $this->assertIsArray($ticket);
        $this->assertSame('gac', $ticket['source']);
        $this->assertSame((string) $gacId, $ticket['user_id']);
        $this->assertSame(
            hash('sha256', $this->users('gac')->where('id', $gacId)->value('password')),
            $ticket['password_digest']
        );
        $this->assertNull(PortalHandoff::consume($matches[1], 'gac'));
    }

    public function test_dealer_concern_launches_the_nested_module_on_the_current_host(): void
    {
        $id = $this->account('dealer-concern', 'nested.dealer@example.test', 'dealer_user');
        $this->login('nested.dealer@example.test')->assertRedirect(route('portal'));

        // The fallback destination must also work without a configured APP_URL.
        config(['portal.cards.dealer-concern.url' => null]);
        $response = $this->get('http://localhost/modules/dealer-concern')->assertRedirect();
        $this->assertStringStartsWith('http://localhost/modules/GW-GDC/public/getms-sso/', $response->headers->get('Location'));
        $this->assertSame((string) $id, $this->consumeHandoff($response, 'dealer-concern')['user_id']);

        // A local configured URL must keep a LAN client's current host.
        config([
            'app.url' => 'http://127.0.0.1:8004',
            'portal.cards.dealer-concern.url' => 'http://127.0.0.1:8004/modules/GW-GDC/public',
        ]);
        $response = $this->get('http://10.0.20.100:8004/modules/dealer-concern')->assertRedirect();
        $this->assertStringStartsWith('http://10.0.20.100:8004/modules/GW-GDC/public/getms-sso/', $response->headers->get('Location'));
        $this->assertSame((string) $id, $this->consumeHandoff($response, 'dealer-concern')['user_id']);
    }

    public static function nativeTargetChanges(): array
    {
        return ['changed password' => ['password'], 'inactive account' => ['status']];
    }

    public function test_handoff_tickets_are_source_bound_and_expire(): void
    {
        require_once base_path('bootstrap/portal-handoff.php');
        $ticket = PortalHandoff::issue('gac', '123', hash('sha256', 'native-password-hash'));
        $this->assertNull(PortalHandoff::consume($ticket, 'pms'));
        $this->assertNull(PortalHandoff::consume($ticket, 'gac'));

        $expired = PortalHandoff::issue('gac', '123', hash('sha256', 'native-password-hash'));
        $path = base_path('storage/app/portal-handoff/'.$expired.'.json');
        $payload = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $payload['expires_at'] = time() - 1;
        file_put_contents($path, json_encode($payload, JSON_THROW_ON_ERROR));

        $this->assertNull(PortalHandoff::consume($expired, 'gac'));
        $this->assertFileDoesNotExist($path);
    }

    public function test_an_account_with_a_different_password_cannot_grant_its_privileged_role(): void
    {
        $this->account('pms', 'shared.account@example.test', 'dealer', 'Dealer Person');
        $this->account('gac', 'shared.account@example.test', 'ADMIN', 'Administrator Person', 'Different-password!42');

        $this->login('shared.account@example.test')->assertRedirect(route('login.accounts'));
        $pending = session('portal.pending.accounts');
        $this->assertCount(1, $pending);
        $this->assertSame('pms', reset($pending)['source']);
        $this->get('/login/accounts')->assertOk()->assertSee('Dealer Person')->assertDontSee('Administrator Person');
        $this->post('/login/accounts', ['account' => array_key_first($pending)])->assertRedirect(route('modules.pms'));
        $this->assertSame('pms', session('portal.account.source'));
        $this->assertNull(session('portal.pending'));
        $this->get('/')->assertOk()->assertSee('Dealer Person')->assertDontSee('Administrator Person');
        $this->get('/modules/it-asset')->assertForbidden();

        $this->post('/logout')->assertRedirect(route('login'));
        $this->login('shared.account@example.test', 'Different-password!42')->assertRedirect(route('login.accounts'));
        $pending = session('portal.pending.accounts');
        $this->assertCount(1, $pending);
        $this->assertSame('gac', reset($pending)['source']);
        $this->get('/login/accounts')->assertOk()->assertSee('Administrator Person')->assertDontSee('Dealer Person');
        $this->post('/login/accounts', ['account' => array_key_first($pending)])->assertRedirect(route('modules.gac'));
        $this->assertSame('gac', session('portal.account.source'));
        $this->assertCards($this->get('/')->assertOk()->assertSee('Administrator Person'), ['gac', 'gac-mobile']);
    }

    public function test_expired_account_choices_cannot_authenticate(): void
    {
        $this->account('pms', 'expired.choice@example.test', 'dealer');
        $this->account('gac', 'expired.choice@example.test', 'ADMIN');
        $this->login('expired.choice@example.test')->assertRedirect(route('login.accounts'));
        $key = array_key_first(session('portal.pending.accounts'));

        $pending = session('portal.pending');
        $pending['expires_at'] = now()->subSecond()->timestamp;
        $this->withSession(['portal.pending' => $pending]);

        $this->post('/login/accounts', ['account' => $key])->assertRedirect();
        $this->assertNull(session('portal.account'));
        $this->get('/')->assertRedirect(route('login'));
    }

    public function test_account_selection_rechecks_credentials_after_the_choice_is_displayed(): void
    {
        $id = $this->account('pms', 'changed.choice@example.test', 'dealer');
        $this->account('gac', 'changed.choice@example.test', 'ADMIN');
        $this->login('changed.choice@example.test')->assertRedirect(route('login.accounts'));
        $key = null;

        foreach (session('portal.pending.accounts') as $candidate => $account) {
            if ($account['source'] === 'pms') {
                $key = $candidate;
            }
        }

        $this->users('pms')->where('id', $id)->update(['password' => Hash::make('Changed-password!42')]);
        $this->post('/login/accounts', ['account' => $key])->assertRedirect();
        $this->assertNull(session('portal.account'));
    }

    public function test_a_forged_account_selection_does_not_authenticate(): void
    {
        $this->account('pms', 'shared.account@example.test', 'dealer');
        $this->account('gac', 'shared.account@example.test', 'ADMIN');
        $this->login('shared.account@example.test')->assertRedirect(route('login.accounts'));

        $this->post('/login/accounts', ['account' => 'gac:1'])->assertSessionHasErrors();
        $this->assertNull(session('portal.account'));
        $this->get('/')->assertRedirect(route('login'));
    }

    public function test_login_ignores_an_obsolete_source_field_and_checks_all_systems(): void
    {
        $this->account('pms', 'source.choice@example.test', 'dealer');
        $this->account('gac', 'source.choice@example.test', 'ADMIN', 'Other System Administrator', 'Other-system-password!42');

        $this->post('/login', [
            'identifier' => 'source.choice@example.test',
            'password' => self::PASSWORD,
            'source' => 'gac',
        ])->assertRedirect(route('login.accounts'));
        $pending = session('portal.pending.accounts');
        $this->assertCount(1, $pending);
        $this->assertSame('pms', reset($pending)['source']);
        $this->post('/login/accounts', ['account' => array_key_first($pending)])->assertRedirect(route('modules.pms'));
        $this->assertSame('pms', session('portal.account.source'));
        $this->assertCards($this->get('/')->assertOk(), ['pms']);

        $this->post('/logout')->assertRedirect(route('login'));

        $this->post('/login', [
            'identifier' => 'source.choice@example.test',
            'password' => 'Other-system-password!42',
            'source' => 'pms',
        ])->assertRedirect(route('login.accounts'));
        $pending = session('portal.pending.accounts');
        $this->assertCount(1, $pending);
        $this->assertSame('gac', reset($pending)['source']);
        $this->post('/login/accounts', ['account' => array_key_first($pending)])->assertRedirect(route('modules.gac'));
        $this->assertSame('gac', session('portal.account.source'));
        $this->get('/')->assertOk()->assertSee('Other System Administrator');
    }

    public function test_inactive_and_soft_deleted_pms_accounts_cannot_sign_in(): void
    {
        $inactive = $this->account('pms', 'inactive.account', 'admin');
        $deleted = $this->account('pms', 'deleted.account', 'admin');
        $this->users('pms')->where('id', $inactive)->update(['is_active' => false]);
        $this->users('pms')->where('id', $deleted)->update(['deleted_at' => now()]);

        foreach (['inactive.account', 'deleted.account'] as $identifier) {
            $this->login($identifier)->assertSessionHasErrors('identifier');
            $this->assertNull(session('portal.account'));
        }
    }

    public function test_it_inventory_uses_existing_email_accounts_and_native_role_fields(): void
    {
        $id = $this->account('it-asset', 'existing.tech@example.test', '', 'Existing Technician');
        $this->users('it-asset')->where('id', $id)->update(['assigned_region' => 'Visayas']);

        $this->login('existing.tech@example.test')->assertRedirect(route('portal'));
        $response = $this->get('/')->assertOk()->assertSee('Existing Technician')->assertSee('TECHNICIAN USERS');
        $this->assertCards($response, ['it-asset']);
        $this->get('/modules/pms')->assertForbidden();

        $this->users('it-asset')->where('id', $id)->update(['is_admin' => true]);
        $this->assertCards($this->get('/')->assertOk(), ['it-asset']);
    }

    public function test_native_pdi_role_and_username_grant_pdi_web_access(): void
    {
        $this->account('nvpdi', 'existing.pickup', 'PICKUP PERSONNEL', 'Existing Pickup Person');

        $this->login('existing.pickup')->assertRedirect(route('portal'));
        $this->assertSame('nvpdi', session('portal.account.source'));
        $this->assertCards($this->get('/')->assertOk()->assertSee('Existing Pickup Person'), ['nvpdi', 'pdi-mobile']);
        $ticket = $this->consumeHandoff($this->get('/modules/nvpdi')->assertRedirect(), 'nvpdi');
        $this->assertSame(session('portal.account.id'), $ticket['user_id']);
        $this->get('/modules/pdi-mobile')->assertOk();
    }

    public function test_inactive_gac_accounts_cannot_sign_in(): void
    {
        $id = $this->account('gac', 'inactive.gac@example.test', 'ADMIN');
        $this->users('gac')->where('id', $id)->update(['account_status' => 'inactive']);

        $this->login('inactive.gac@example.test')->assertSessionHasErrors('identifier');
        $this->assertNull(session('portal.account'));
    }

    #[DataProvider('dealerConcernRoles')]
    public function test_dealer_concern_uses_its_native_system_roles(string $role, array $expected): void
    {
        $this->account('dealer-concern', 'existing.dealer.concern@example.test', $role, 'Dealer Concern Person');

        $this->login('existing.dealer.concern@example.test')->assertRedirect(route('portal'));
        $this->assertSame('dealer-concern', session('portal.account.source'));
        $this->assertCards($this->get('/')->assertOk()->assertSee('Dealer Concern Person'), ['dealer-concern']);
    }

    public static function dealerConcernRoles(): array
    {
        return [
            'native dealer' => ['dealer_user', ['pms', 'dealer-concern']],
            'native department support' => ['department_support', ['dealer-concern']],
            'native dial a lead' => ['dial_a_lead', ['pms', 'dealer-concern']],
            'native department administrator' => ['department_head_system_admin', ['pms', 'nvpdi', 'gac', 'it-asset', 'dealer-concern']],
        ];
    }

    public function test_mobile_downloads_require_the_correct_account_and_an_available_file(): void
    {
        $this->account('nvpdi', 'mobile.pickup', 'PICKUP PERSONNEL');
        $this->login('mobile.pickup')->assertRedirect(route('portal'));
        $this->get('/mobile/gac-mobile/download')->assertForbidden();
        config(['portal.cards.pdi-mobile.download' => __DIR__.'/missing-test-app.apk']);
        $this->get('/mobile/pdi-mobile/download')->assertNotFound();

        $fixture = tempnam(sys_get_temp_dir(), 'getms_test_apk_');
        file_put_contents($fixture, 'Temporary test download');

        try {
            config(['portal.cards.pdi-mobile.download' => $fixture]);
            $this->get('/mobile/pdi-mobile/download')->assertOk()->assertDownload('pdi-mobile.apk');
            $this->get('/modules/pdi-mobile')->assertOk();
        } finally {
            unlink($fixture);
        }
    }

    public function test_native_security_roles_use_the_pdi_web_card_and_keep_existing_mobile_access(): void
    {
        foreach (['security_guard', 'security_oic'] as $role) {
            $id = $this->account('nvpdi', 'existing.'.$role, $role);
            $this->login('existing.'.$role)->assertRedirect(route('portal'));
            $this->assertCards($this->get('/')->assertOk(), ['nvpdi', 'pdi-mobile']);
            $ticket = $this->consumeHandoff($this->get('/modules/nvpdi')->assertRedirect(), 'nvpdi');
            $this->assertSame((string) $id, $ticket['user_id']);
            $this->get('/mobile/gac-mobile/open')->assertForbidden();
            $this->get('/modules/pdi-mobile')->assertOk();
            $mobile = $this->get('/mobile/pdi-mobile/open')->assertRedirect();
            $this->assertSame(1, preg_match('~intent://app/getms-sso/([a-f0-9]{64})#Intent;~', $mobile->headers->get('Location'), $matches));
            $mobileTicket = PortalHandoff::consume($matches[1], 'pdi-mobile');
            $this->assertSame((string) $id, $mobileTicket['user_id']);
            $this->assertNull(PortalHandoff::consume($matches[1], 'pdi-mobile'));
            $this->post('/logout')->assertRedirect(route('login'));
        }
    }

    public function test_pdi_mobile_does_not_launch_for_a_native_role_without_mobile_workflows(): void
    {
        $this->account('nvpdi', 'mobile.admin', 'ADMIN');
        $this->login('mobile.admin')->assertRedirect(route('portal'));

        $this->get('/')->assertOk()->assertDontSee('<h2>PDI Mobile</h2>', false);
        $this->get('/modules/pdi-mobile')->assertForbidden();
        $this->get('/mobile/pdi-mobile/open')->assertForbidden();
    }

    public function test_allowed_cards_with_no_configured_destination_do_not_redirect_to_other_systems(): void
    {
        $this->account('pms', 'dealer.with.pending.card', 'dealer');
        $this->login('dealer.with.pending.card')->assertRedirect(route('portal'));
        config([
            'portal.cards.dealer-concern.url' => null,
            'portal.cards.dealer-concern.module' => null,
            'portal.cards.dealer-concern.download' => null,
        ]);

        $this->get('/modules/dealer-concern')->assertForbidden();
    }

    public function test_unknown_roles_have_no_module_access(): void
    {
        $this->account('gac', 'unknown.account@example.test', 'UNLISTED ROLE');
        $this->login('unknown.account@example.test')->assertRedirect(route('portal'));

        $this->assertCards($this->get('/')->assertOk(), []);
        $this->get('/modules/gac')->assertForbidden();
    }

    public function test_role_changes_apply_to_the_next_request_and_password_changes_end_the_session(): void
    {
        $id = $this->account('pms', 'changing.account', 'admin');
        $this->login('changing.account')->assertRedirect(route('portal'));
        $this->get('/modules/pms')->assertRedirect();

        $this->users('pms')->where('id', $id)->update(['role' => 'pm_manager']);
        $this->assertCards($this->get('/')->assertOk(), ['pms']);
        $this->get('/modules/it-asset')->assertForbidden();

        $this->users('pms')->where('id', $id)->update(['password' => Hash::make('Changed-password!42')]);
        $this->get('/')->assertRedirect(route('login'));
        $this->assertNull(session('portal.account'));
    }

    public function test_deactivating_an_account_ends_existing_portal_access(): void
    {
        $id = $this->account('pms', 'disabled.later', 'admin');
        $this->login('disabled.later')->assertRedirect(route('portal'));

        $this->users('pms')->where('id', $id)->update(['is_active' => false]);
        $this->get('/modules/pms')->assertRedirect(route('login'));
        $this->assertNull(session('portal.account'));
    }

    public function test_logout_clears_portal_access(): void
    {
        $this->account('pms', 'logout.account', 'admin');
        $this->login('logout.account')->assertRedirect(route('portal'));
        $this->post('/logout')->assertRedirect(route('login'));
        $this->assertNull(session('portal.account'));
        $this->assertNull(session('portal.verified'));
        $this->get('/')->assertRedirect(route('login'));
        $this->get('/modules/pms')->assertRedirect(route('login'));
    }

    public function test_wrong_password_does_not_reveal_accounts_or_store_the_submitted_password(): void
    {
        $id = $this->account('pms', 'known.account', 'admin');
        $this->login('known.account', 'Incorrect-password!42')->assertSessionHasErrors('identifier');
        $knownError = session('errors')->get('identifier');
        $this->assertNull(session('portal.account'));
        $this->assertNull(session('portal.pending'));
        $this->assertStringNotContainsString('Incorrect-password!42', json_encode(session()->all()));

        $this->login('missing.account', 'Incorrect-password!42')->assertSessionHasErrors('identifier');
        $this->assertSame($knownError, session('errors')->get('identifier'));
        $this->assertSessionContainsNoCredentials($this->users('pms')->where('id', $id)->value('password'));
    }

    public function test_five_failed_attempts_temporarily_throttle_sign_in(): void
    {
        $this->account('pms', 'throttled.account', 'admin');

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->login('throttled.account', 'Wrong-password!42')->assertSessionHasErrors('identifier');
        }

        $this->login('throttled.account')->assertSessionHasErrors('identifier');
        $this->assertNull(session('portal.account'));

        $this->travel(61)->seconds();
        $this->login('throttled.account')->assertRedirect(route('portal'));
    }

    #[DataProvider('roleAccess')]
    public function test_requested_roles_have_exact_module_access(string $role, array $expected): void
    {
        $actual = app(PortalAccess::class)->allowedCards($role);
        sort($actual);
        sort($expected);
        $this->assertSame($expected, $actual);
    }

    public static function roleAccess(): array
    {
        $all = ['pms', 'nvpdi', 'gac', 'it-asset', 'dealer-concern', 'glps'];
        $management = ['gac', 'dealer-concern', 'nvpdi', 'pms'];
        $cases = [
            'administrator' => ['ADMIN', $all],
            'legacy administrator alias' => ['DEPT HEAD SYSTEM ADMIN', $all],
            'IT manager' => ['ITMANAGER', $all],
            'IT division head' => ['ITDIVISIONHEAD', $all],
            'general manager' => ['GM', [...$management, 'glps']],
            'general regional manager' => ['GRM', $management],
            'branch operations manager' => ['BOM', $management],
            'property manager' => ['PM MANAGER', ['pms']],
            'dial a' => ['DIAL-A', ['pms', 'dealer-concern']],
            'department support' => ['DEPT SUPPORT', ['dealer-concern']],
            'dealer' => ['DEALER', ['pms', 'dealer-concern', 'glps']],
            'LTO supervisor' => ['LTO Supervisor', ['glps']],
            'legacy LTO manager' => ['LTO Manager', ['glps']],
            'LTO staff' => ['LTO Staff', ['glps']],
            'LTO admin' => ['LTO Admin', ['glps']],
            'technician' => ['TECHNICIAN USERS', ['it-asset']],
            'pickup personnel' => ['PICKUP PERSONNEL', ['nvpdi']],
            'security OIC' => ['SECURITY OIC', ['nvpdi']],
            'security guard' => ['SECURITY GUARD', ['nvpdi']],
            'unassigned user role' => ['USER', []],
            'unknown role' => ['UNLISTED ROLE', []],
        ];

        foreach (['CE SERVICE', 'JOB CONTROLLER', 'SALES MANAGER', 'WORKSHOP SUP', 'ASM(AFTERSALES MANAGER)', 'PARTS SUPERVISOR', '5S USERS'] as $role) {
            $cases[$role] = [$role, ['gac']];
        }

        return $cases;
    }

    private function account(string $source, string $identifier, string $role, string $name = 'Existing Person', string $password = self::PASSWORD): int
    {
        $values = [
            'name' => $name,
            in_array($source, ['it-asset', 'gac', 'dealer-concern'], true) ? 'email' : 'username' => $identifier,
            'password' => Hash::make($password),
        ];

        if ($source !== 'it-asset') {
            $values[match ($source) {
                'pms' => 'role',
                'nvpdi', 'dealer-concern' => 'system_role',
                default => 'user_type',
            }] = $role;
        }

        return $this->users($source)->insertGetId($values);
    }

    private function users(string $source): Builder
    {
        return DB::connection(config('portal.sources.'.$source.'.connection'))->table('users');
    }

    private function login(string $identifier, string $password = self::PASSWORD): TestResponse
    {
        return $this->post('/login', ['identifier' => $identifier, 'password' => $password]);
    }

    private function chooseVerifiedSource(string $source): void
    {
        $selectedKey = null;
        foreach (session('portal.pending.accounts', []) as $key => $account) {
            if ($account['source'] === $source) {
                $selectedKey = $key;
            }
        }
        $this->assertNotNull($selectedKey);
        $this->post('/login/accounts', ['account' => $selectedKey])->assertRedirect(route('modules.'.$source));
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
            $title = config('portal.cards.'.$slug.'.title');
            $heading = '<h2>'.e($title).'</h2>';

            if (in_array($slug, $expected, true)) {
                $response->assertSee($heading, false);
            } else {
                $response->assertDontSee($heading, false);
            }
        }
    }

    private function assertSessionContainsNoCredentials(string $hash): void
    {
        $session = json_encode(session()->all(), JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString(self::PASSWORD, $session);
        $this->assertStringNotContainsString($hash, $session);
        $this->assertNull(session('_old_input.password'));
    }
}
