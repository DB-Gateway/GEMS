<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DealerStepByStepWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $dealer;
    private User $manager;
    private User $dialA;
    private Dealer $branch;

    protected function setUp(): void
    {
        parent::setUp();
        config(['webpush.public_key' => null, 'webpush.private_key' => null]);

        $this->branch = Dealer::create([
            'source_no' => 401,
            'name' => 'Gateway Alabang',
            'city' => 'Muntinlupa',
            'area' => 'South Luzon',
            'brand' => 'Gateway',
        ]);

        $this->dealer = User::factory()->create([
            'role' => 'dealer',
            'dealer_id' => $this->branch->id,
            'name' => 'Danilo Dealer',
        ]);

        $this->manager = User::factory()->create([
            'role' => 'pm_manager',
            'name' => 'Manuel Manager',
        ]);

        $this->dialA = User::factory()->create([
            'role' => 'dial_a',
            'name' => 'Dennis Dial-A',
        ]);
    }

    public function test_dealer_sees_in_house_step_by_step_with_start_and_completion_dates_and_no_interaction_controls(): void
    {
        $request = PropertyRequest::create([
            'reference_no' => 'GPM-20260923-INHOUSE',
            'dealer_id' => $this->branch->id,
            'dealer_name' => $this->branch->name,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Dealer Principal',
            'branch' => $this->branch->city,
            'area' => $this->branch->area,
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Fix main breaker and showroom track lights.',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'on_going',
            'assignment_type' => 'in_house',
            'assignment_phase' => 'proceeded',
            'in_house_personnel' => 'Juan Team',
            'in_house_inspection_start_date' => Carbon::parse('2026-09-24'),
            'in_house_inspection_end_date' => Carbon::parse('2026-09-25'),
        ]);

        // 1. Dealer views request with scheduled inspection:
        $response = $this->actingAs($this->dealer)->get(route('requests.show', $request));
        $response->assertOk();

        // Check Step 1 heading and dates are visible to dealer
        $response->assertSee('id="step-inspection"', false);
        $response->assertSee('Inspection Request');
        $response->assertSee('Scheduled');
        $response->assertSee('Sep 24, 2026 — Sep 25, 2026');
        $response->assertSee('In-house schedule (Juan Team)');

        // Crucial: Dealer CANNOT interact with the workflow!
        $response->assertDontSee('Submit Schedule');
        $response->assertDontSee('name="inspection_files[]"', false);
        $response->assertDontSee('Inspection Completed');
        $response->assertDontSee('Undo Inspection');

        // 2. Mark inspection completed and schedule work order:
        $request->update([
            'in_house_inspection_completed_at' => Carbon::parse('2026-09-25 14:30:00'),
            'in_house_work_order_start_date' => Carbon::parse('2026-09-26'),
            'in_house_work_order_end_date' => Carbon::parse('2026-09-28'),
        ]);

        $response = $this->actingAs($this->dealer)->get(route('requests.show', $request));
        $response->assertOk();

        // Step 1: Still shows scheduled start and end dates, PLUS completion date!
        $response->assertSee('Sep 24, 2026 — Sep 25, 2026');
        $response->assertSee('Sep 25, 2026 02:30 PM');

        // Step 2: Work Order shows scheduled start and end dates
        $response->assertSee('id="step-work-order"', false);
        $response->assertSee('Work Order');
        $response->assertSee('Sep 26, 2026 — To be completed');
        $response->assertDontSee('Work Order Completed');

        // 3. Mark work order and final completion report completed:
        $request->update([
            'in_house_work_order_completed_at' => Carbon::parse('2026-09-28 17:00:00'),
            'in_house_work_order_end_date' => Carbon::parse('2026-09-28'),
            'in_house_completed_at' => Carbon::parse('2026-09-29 10:15:00'),
            'completed_at' => Carbon::parse('2026-09-29 10:15:00'),
            'status' => 'completed',
        ]);

        $response = $this->actingAs($this->dealer)->get(route('requests.show', $request));
        $response->assertOk();

        // Step 2 still shows start and end dates + completion date
        $response->assertSee('Sep 26, 2026 — Sep 28, 2026');
        $response->assertSee('Sep 28, 2026 05:00 PM');

        // Step 3 shows completion date
        $response->assertSee('id="step-completion"', false);
        $response->assertSee('Service Report');
        $response->assertSee('Sep 29, 2026 10:15 AM');

        // Still no interaction elements:
        $response->assertDontSee('Attach Service Report');
        $response->assertDontSee('Service Report Completed');
        $response->assertDontSee('Undo Service Report');
    }

    public function test_dealer_sees_dial_a_step_by_step_with_start_and_completion_dates_and_no_interaction(): void
    {
        $request = PropertyRequest::create([
            'reference_no' => 'GPM-20260923-DIALA',
            'dealer_id' => $this->branch->id,
            'dealer_name' => $this->branch->name,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Dealer Principal',
            'branch' => $this->branch->city,
            'area' => $this->branch->area,
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Replace blown transformer.',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
            'assigned_support_id' => $this->dialA->id,
        ]);

        // 1. Dealer views request before any dates are set:
        $response = $this->actingAs($this->dealer)->get(route('requests.show', $request));
        $response->assertOk();

        // Step sections are visible:
        $response->assertSee('id="step-inspection"', false);
        $response->assertSee('id="step-work-order"', false);
        $response->assertSee('id="step-service-report"', false);
        $response->assertSee('id="step-completion"', false);

        // No action forms for Dealer:
        $response->assertDontSee('Set Inspection');
        $response->assertDontSee('Inspection Completed');
        $response->assertDontSee('Set Work Order');
        $response->assertDontSee('Done Work Order');
        $response->assertDontSee('Upload Service Report');

        // 2. Dial-A sets inspection start date:
        $request->update([
            'inspection_date' => Carbon::parse('2026-09-24'),
            'inspection_start_time' => '09:30:00',
            'representative_1' => 'Arthur Rep',
            'status' => 'on_going',
        ]);

        $response = $this->actingAs($this->dealer)->get(route('requests.show', $request));
        $response->assertOk();

        // Dealer sees start date and time
        $response->assertSee('Sep 24, 2026 at 09:30 AM');
        $response->assertSee('Arthur Rep');
        $response->assertDontSee('Dennis Dial-A');

        // 3. Dial-A completes inspection:
        $request->update([
            'inspection_completed_at' => Carbon::parse('2026-09-24 11:45:00'),
            'inspection_end_date' => Carbon::parse('2026-09-24'),
            'inspection_end_time' => '11:45:00',
            'work_order_start_date' => Carbon::parse('2026-09-25'),
            'work_order_start_time' => '08:00:00',
            'work_order_representatives' => ['Carlos Tech', 'Bob Tech'],
        ]);

        $response = $this->actingAs($this->dealer)->get(route('requests.show', $request));
        $response->assertOk();

        // Inspection: shows start date and completion date
        $response->assertSee('Sep 24, 2026 at 09:30 AM');
        $response->assertSee('Sep 24, 2026 11:45 AM');

        // Work Order: shows start date and time
        $response->assertSee('Sep 25, 2026 at 08:00 AM');
        $response->assertSee('Carlos Tech, Bob Tech');

        // 4. Dial-A completes work order, service report, and marks completed:
        $request->update([
            'work_order_completed_at' => Carbon::parse('2026-09-26 16:30:00'),
            'service_report_completed_at' => Carbon::parse('2026-09-27 10:00:00'),
            'completed_at' => Carbon::parse('2026-09-27 10:05:00'),
            'status' => 'completed',
        ]);

        $response = $this->actingAs($this->dealer)->get(route('requests.show', $request));
        $response->assertOk();

        // Work Order completion date visible
        $response->assertSee('Sep 26, 2026 04:30 PM');
        // Service report completion date visible
        $response->assertSee('Sep 27, 2026 10:00 AM');
        // Final completion date visible
        $response->assertSee('Sep 27, 2026 10:05 AM');

        // Verify still no interaction controls
        $response->assertDontSee('Set Inspection');
        $response->assertDontSee('<button class="button button-primary" type="submit" data-timing-submit>Done Work Order</button>', false);
        $response->assertDontSee('<button class="button button-primary" type="submit">Done Service Report</button>', false);
        $response->assertDontSee(route('requests.service-report.complete', $request), false);
        $response->assertDontSee(route('requests.work-order.complete', $request), false);
    }

    public function test_notification_open_redirects_to_step_fragment(): void
    {
        $request = PropertyRequest::create([
            'reference_no' => 'GPM-20260923-NOTIF',
            'dealer_id' => $this->branch->id,
            'dealer_name' => $this->branch->name,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Dealer Principal',
            'branch' => $this->branch->city,
            'area' => $this->branch->area,
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Wiring inspection.',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'on_going',
            'assignment_type' => 'in_house',
            'assignment_phase' => 'proceeded',
        ]);

        // Inspection notification
        $inspectionNotif = $this->dealer->notifications()->create([
            'id' => '11111111-1111-1111-1111-111111111111',
            'type' => 'request_workflow',
            'property_request_id' => $request->id,
            'data' => [
                'kind' => 'in_house_schedule',
                'title' => 'Inspection schedule ready',
                'message' => 'Inspection scheduled',
                'stage' => 'inspection',
            ],
        ]);

        $response = $this->actingAs($this->dealer)->get(route('notifications.open', $inspectionNotif->id));
        $response->assertRedirect(route('requests.show', ['propertyRequest' => $request, 'highlight_stage' => 'step-inspection']) . '#step-inspection');

        // Work order notification
        $workOrderNotif = $this->dealer->notifications()->create([
            'id' => '22222222-2222-2222-2222-222222222222',
            'type' => 'request_workflow',
            'property_request_id' => $request->id,
            'data' => [
                'kind' => 'stage_completed',
                'title' => 'Work Order completed',
                'message' => 'Work order finished',
                'stage' => 'work_order',
            ],
        ]);

        $response = $this->actingAs($this->dealer)->get(route('notifications.open', $workOrderNotif->id));
        $response->assertRedirect(route('requests.show', ['propertyRequest' => $request, 'highlight_stage' => 'step-work-order']) . '#step-work-order');

        // Request completion notification
        $completionNotif = $this->dealer->notifications()->create([
            'id' => '33333333-3333-3333-3333-333333333333',
            'type' => 'request_workflow',
            'property_request_id' => $request->id,
            'data' => [
                'kind' => 'request_completed',
                'title' => 'Request completed',
                'message' => 'All stages completed',
                'stage' => 'completion',
            ],
        ]);

        $response = $this->actingAs($this->dealer)->get(route('notifications.open', $completionNotif->id));
        $response->assertRedirect(route('requests.show', ['propertyRequest' => $request, 'highlight_stage' => 'step-completion']) . '#step-completion');
    }

    public function test_representative_name_is_not_duplicated_when_matching_assigned_dial_a_user(): void
    {
        // 1. Same representative as Assigned Dial-A (sole representative)
        $request = PropertyRequest::create([
            'reference_no' => 'GPM-20260923-DEDUP',
            'dealer_id' => $this->branch->id,
            'dealer_name' => $this->branch->name,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Dealer Principal',
            'branch' => $this->branch->city,
            'area' => $this->branch->area,
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Fix main breaker.',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'on_going',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
            'assigned_support_id' => $this->dialA->id,
            'inspection_date' => Carbon::parse('2026-09-24'),
            'inspection_start_time' => '09:30:00',
            'inspection_end_date' => Carbon::parse('2026-09-24'),
            'inspection_end_time' => '10:30:00',
            'inspection_completed_at' => Carbon::parse('2026-09-24 10:30:00'),
            'representative_1' => 'Dennis Dial-A',
            'work_order_start_date' => Carbon::parse('2026-09-25'),
            'work_order_start_time' => '08:00:00',
            'work_order_end_date' => Carbon::parse('2026-09-25'),
            'work_order_end_time' => '16:00:00',
            'work_order_completed_at' => Carbon::parse('2026-09-25 16:00:00'),
            'work_order_representatives' => ['Dennis Dial-A'],
        ]);

        $response = $this->actingAs($this->dealer)->get(route('requests.show', $request));
        $response->assertOk();

        // Check that Dennis Dial-A appears under Assigned Dial-A in inspection
        $response->assertSee('Dennis Dial-A');

        $content = $response->getContent();

        // Extract step-inspection section
        preg_match('/id="step-inspection"[\s\S]*?<\/section>/', $content, $inspectionMatch);
        $this->assertNotEmpty($inspectionMatch);
        // Inspection displays Dennis Dial-A under Assigned Dial-A, with no duplicate tiles
        $this->assertStringContainsString('Dennis Dial-A', $inspectionMatch[0]);
        $this->assertStringContainsString('Assigned Dial-A', $inspectionMatch[0]);
        $this->assertSame(1, substr_count($inspectionMatch[0], 'Assigned Dial-A'));

        // Extract step-work-order section
        preg_match('/id="step-work-order"[\s\S]*?<\/section>/', $content, $workOrderMatch);
        $this->assertNotEmpty($workOrderMatch);
        $this->assertStringContainsString('Dennis Dial-A', $workOrderMatch[0]);
        $this->assertStringNotContainsString('Assigned Dial-A', $workOrderMatch[0]);

        // 2. Dial-A user listed alongside other representatives
        $request->update([
            'representative_1' => 'Dennis Dial-A',
            'representative_2' => 'Arthur Rep',
            'work_order_representatives' => ['Dennis Dial-A', 'Carlos Tech'],
        ]);

        $response = $this->actingAs($this->dealer)->get(route('requests.show', $request));
        $response->assertOk();
        $content = $response->getContent();

        preg_match('/id="step-inspection"[\s\S]*?<\/section>/', $content, $inspectionMatch);
        $this->assertNotEmpty($inspectionMatch);
        // Inspection displays all inspection representatives under Assigned Dial-A
        $this->assertStringContainsString('Arthur Rep', $inspectionMatch[0]);
        $this->assertStringContainsString('Dennis Dial-A', $inspectionMatch[0]);
        $this->assertStringContainsString('Assigned Dial-A', $inspectionMatch[0]);
        $this->assertSame(1, substr_count($inspectionMatch[0], 'Assigned Dial-A'));

        preg_match('/id="step-work-order"[\s\S]*?<\/section>/', $content, $workOrderMatch);
        $this->assertNotEmpty($workOrderMatch);
        // Work Order displays representatives without a separate Assigned Dial-A tile
        $this->assertStringContainsString('Carlos Tech', $workOrderMatch[0]);
        $this->assertStringContainsString('Dennis Dial-A', $workOrderMatch[0]);
        $this->assertStringNotContainsString('Assigned Dial-A', $workOrderMatch[0]);
    }

    public function test_dealer_sees_previous_pm_manager_remarks_and_attachments_when_inspection_undone_and_switched_to_dial_a(): void
    {
        // 1. Dealer creates request
        $request = PropertyRequest::create([
            'reference_no' => 'GPM-20260928-SWITCH',
            'dealer_id' => $this->branch->id,
            'dealer_name' => $this->branch->name,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Dealer Principal',
            'branch' => $this->branch->city,
            'area' => $this->branch->area,
            'request_type' => 'Electrical Works',
            'priority' => 'urgent',
            'description' => 'Power transformer failure.',
            'request_date' => today(),
            'due_date' => today()->addDays(3),
            'status' => 'pending',
            'assignment_type' => 'in_house',
            'assignment_phase' => 'proceeded',
            'assignment_proceeded_at' => now(),
            'in_house_personnel' => 'Utility Team',
            'in_house_inspection_start_date' => today(),
            'in_house_inspection_end_date' => today()->addDay(),
            'in_house_inspection_completed_at' => now(),
            'in_house_inspection_remarks' => 'PM Manager inspected: main circuit transformer burnt out, needs replacement.',
        ]);

        // Create PM Manager inspection attachment
        $attachment = $request->attachments()->create([
            'category' => 'in_house_inspection',
            'path' => 'request-attachments/in_house_inspection/pm_inspection_report.pdf',
            'original_name' => 'pm_inspection_report.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024 * 150,
            'uploaded_by_id' => $this->manager->id,
            'uploaded_by_name' => $this->manager->name,
            'uploaded_by_role' => $this->manager->role,
        ]);

        // 2. PM Manager undid inspection back into assigning:
        // Undone inspection & inspection schedule
        $request->update([
            'in_house_inspection_completed_at' => null,
            'in_house_inspection_start_date' => null,
            'in_house_inspection_end_date' => null,
        ]);
        // Undone assignment
        $request->update([
            'assignment_phase' => 'unassigned',
            'assignment_proceeded_at' => null,
        ]);

        // 3. PM Manager changed mind from In-house to Dial-A and proceeded:
        $request->update([
            'assignment_type' => 'dial_a',
            'previous_assignment_type' => 'in_house',
            'assignment_phase' => 'proceeded',
            'assignment_proceeded_at' => now(),
            'assigned_support_id' => $this->dialA->id,
        ]);

        // 4. In dealer side, dealer visits the request page:
        $response = $this->actingAs($this->dealer)->get(route('requests.show', $request));
        $response->assertOk();

        // Dealer sees the previous remarks and attachments of the PM Manager
        $response->assertSee('PM Manager inspected: main circuit transformer burnt out, needs replacement.');
        $response->assertSee('Previous Remarks (PM Manager)');
        $response->assertSee('pm_inspection_report.pdf');
        $response->assertSee('c/o PM Manager');

        // 5. Vice versa: Changed mind from Dial-A to In-house:
        $request->update([
            'assignment_type' => 'in_house',
            'assignment_phase' => 'proceeded',
            'assignment_proceeded_at' => now(),
        ]);

        $responseViceVersa = $this->actingAs($this->dealer)->get(route('requests.show', $request));
        $responseViceVersa->assertOk();

        // Dealer still sees the remarks and attachments of the PM Manager in In-house workflow
        $responseViceVersa->assertSee('PM Manager inspected: main circuit transformer burnt out, needs replacement.');
        $responseViceVersa->assertSee('pm_inspection_report.pdf');
    }
}
