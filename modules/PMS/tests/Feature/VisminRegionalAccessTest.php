<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VisminRegionalAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_visayas_and_mindanao_dealers_and_users_are_distinctly_seeded(): void
    {
        $this->assertEquals(26, Dealer::where('area', 'Visayas')->count());
        $this->assertEquals(21, Dealer::where('area', 'Mindanao')->count());

        $visminUser = User::where('username', 'propertymanagement.vismin')->first();
        $this->assertNotNull($visminUser);
        $this->assertEquals('pm_manager', $visminUser->role);
        $this->assertEquals('VISMIN', $visminUser->area);

        $ncrUser = User::where('username', 'propertymanagement')->first();
        $this->assertNotNull($ncrUser);
        $this->assertEquals('pm_manager', $ncrUser->role);
        $this->assertEquals('NCR', $ncrUser->area);
    }

    public function test_propertymanagement_vismin_and_propertymanagement_can_login_with_exact_or_flexible_username(): void
    {
        // 1. VisMin exact username
        $response = $this->post(route('login'), [
            'username' => 'propertymanagement.vismin',
            'password' => 'GatewayManager@2026',
        ]);
        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs(User::where('username', 'propertymanagement.vismin')->first());

        auth()->logout();

        // 2. Case variation: PropertyManagement.vismin
        $response = $this->post(route('login'), [
            'username' => 'PropertyManagement.vismin',
            'password' => 'GatewayManager@2026',
        ]);
        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs(User::where('username', 'propertymanagement.vismin')->first());

        auth()->logout();

        // 3. Dot-less: propertymanagementvismin
        $response = $this->post(route('login'), [
            'username' => 'propertymanagementvismin',
            'password' => 'GatewayManager@2026',
        ]);
        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs(User::where('username', 'propertymanagement.vismin')->first());

        auth()->logout();

        // 4. Backward compatible alias: pmmanager.visayas
        $response = $this->post(route('login'), [
            'username' => 'pmmanager.visayas',
            'password' => 'GatewayManager@2026',
        ]);
        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs(User::where('username', 'propertymanagement.vismin')->first());

        auth()->logout();

        // 5. NCR exact username: propertymanagement
        $response = $this->post(route('login'), [
            'username' => 'propertymanagement',
            'password' => 'GatewayManager@2026',
        ]);
        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs(User::where('username', 'propertymanagement')->first());

        auth()->logout();

        // 6. NCR case variation: PropertyManagement
        $response = $this->post(route('login'), [
            'username' => 'PropertyManagement',
            'password' => 'GatewayManager@2026',
        ]);
        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs(User::where('username', 'propertymanagement')->first());

        auth()->logout();

        // 7. NCR backward compatible alias: pmmanager
        $response = $this->post(route('login'), [
            'username' => 'pmmanager',
            'password' => 'GatewayManager@2026',
        ]);
        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs(User::where('username', 'propertymanagement')->first());
    }

    public function test_dealer_directory_displays_distinct_visayas_and_mindanao_areas_and_accessible_to_vismin_manager(): void
    {
        $visminManager = User::where('username', 'propertymanagement.vismin')->firstOrFail();
        $ncrManager = User::where('username', 'propertymanagement')->firstOrFail();

        // 1. VisMin manager sees both Visayas and Mindanao groups in Dealer Directory dropdown
        $response = $this->actingAs($visminManager)->get(route('dealers.index'));
        $response->assertOk();
        $response->assertSee('Honda Cebu');
        $response->assertSee('Visayas');
        $response->assertSee('Mindanao');
        // NCR/Luzon dealers should not appear
        $response->assertDontSee('Mitsubishi Pasig');

        // Page 2 displays Mindanao dealers
        $page2 = $this->actingAs($visminManager)->get(route('dealers.index', ['page' => 2]));
        $page2->assertOk();
        $page2->assertSee('Mitsubishi Valencia');

        // 2. VisMin manager can filter by Visayas specifically
        $visayasFilter = $this->actingAs($visminManager)->get(route('dealers.index', ['area' => 'Visayas']));
        $visayasFilter->assertOk();
        $visayasFilter->assertSee('Honda Cebu');
        $visayasFilter->assertDontSee('Mitsubishi Valencia');

        // 3. VisMin manager can filter by Mindanao specifically
        $mindanaoFilter = $this->actingAs($visminManager)->get(route('dealers.index', ['area' => 'Mindanao']));
        $mindanaoFilter->assertOk();
        $mindanaoFilter->assertSee('Mitsubishi Valencia');
        $mindanaoFilter->assertDontSee('Honda Cebu');

        // 4. NCR Property Management sees Metro Manila and both Luzon areas, but not VisMin.
        $ncrResponse = $this->actingAs($ncrManager)->get(route('dealers.index'));
        $ncrResponse->assertOk();
        $ncrResponse->assertSee('Mitsubishi Pasig');
        $ncrResponse->assertSee('North Luzon');
        $ncrResponse->assertSee('South Luzon');
        $ncrResponse->assertDontSee('Honda Cebu');
        $ncrResponse->assertDontSee('Mitsubishi Valencia');

        $this->actingAs($ncrManager)->get(route('dealers.index', ['area' => 'South Luzon']))
            ->assertOk()
            ->assertSee('Gateway Calamba');

        $this->actingAs($ncrManager)->get(route('dealers.index', ['area' => 'North Luzon']))
            ->assertOk()
            ->assertSee('Cabanas Showroom');
    }

    public function test_each_dealer_can_only_see_their_respective_dealer_branch_requests(): void
    {
        $hondaDealer = Dealer::where('name', 'Honda Cebu')->firstOrFail();
        $hondaUser = User::where('dealer_id', $hondaDealer->id)->firstOrFail();

        $kiaDealer = Dealer::where('name', 'Kia Mandaue')->firstOrFail();
        $kiaUser = User::where('dealer_id', $kiaDealer->id)->firstOrFail();

        $valenciaDealer = Dealer::where('name', 'Mitsubishi Valencia')->firstOrFail();
        $valenciaUser = User::where('dealer_id', $valenciaDealer->id)->firstOrFail();

        // Honda Cebu request
        $hondaRequest = PropertyRequest::create([
            'reference_no' => 'REQ-CEBU-001',
            'dealer_id' => $hondaDealer->id,
            'dealer_name' => $hondaDealer->name,
            'submitted_by' => $hondaUser->id,
            'submitter_name' => $hondaUser->name,
            'designation' => 'Dealer',
            'branch' => 'Cebu',
            'area' => 'Visayas',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Honda Cebu issue',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        // Valencia (Mindanao) request
        $valenciaRequest = PropertyRequest::create([
            'reference_no' => 'REQ-VALENCIA-001',
            'dealer_id' => $valenciaDealer->id,
            'dealer_name' => $valenciaDealer->name,
            'submitted_by' => $valenciaUser->id,
            'submitter_name' => $valenciaUser->name,
            'designation' => 'Dealer',
            'branch' => 'Valencia',
            'area' => 'Mindanao',
            'request_type' => 'Airconditioning',
            'priority' => 'regular',
            'description' => 'Valencia issue',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        // 1. Honda user sees only Honda request
        $this->actingAs($hondaUser)->get(route('requests.index'))
            ->assertOk()
            ->assertSee('REQ-CEBU-001')
            ->assertDontSee('REQ-VALENCIA-001');

        $this->actingAs($hondaUser)->get(route('requests.show', $hondaRequest))
            ->assertOk();

        $this->actingAs($hondaUser)->get(route('requests.show', $valenciaRequest))
            ->assertForbidden();

        // 2. Kia user sees NEITHER (different dealer in Visayas)
        $this->actingAs($kiaUser)->get(route('requests.index'))
            ->assertOk()
            ->assertDontSee('REQ-CEBU-001')
            ->assertDontSee('REQ-VALENCIA-001');

        $this->actingAs($kiaUser)->get(route('requests.show', $hondaRequest))
            ->assertForbidden();

        $this->actingAs($kiaUser)->get(route('requests.show', $valenciaRequest))
            ->assertForbidden();

        // 3. Valencia user sees only Valencia request
        $this->actingAs($valenciaUser)->get(route('requests.index'))
            ->assertOk()
            ->assertSee('REQ-VALENCIA-001')
            ->assertDontSee('REQ-CEBU-001');

        $this->actingAs($valenciaUser)->get(route('requests.show', $valenciaRequest))
            ->assertOk();

        $this->actingAs($valenciaUser)->get(route('requests.show', $hondaRequest))
            ->assertForbidden();
    }

    public function test_propertymanagement_vismin_receives_and_accesses_both_visayas_and_mindanao_requests(): void
    {
        $hondaCebuDealer = Dealer::where('name', 'Honda Cebu')->firstOrFail();
        $hondaCebuUser = User::where('dealer_id', $hondaCebuDealer->id)->firstOrFail();

        $valenciaDealer = Dealer::where('name', 'Mitsubishi Valencia')->firstOrFail();
        $valenciaUser = User::where('dealer_id', $valenciaDealer->id)->firstOrFail();

        $pasigDealer = Dealer::where('name', 'Mitsubishi Pasig')->firstOrFail();
        $pasigUser = User::where('dealer_id', $pasigDealer->id)->firstOrFail();

        $visayasRequest = PropertyRequest::create([
            'reference_no' => 'REQ-VISAYAS-001',
            'dealer_id' => $hondaCebuDealer->id,
            'dealer_name' => $hondaCebuDealer->name,
            'submitted_by' => $hondaCebuUser->id,
            'submitter_name' => $hondaCebuUser->name,
            'designation' => 'Dealer',
            'branch' => 'Cebu',
            'area' => 'Visayas',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Visayas issue',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        $mindanaoRequest = PropertyRequest::create([
            'reference_no' => 'REQ-MINDANAO-001',
            'dealer_id' => $valenciaDealer->id,
            'dealer_name' => $valenciaDealer->name,
            'submitted_by' => $valenciaUser->id,
            'submitter_name' => $valenciaUser->name,
            'designation' => 'Dealer',
            'branch' => 'Valencia',
            'area' => 'Mindanao',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Mindanao issue',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        $ncrRequest = PropertyRequest::create([
            'reference_no' => 'REQ-NCR-001',
            'dealer_id' => $pasigDealer->id,
            'dealer_name' => $pasigDealer->name,
            'submitted_by' => $pasigUser->id,
            'submitter_name' => $pasigUser->name,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'NCR issue',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        $southLuzonDealer = Dealer::where('name', 'Gateway Calamba (Mitsu, Kia)')->firstOrFail();
        $southLuzonUser = User::where('dealer_id', $southLuzonDealer->id)->firstOrFail();
        $southLuzonRequest = PropertyRequest::create([
            'reference_no' => 'REQ-SOUTH-LUZON-001',
            'dealer_id' => $southLuzonDealer->id,
            'dealer_name' => $southLuzonDealer->name,
            'submitted_by' => $southLuzonUser->id,
            'submitter_name' => $southLuzonUser->name,
            'designation' => 'Dealer',
            'branch' => 'Calamba',
            'area' => 'South Luzon',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'South Luzon issue',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        $northLuzonDealer = Dealer::where('name', 'Cabanas Showroom')->firstOrFail();
        $northLuzonUser = User::where('dealer_id', $northLuzonDealer->id)->firstOrFail();
        $northLuzonRequest = PropertyRequest::create([
            'reference_no' => 'REQ-NORTH-LUZON-001',
            'dealer_id' => $northLuzonDealer->id,
            'dealer_name' => $northLuzonDealer->name,
            'submitted_by' => $northLuzonUser->id,
            'submitter_name' => $northLuzonUser->name,
            'designation' => 'Dealer',
            'branch' => 'Malolos',
            'area' => 'North Luzon',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'North Luzon issue',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        $visminManager = User::where('username', 'propertymanagement.vismin')->firstOrFail();
        $ncrManager = User::where('username', 'propertymanagement')->firstOrFail();

        // 1. propertymanagement.vismin sees BOTH Visayas and Mindanao requests, but no NCR or Luzon requests.
        $this->actingAs($visminManager)->get(route('requests.index'))
            ->assertOk()
            ->assertSee('REQ-VISAYAS-001')
            ->assertSee('REQ-MINDANAO-001')
            ->assertDontSee('REQ-NCR-001')
            ->assertDontSee('REQ-SOUTH-LUZON-001')
            ->assertDontSee('REQ-NORTH-LUZON-001');

        $this->actingAs($visminManager)->get(route('requests.show', $visayasRequest))
            ->assertOk();

        $this->actingAs($visminManager)->get(route('requests.show', $mindanaoRequest))
            ->assertOk();

        $this->actingAs($visminManager)->get(route('requests.show', $ncrRequest))
            ->assertForbidden();

        // Dashboard for propertymanagement.vismin counts both Visayas and Mindanao requests
        $this->actingAs($visminManager)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('REQ-VISAYAS-001')
            ->assertSee('REQ-MINDANAO-001')
            ->assertDontSee('REQ-NCR-001')
            ->assertViewHas('counts', fn ($counts) => $counts['total'] === 2);

        // 2. NCR Property Management receives and accesses Metro Manila, North Luzon, and South Luzon requests.
        $this->actingAs($ncrManager)->get(route('requests.index'))
            ->assertOk()
            ->assertSee('REQ-NCR-001')
            ->assertSee('REQ-SOUTH-LUZON-001')
            ->assertSee('REQ-NORTH-LUZON-001')
            ->assertDontSee('REQ-VISAYAS-001')
            ->assertDontSee('REQ-MINDANAO-001');

        $this->actingAs($ncrManager)->get(route('requests.show', $ncrRequest))
            ->assertOk();

        $this->actingAs($ncrManager)->get(route('requests.show', $southLuzonRequest))
            ->assertOk();

        $this->actingAs($ncrManager)->get(route('requests.show', $northLuzonRequest))
            ->assertOk();

        $this->actingAs($ncrManager)->get(route('requests.show', $visayasRequest))
            ->assertForbidden();

        $this->actingAs($ncrManager)->get(route('requests.show', $mindanaoRequest))
            ->assertForbidden();

        // New-request notifications reach the correct manager without reaching VisMin.
        $this->assertSame(3, $ncrManager->notifications()
            ->whereIn('property_request_id', [$ncrRequest->id, $southLuzonRequest->id, $northLuzonRequest->id])
            ->where('data->kind', 'new_request')
            ->count());
        $this->assertSame(0, $visminManager->notifications()
            ->whereIn('property_request_id', [$ncrRequest->id, $southLuzonRequest->id, $northLuzonRequest->id])
            ->where('data->kind', 'new_request')
            ->count());

        // Dashboard for NCR Property Management counts every assigned Luzon-area request.
        $this->actingAs($ncrManager)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('REQ-NCR-001')
            ->assertSee('REQ-SOUTH-LUZON-001')
            ->assertSee('REQ-NORTH-LUZON-001')
            ->assertDontSee('REQ-VISAYAS-001')
            ->assertDontSee('REQ-MINDANAO-001')
            ->assertViewHas('counts', fn ($counts) => $counts['total'] === 3);
    }
}
