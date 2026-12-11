<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\User;
use Database\Seeders\DealerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssignTypeFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DealerSeeder::class);
    }

    public function test_assign_type_filter_is_rendered_for_all_user_roles(): void
    {
        $dealer = Dealer::firstOrFail();
        $users = [
            'pm_manager' => User::factory()->create(['role' => 'pm_manager']),
            'pm_admin' => User::factory()->create(['role' => 'pm_admin']),
            'admin' => User::factory()->create(['role' => 'admin']),
            'dealer' => User::factory()->create(['role' => 'dealer', 'dealer_id' => $dealer->id]),
        ];

        foreach ($users as $role => $user) {
            $response = $this->actingAs($user)->get(route('requests.index'));
            $response->assertOk();

            // Verify the assign_type filter (labelled "Request Type") is present
            $response->assertSee('name="assign_type"', false);
            $response->assertSee('id="request-filter-assign-type"', false);
            $response->assertSee('All Request Types');
            $response->assertSee('value="in_house"', false);
            $response->assertSee('In house');
            $response->assertSee('value="dial_a"', false);
        }

        // Dial-A user should NOT see the assign_type filter
        $dialA = User::factory()->create(['role' => 'dial_a']);
        $response = $this->actingAs($dialA)->get(route('requests.index'));
        $response->assertOk();
        $response->assertDontSee('name="assign_type"', false);
        $response->assertDontSee('id="request-filter-assign-type"', false);
        $response->assertDontSee('All Request Types');
    }

    public function test_pm_manager_can_filter_by_in_house_and_dial_a(): void
    {
        $manager = User::factory()->create(['role' => 'pm_manager']);
        $dealer = Dealer::firstOrFail();
        $dealerUser = User::factory()->create(['role' => 'dealer', 'dealer_id' => $dealer->id]);

        $inHouseRequest = PropertyRequest::create([
            'reference_no' => 'REQ-IN-HOUSE-001',
            'dealer_id' => $dealer->id,
            'dealer_name' => $dealer->name,
            'submitted_by' => $dealerUser->id,
            'submitter_name' => 'Dealer Submitter',
            'designation' => 'Staff',
            'branch' => $dealer->city,
            'area' => $dealer->area,
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'In house issue',
            'request_date' => today(),
            'due_date' => today()->addDays(7),
            'status' => 'pending',
            'assignment_type' => 'in_house',
            'assignment_phase' => 'proceeded',
        ]);

        $dialARequest = PropertyRequest::create([
            'reference_no' => 'REQ-DIAL-A-002',
            'dealer_id' => $dealer->id,
            'dealer_name' => $dealer->name,
            'submitted_by' => $dealerUser->id,
            'submitter_name' => 'Dealer Submitter',
            'designation' => 'Staff',
            'branch' => $dealer->city,
            'area' => $dealer->area,
            'request_type' => 'Plumbing Works',
            'priority' => 'regular',
            'description' => 'Dial A issue',
            'request_date' => today(),
            'due_date' => today()->addDays(7),
            'status' => 'pending',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
        ]);

        // Filter by in_house
        $respInHouse = $this->actingAs($manager)->get(route('requests.index', ['assign_type' => 'in_house']));
        $respInHouse->assertOk();
        $respInHouse->assertSee('REQ-IN-HOUSE-001');
        $respInHouse->assertDontSee('REQ-DIAL-A-002');

        // Filter by dial_a
        $respDialA = $this->actingAs($manager)->get(route('requests.index', ['assign_type' => 'dial_a']));
        $respDialA->assertOk();
        $respDialA->assertSee('REQ-DIAL-A-002');
        $respDialA->assertDontSee('REQ-IN-HOUSE-001');
    }

    public function test_dealer_user_can_filter_their_requests_by_assign_type(): void
    {
        $dealer = Dealer::firstOrFail();
        $dealerUser = User::factory()->create(['role' => 'dealer', 'dealer_id' => $dealer->id]);

        $inHouseRequest = PropertyRequest::create([
            'reference_no' => 'REQ-DLR-INHOUSE-001',
            'dealer_id' => $dealer->id,
            'dealer_name' => $dealer->name,
            'submitted_by' => $dealerUser->id,
            'submitter_name' => 'Dealer Submitter',
            'designation' => 'Staff',
            'branch' => $dealer->city,
            'area' => $dealer->area,
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'In house issue',
            'request_date' => today(),
            'due_date' => today()->addDays(7),
            'status' => 'pending',
            'assignment_type' => 'in_house',
            'assignment_phase' => 'proceeded',
        ]);

        $dialARequest = PropertyRequest::create([
            'reference_no' => 'REQ-DLR-DIALA-002',
            'dealer_id' => $dealer->id,
            'dealer_name' => $dealer->name,
            'submitted_by' => $dealerUser->id,
            'submitter_name' => 'Dealer Submitter',
            'designation' => 'Staff',
            'branch' => $dealer->city,
            'area' => $dealer->area,
            'request_type' => 'Plumbing Works',
            'priority' => 'regular',
            'description' => 'Dial A issue',
            'request_date' => today(),
            'due_date' => today()->addDays(7),
            'status' => 'pending',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
        ]);

        // Dealer filters by in_house
        $respInHouse = $this->actingAs($dealerUser)->get(route('requests.index', ['assign_type' => 'in_house']));
        $respInHouse->assertOk();
        $respInHouse->assertSee('REQ-DLR-INHOUSE-001');
        $respInHouse->assertDontSee('REQ-DLR-DIALA-002');

        // Dealer filters by dial_a
        $respDialA = $this->actingAs($dealerUser)->get(route('requests.index', ['assign_type' => 'dial_a']));
        $respDialA->assertOk();
        $respDialA->assertSee('REQ-DLR-DIALA-002');
        $respDialA->assertDontSee('REQ-DLR-INHOUSE-001');
    }

    public function test_reports_index_has_assign_type_filter_and_filters_records(): void
    {
        $manager = User::factory()->create(['role' => 'pm_manager']);
        $dealer = Dealer::firstOrFail();
        $dealerUser = User::factory()->create(['role' => 'dealer', 'dealer_id' => $dealer->id]);

        $inHouseRequest = PropertyRequest::create([
            'reference_no' => 'REQ-RPT-INHOUSE-001',
            'dealer_id' => $dealer->id,
            'dealer_name' => $dealer->name,
            'submitted_by' => $dealerUser->id,
            'submitter_name' => 'Dealer Submitter',
            'designation' => 'Staff',
            'branch' => $dealer->city,
            'area' => $dealer->area,
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'In house report item',
            'request_date' => today(),
            'due_date' => today()->addDays(7),
            'status' => 'completed',
            'completed_at' => now(),
            'assignment_type' => 'in_house',
            'assignment_phase' => 'proceeded',
        ]);

        $dialARequest = PropertyRequest::create([
            'reference_no' => 'REQ-RPT-DIALA-002',
            'dealer_id' => $dealer->id,
            'dealer_name' => $dealer->name,
            'submitted_by' => $dealerUser->id,
            'submitter_name' => 'Dealer Submitter',
            'designation' => 'Staff',
            'branch' => $dealer->city,
            'area' => $dealer->area,
            'request_type' => 'Plumbing Works',
            'priority' => 'regular',
            'description' => 'Dial A report item',
            'request_date' => today(),
            'due_date' => today()->addDays(7),
            'status' => 'completed',
            'completed_at' => now(),
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
        ]);

        $response = $this->actingAs($manager)->get(route('reports.index'));
        $response->assertOk();
        $response->assertSee('name="assign_type"', false);
        $response->assertSee('All Request Types');

        // Filter reports by in_house
        $respInHouse = $this->actingAs($manager)->get(route('reports.index', [
            'status' => 'completed',
            'assign_type' => 'in_house',
        ]));
        $respInHouse->assertOk();
        $respInHouse->assertSee('REQ-RPT-INHOUSE-001');
        $respInHouse->assertDontSee('REQ-RPT-DIALA-002');

        // Filter reports by dial_a
        $respDialA = $this->actingAs($manager)->get(route('reports.index', [
            'status' => 'completed',
            'assign_type' => 'dial_a',
        ]));
        $respDialA->assertOk();
        $respDialA->assertSee('REQ-RPT-DIALA-002');
        $respDialA->assertDontSee('REQ-RPT-INHOUSE-001');
    }

    public function test_print_and_export_respect_assign_type_filter(): void
    {
        $manager = User::factory()->create(['role' => 'pm_manager']);
        $dealer = Dealer::firstOrFail();
        $dealerUser = User::factory()->create(['role' => 'dealer', 'dealer_id' => $dealer->id]);

        PropertyRequest::create([
            'reference_no' => 'REQ-EXP-INHOUSE-001',
            'dealer_id' => $dealer->id,
            'dealer_name' => $dealer->name,
            'submitted_by' => $dealerUser->id,
            'submitter_name' => 'Dealer Submitter',
            'designation' => 'Staff',
            'branch' => $dealer->city,
            'area' => $dealer->area,
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'In house item',
            'request_date' => today(),
            'due_date' => today()->addDays(7),
            'status' => 'pending',
            'assignment_type' => 'in_house',
            'assignment_phase' => 'proceeded',
        ]);

        PropertyRequest::create([
            'reference_no' => 'REQ-EXP-DIALA-002',
            'dealer_id' => $dealer->id,
            'dealer_name' => $dealer->name,
            'submitted_by' => $dealerUser->id,
            'submitter_name' => 'Dealer Submitter',
            'designation' => 'Staff',
            'branch' => $dealer->city,
            'area' => $dealer->area,
            'request_type' => 'Plumbing Works',
            'priority' => 'regular',
            'description' => 'Dial A item',
            'request_date' => today(),
            'due_date' => today()->addDays(7),
            'status' => 'pending',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
        ]);

        // Requests index print summary
        $respPrint = $this->actingAs($manager)->get(route('requests.index', ['assign_type' => 'in_house']));
        $respPrint->assertOk();
        $respPrint->assertSee('Request Type:');
        $respPrint->assertSee('In house');

        // Requests export
        $respExport = $this->actingAs($manager)->get(route('requests.export', ['assign_type' => 'in_house']));
        $respExport->assertOk();

        // Reports print
        $respReportPrint = $this->actingAs($manager)->get(route('reports.print', ['assign_type' => 'in_house']));
        $respReportPrint->assertOk();
        $respReportPrint->assertSee('Request Type: In house');
    }

    public function test_table_in_requests_displays_each_activity_completion_date_and_time_for_all_users(): void
    {
        $dealer = Dealer::firstOrFail();
        $dealerUser = User::factory()->create(['role' => 'dealer', 'dealer_id' => $dealer->id]);

        $dialARequest = PropertyRequest::create([
            'reference_no' => 'REQ-DIAL-COMP-001',
            'dealer_id' => $dealer->id,
            'dealer_name' => $dealer->name,
            'submitted_by' => $dealerUser->id,
            'submitter_name' => 'Dealer Submitter',
            'designation' => 'Staff',
            'branch' => $dealer->city,
            'area' => $dealer->area,
            'request_type' => 'Electrical Works',
            'priority' => 'urgent',
            'description' => 'Dial-A activity completion test',
            'request_date' => today(),
            'due_date' => today()->addDays(7),
            'status' => 'completed',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
            'inspection_completed_at' => '2026-09-10 09:15:00',
            'work_order_completed_at' => '2026-09-11 14:30:00',
            'service_report_completed_at' => '2026-09-12 16:45:00',
            'completed_at' => '2026-09-12 17:00:00',
        ]);

        $inHouseRequest = PropertyRequest::create([
            'reference_no' => 'REQ-INHOUSE-COMP-002',
            'dealer_id' => $dealer->id,
            'dealer_name' => $dealer->name,
            'submitted_by' => $dealerUser->id,
            'submitter_name' => 'Dealer Submitter',
            'designation' => 'Staff',
            'branch' => $dealer->city,
            'area' => $dealer->area,
            'request_type' => 'Plumbing Works',
            'priority' => 'regular',
            'description' => 'In-House activity completion test',
            'request_date' => today(),
            'due_date' => today()->addDays(7),
            'status' => 'completed',
            'assignment_type' => 'in_house',
            'assignment_phase' => 'proceeded',
            'in_house_inspection_completed_at' => '2026-09-13 11:00:00',
            'in_house_work_order_completed_at' => '2026-09-14 13:15:00',
            'in_house_completed_at' => '2026-09-15 15:30:00',
            'completed_at' => '2026-09-15 15:30:00',
        ]);

        $users = [
            'pm_manager' => User::factory()->create(['role' => 'pm_manager']),
            'pm_admin' => User::factory()->create(['role' => 'pm_admin']),
            'admin' => User::factory()->create(['role' => 'admin']),
            'dealer' => $dealerUser,
            'dial_a' => User::factory()->create(['role' => 'dial_a']),
        ];

        foreach ($users as $role => $user) {
            $response = $this->actingAs($user)->get(route('requests.index'));
            $response->assertOk();

            // All users see the Dial-A request's activity completion dates & times
            $response->assertSee('Activity Completion Date &amp; Time', false);
            $response->assertSee('Inspection:');
            $response->assertSee('Sep 10, 2026');
            $response->assertSee('09:15 AM');

            $response->assertSee('Work Order:');
            $response->assertSee('Sep 11, 2026');
            $response->assertSee('02:30 PM');

            $response->assertSee('Service Report:');
            $response->assertSee('Sep 12, 2026');
            $response->assertSee('04:45 PM');

            $response->assertSee('Completed:');
            $response->assertSee('05:00 PM');

            // Non-dial-a users also see the In-House request's activity completion dates & times
            if ($role !== 'dial_a') {
                $response->assertSee('Service Report:');
                $response->assertSee('Sep 13, 2026');
                $response->assertSee('11:00 AM');
                $response->assertSee('Sep 14, 2026');
                $response->assertSee('01:15 PM');
                $response->assertSee('Sep 15, 2026');
                $response->assertSee('03:30 PM');
            }
        }
    }
}
