<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class InHouseScheduleTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $dealer;

    private PropertyRequest $propertyRequest;

    protected function setUp(): void
    {
        parent::setUp();

        config(['webpush.public_key' => null, 'webpush.private_key' => null]);
        $dealer = Dealer::create([
            'source_no' => 801,
            'name' => 'Gateway Schedule Site',
            'city' => 'Makati',
            'area' => 'Metro Manila',
            'brand' => 'Gateway',
        ]);
        $this->dealer = User::factory()->create(['role' => 'dealer', 'dealer_id' => $dealer->id]);
        $this->manager = User::factory()->create(['role' => 'pm_manager', 'name' => 'Schedule Manager']);
        $this->propertyRequest = PropertyRequest::create([
            'reference_no' => 'GPM-SCHEDULE-001',
            'dealer_id' => $dealer->id,
            'dealer_name' => $dealer->name,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Branch Staff',
            'branch' => $dealer->city,
            'area' => $dealer->area,
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Replace damaged showroom lights.',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_phase' => 'unassigned',
        ]);
    }

    public function test_inspection_request_section_schedules_and_prints_branded_report(): void
    {
        $this->actingAs($this->manager)->patch(route('requests.assignment.update', $this->propertyRequest), [
            'assignment_type' => 'in_house',
            'priority' => 'regular',
            'remarks' => 'Use the internal maintenance team.',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->actingAs($this->manager)->get(route('requests.show', $this->propertyRequest))
            ->assertOk()
            ->assertDontSee('id="inspection_start_date"', false)
            ->assertDontSee('Inspection Request');

        $this->patchJson(route('requests.in-house.schedule', [$this->propertyRequest, 'inspection']), [
            'in_house_personnel' => ['North Facilities Team'],
            'schedule_start_date' => '2026-09-25',
            'schedule_end_date' => '2026-09-26',
        ])->assertUnprocessable()->assertJsonValidationErrors('assignment');

        $this->post(route('requests.assignment.proceed', $this->propertyRequest))->assertSessionHasNoErrors();

        $this->get(route('requests.show', $this->propertyRequest))
            ->assertOk()
            ->assertSee('Inspection Request')
            ->assertSee('id="inspection_start_date"', false)
            ->assertSee('id="inspection_end_date"', false)
            ->assertSee('class="panel workflow-card in-house-step"', false);

        $this->patch(route('requests.in-house.schedule', [$this->propertyRequest, 'inspection']), [
            'in_house_personnel' => ['North Facilities Team'],
            'schedule_start_date' => '2026-09-25',
            'schedule_end_date' => '2026-09-26',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $request = $this->propertyRequest->fresh();
        $this->assertSame('North Facilities Team', $request->in_house_personnel);
        $this->assertSame('2026-09-25', $request->in_house_inspection_start_date->format('Y-m-d'));
        $this->assertSame('2026-09-26', $request->in_house_inspection_end_date->format('Y-m-d'));

        $this->actingAs($this->manager)->get(route('requests.in-house.schedule-report', $request))
            ->assertOk()
            ->assertSee('Maintenance Schedule Report')
            ->assertSee('North Facilities Team')
            ->assertSee('Gateway_logo_circle.png')
            ->assertSee('@page { size: A4 portrait;', false);
    }

    public function test_each_stage_schedule_is_validated_saved_and_visible_in_assignment_panel(): void
    {
        $this->assignAndProceed();

        // Work Order cannot be scheduled before Inspection is completed
        $this->actingAs($this->manager)->patchJson(route('requests.in-house.schedule', [$this->propertyRequest, 'work-order']), [
            'in_house_personnel' => ['Central Engineering'],
            'schedule_start_date' => '2026-10-05',
            'schedule_end_date' => '2026-10-08',
        ])->assertUnprocessable()->assertJsonValidationErrors('schedule_start_date');

        // Inspection schedule end date before start date validation
        $this->actingAs($this->manager)->patchJson(route('requests.in-house.schedule', [$this->propertyRequest, 'inspection']), [
            'in_house_personnel' => ['Utilities', 'Central Engineering'],
            'schedule_start_date' => '2026-10-05',
            'schedule_end_date' => '2026-10-04',
        ])->assertUnprocessable()->assertJsonValidationErrors('schedule_end_date');

        // Step 1: Submit Inspection Schedule
        $this->actingAs($this->manager)->patchJson(route('requests.in-house.schedule', [$this->propertyRequest, 'inspection']), [
            'in_house_personnel' => ['Utilities', 'Central Engineering'],
            'schedule_start_date' => '2026-10-01',
            'schedule_end_date' => '2026-10-02',
        ])->assertOk();

        // View shows Print Schedule, Inspection Completed form, and Step 2 is locked
        $this->get(route('requests.show', $this->propertyRequest))
            ->assertSee('View Schedule')
            ->assertSee('Inspection Completed')
            ->assertSee('Complete the Inspection Request before proceeding to Work Order.')
            ->assertDontSee('id="in_house_completion_files"', false);

        // Complete Step 1: Inspection
        $this->actingAs($this->manager)->post(route('requests.in-house.inspection-complete', $this->propertyRequest), [
            'inspection_files' => [UploadedFile::fake()->create('inspection.pdf', 50, 'application/pdf')],
            'remarks' => 'Inspection finished successfully.',
        ])->assertSessionHasNoErrors();

        // Step 2 is now unlocked. Submit Work Order Schedule
        $this->actingAs($this->manager)->patchJson(route('requests.in-house.schedule', [$this->propertyRequest, 'work-order']), [
            'in_house_personnel' => ['Utilities', 'Central Engineering'],
            'schedule_start_date' => '2026-10-05',
            'schedule_end_date' => '2026-10-08',
        ])->assertOk();

        // Step 2 shows Print Schedule, Work Completed form, Step 3 locked
        $this->get(route('requests.show', $this->propertyRequest))
            ->assertSee('Work Completed')
            ->assertSee('Complete the Work Order before proceeding to Service Report.')
            ->assertDontSee('id="in_house_completion_files"', false);

        // Complete Step 2: Work Order
        $this->actingAs($this->manager)->post(route('requests.in-house.work-order-complete', $this->propertyRequest), [
            'work_order_files' => [UploadedFile::fake()->create('work-order.pdf', 50, 'application/pdf')],
            'remarks' => 'Work order finished.',
        ])->assertSessionHasNoErrors();

        // Step 3 is now unlocked with attachment only (no schedule form)
        $this->get(route('requests.show', $this->propertyRequest))
            ->assertSee('Service Report Completed', false)
            ->assertSee('id="in_house_completion_files"', false);

        // Step 3: Complete with attachment
        $this->actingAs($this->manager)->post(route('requests.in-house.completion', $this->propertyRequest), [
            'completion_files' => [UploadedFile::fake()->create('completion.pdf', 50, 'application/pdf')],
        ])->assertSessionHasNoErrors();

        $request = $this->propertyRequest->fresh();
        $this->assertSame('completed', $request->status);
        $this->assertNotNull($request->completed_at);
        $this->assertNotNull($request->in_house_completed_at);
    }

    public function test_representative_has_placeholder_and_no_default_utilities_and_multiple_personnel_are_saved(): void
    {
        $page = $this->actingAs($this->manager)->get(route('requests.show', $this->propertyRequest));
        $page->assertOk()
            ->assertDontSee('name="schedule_start_date"', false);

        $this->patch(route('requests.assignment.update', $this->propertyRequest), [
            'assignment_type' => 'in_house',
            'priority' => 'regular',
            'remarks' => 'Use the internal team.',
        ])->assertSessionHasNoErrors();

        $this->post(route('requests.assignment.proceed', $this->propertyRequest))->assertSessionHasNoErrors();

        $this->get(route('requests.show', $this->propertyRequest))
            ->assertOk()
            ->assertDontSee('value="Utilities"', false)
            ->assertSee('placeholder="Enter representative name"', false)
            ->assertSee('+ Add personnel');

        $this->patch(route('requests.in-house.schedule', [$this->propertyRequest, 'inspection']), [
            'in_house_personnel' => ['Utilities', 'Juan Dela Cruz'],
            'schedule_start_date' => '2026-10-01',
            'schedule_end_date' => '2026-10-02',
        ])->assertSessionHasNoErrors();

        $request = $this->propertyRequest->fresh();
        $this->assertSame(['Utilities', 'Juan Dela Cruz'], $request->in_house_personnel_list);
        $this->actingAs($this->manager)->get(route('requests.in-house.schedule-report', $request))
            ->assertOk()
            ->assertSee('Utilities, Juan Dela Cruz');
    }

    public function test_in_house_schedule_shows_equipment_fields_and_completion_remarks_are_required(): void
    {
        $this->assignAndProceed();

        $page = $this->actingAs($this->manager)->get(route('requests.show', $this->propertyRequest));
        $page->assertOk()
            ->assertSee('Assigned Personnel')
            ->assertSee('+ Add personnel')
            ->assertSee('Equipment')
            ->assertSee('+ Add equipment')
            ->assertSee('name="in_house_equipment[]"', false);

        // Submit inspection schedule
        $this->patch(route('requests.in-house.schedule', [$this->propertyRequest, 'inspection']), [
            'in_house_personnel' => ['Utilities'],
            'schedule_start_date' => '2026-10-01',
            'schedule_end_date' => '2026-10-02',
        ])->assertSessionHasNoErrors();

        // Check inspection completion form has required remarks
        $inspectionPage = $this->get(route('requests.show', $this->propertyRequest));
        $inspectionPage->assertOk()
            ->assertSee('id="in_house_inspection_remarks"', false)
            ->assertSee('name="remarks"', false)
            ->assertSee('required placeholder="Remarks for the inspection completion..."', false);

        // Complete inspection
        $this->post(route('requests.in-house.inspection-complete', $this->propertyRequest), [
            'inspection_files' => [UploadedFile::fake()->create('inspection.pdf', 50, 'application/pdf')],
            'remarks' => 'Inspection done.',
        ])->assertSessionHasNoErrors();

        // Step 2 Work Order schedule also shows equipment free-text field
        $workOrderSchedulePage = $this->get(route('requests.show', $this->propertyRequest));
        $workOrderSchedulePage->assertOk()
            ->assertSee('Equipment')
            ->assertSee('+ Add equipment');

        // Submit work order schedule
        $this->patch(route('requests.in-house.schedule', [$this->propertyRequest, 'work-order']), [
            'in_house_personnel' => ['Utilities'],
            'schedule_start_date' => '2026-10-03',
            'schedule_end_date' => '2026-10-04',
        ])->assertSessionHasNoErrors();

        // Check work order completion form has required remarks
        $workOrderCompletePage = $this->get(route('requests.show', $this->propertyRequest));
        $workOrderCompletePage->assertOk()
            ->assertSee('id="in_house_work_order"', false)
            ->assertSee('required placeholder="Remarks or work order details..."', false);
    }

    public function test_only_exact_pm_manager_can_undo_in_house_steps_and_downstream_steps_reopen(): void
    {
        $this->assignAndProceed();
        $this->propertyRequest->update([
            'in_house_inspection_start_date' => '2026-10-01',
            'in_house_inspection_end_date' => '2026-10-02',
            'in_house_work_order_start_date' => '2026-10-03',
            'in_house_work_order_end_date' => '2026-10-04',
            'in_house_work_order' => 'Retained work details',
            'in_house_work_order_at' => now(),
            'in_house_completion_start_date' => '2026-10-05',
            'in_house_completion_end_date' => '2026-10-06',
            'in_house_completed_at' => now(),
            'completed_at' => now(),
            'status' => 'completed',
        ]);
        $pmAdmin = User::factory()->create(['role' => 'pm_admin']);

        $this->actingAs($this->manager)->get(route('requests.show', $this->propertyRequest))
            ->assertOk()
            ->assertSee('Undo Work Order')
            ->assertSee('Undo Service Report');
        $this->actingAs($pmAdmin)->get(route('requests.show', $this->propertyRequest))
            ->assertOk()
            ->assertDontSee('Undo Work Order')
            ->assertDontSee('Undo Service Report');
        $this->actingAs($pmAdmin)->patchJson(route('requests.in-house.workflow.undo', [$this->propertyRequest, 'work-order']))
            ->assertForbidden();
        $this->actingAs($this->dealer)->patchJson(route('requests.in-house.workflow.undo', [$this->propertyRequest, 'work-order']))
            ->assertForbidden();

        $this->actingAs($this->manager)->patchJson(route('requests.in-house.workflow.undo', [$this->propertyRequest, 'work-order']))
            ->assertOk();
        $request = $this->propertyRequest->fresh();
        $this->assertNull($request->in_house_work_order_at);
        $this->assertNull($request->in_house_completion_start_date);
        $this->assertNull($request->in_house_completed_at);
        $this->assertNull($request->completed_at);
        $this->assertSame('Retained work details', $request->in_house_work_order);
        $this->assertSame('on_going', $request->status);
    }

    public function test_dial_a_undo_route_remains_separate_and_administrator_only(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'password' => 'AdminPass2026!']);
        $this->propertyRequest->update([
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
            'inspection_completed_at' => now()->subDays(3),
            'work_order_completed_at' => now()->subDays(2),
            'service_report_completed_at' => now()->subDay(),
            'completed_at' => now(),
            'status' => 'completed',
        ]);

        $this->actingAs($this->dealer)->patchJson(route('requests.workflow.undo', [$this->propertyRequest, 'completion']))
            ->assertForbidden();
        $this->actingAs($this->manager)->patchJson(route('requests.workflow.undo', [$this->propertyRequest, 'completion']), [
            'current_password' => 'password',
        ])->assertRedirect();

        $request = $this->propertyRequest->fresh();
        $this->assertNull($request->completed_at);
        $this->assertNotNull($request->inspection_completed_at);
        $this->assertNotNull($request->work_order_completed_at);
        $this->assertNotNull($request->service_report_completed_at);
    }

    public function test_schedule_controls_remain_exclusive_to_exact_pm_manager(): void
    {
        $this->assignAndProceed();
        $pmAdmin = User::factory()->create(['role' => 'pm_admin']);
        $dialA = User::factory()->create(['role' => 'dial_a']);

        foreach ([$pmAdmin, $dialA, $this->dealer] as $unauthorized) {
            $this->actingAs($unauthorized)->patchJson(route('requests.in-house.schedule', [$this->propertyRequest, 'inspection']), [
                'in_house_personnel' => ['Unauthorized Team'],
                'schedule_start_date' => '2026-10-09',
                'schedule_end_date' => '2026-10-10',
            ])->assertForbidden();
            $report = $this->get(route('requests.in-house.schedule-report', $this->propertyRequest));
            $unauthorized->isDealer() ? $report->assertOk() : $report->assertForbidden();
        }

        // Dial-A cannot view in-house request
        $this->actingAs($dialA)->get(route('requests.show', $this->propertyRequest))->assertForbidden();

        // Dealer cannot see schedule management controls
        $dealerPage = $this->actingAs($this->dealer)->get(route('requests.show', $this->propertyRequest));
        $dealerPage->assertOk()
            ->assertDontSee('data-in-house-personnel-group', false)
            ->assertDontSee('Print Schedule')
            ->assertDontSee('schedule_start_date', false)
            ->assertDontSee(route('requests.in-house.schedule', [$this->propertyRequest, 'inspection']), false)
            ->assertDontSee(route('requests.in-house.workflow.undo', [$this->propertyRequest, 'inspection']), false)
            ->assertDontSee('data-add-in-house-personnel', false);
    }

    public function test_in_house_schedule_hides_start_date_picker_and_uses_device_submission_date(): void
    {
        $this->assignAndProceed();

        $response = $this->actingAs($this->manager)->get(route('requests.show', $this->propertyRequest));
        $response->assertOk();

        // Start Date label and visible date textbox are not rendered
        $response->assertDontSee('for="inspection_start_date"', false);
        $response->assertDontSee('id="inspection_start_date" name="schedule_start_date" type="date"', false);

        // Hidden start date input and visible Scheduled Date picker are rendered
        $response->assertSee('type="hidden" id="inspection_start_date" name="schedule_start_date"', false);
        $response->assertSee('for="inspection_end_date">Scheduled Date</label>', false);
        $response->assertSee('id="inspection_end_date" name="schedule_end_date" type="date"', false);

        // Submitting schedule without explicit start date defaults to submission date (today)
        $this->actingAs($this->manager)->patch(route('requests.in-house.schedule', [$this->propertyRequest, 'inspection']), [
            'in_house_personnel' => ['Maintenance Alpha'],
            'schedule_end_date' => today()->addDays(2)->format('Y-m-d'),
        ])->assertSessionHasNoErrors()->assertRedirect();

        $request = $this->propertyRequest->fresh();
        $this->assertSame(today()->format('Y-m-d'), $request->in_house_inspection_start_date->format('Y-m-d'));
        $this->assertSame(today()->addDays(2)->format('Y-m-d'), $request->in_house_inspection_end_date->format('Y-m-d'));
    }

    public function test_in_house_schedule_print_shows_stages_step_by_step_and_uses_device_end_date_on_completion(): void
    {
        $this->assignAndProceed();

        // Submit Inspection schedule
        $this->actingAs($this->manager)->patch(route('requests.in-house.schedule', [$this->propertyRequest, 'inspection']), [
            'in_house_personnel' => ['Maintenance Alpha'],
            'schedule_start_date' => '2026-10-01',
            'schedule_end_date' => '2026-10-01',
        ])->assertSessionHasNoErrors();

        // Assignment panel shows inspection start date and "To be completed" for end date
        $this->get(route('requests.show', $this->propertyRequest))
            ->assertOk()
            ->assertSee('Oct 01, 2026 — To be completed', false);

        // Schedule report on first print shows Inspection with "To be completed" for End, and NO Work Order
        $reportFirst = $this->actingAs($this->manager)->get(route('requests.in-house.schedule-report', ['propertyRequest' => $this->propertyRequest, 'stage' => 'inspection']));
        $reportFirst->assertOk()
            ->assertSee('Inspection')
            ->assertSee('Oct 01, 2026')
            ->assertSee('To be completed')
            ->assertDontSee('Execution of approved maintenance work')
            ->assertDontSee('Work Order</span>', false);

        // Complete Inspection with device date and time
        $this->actingAs($this->manager)->post(route('requests.in-house.inspection-complete', $this->propertyRequest), [
            'inspection_files' => [UploadedFile::fake()->create('inspection.pdf', 50, 'application/pdf')],
            'remarks' => 'Inspection done.',
            'device_timestamp' => '2026-10-02 14:45:00',
            'device_date' => '2026-10-02',
            'device_time' => '14:45:00',
        ])->assertSessionHasNoErrors();

        $fresh = $this->propertyRequest->fresh();
        $this->assertSame('2026-10-02', $fresh->in_house_inspection_end_date->format('Y-m-d'));
        $this->assertSame('2026-10-02 14:45:00', $fresh->in_house_inspection_completed_at->format('Y-m-d H:i:s'));

        // Schedule report now shows device date and time for Inspection End
        $reportCompleted = $this->actingAs($this->manager)->get(route('requests.in-house.schedule-report', ['propertyRequest' => $this->propertyRequest, 'stage' => 'inspection']));
        $reportCompleted->assertOk()
            ->assertSee('Oct 01, 2026')
            ->assertSee('Oct 02, 2026 · 02:45 PM')
            ->assertDontSee('Execution of approved maintenance work');

        // Submit Work Order schedule
        $this->actingAs($this->manager)->patch(route('requests.in-house.schedule', [$this->propertyRequest, 'work-order']), [
            'in_house_personnel' => ['Maintenance Alpha'],
            'schedule_start_date' => '2026-10-05',
            'schedule_end_date' => '2026-10-08',
        ])->assertSessionHasNoErrors();

        // Print from Inspection stage still only shows Inspection
        $reportInspectionOnly = $this->actingAs($this->manager)->get(route('requests.in-house.schedule-report', ['propertyRequest' => $this->propertyRequest, 'stage' => 'inspection']));
        $reportInspectionOnly->assertOk()
            ->assertSee('Inspection')
            ->assertDontSee('Execution of approved maintenance work');

        // Print from Work Order stage shows both Inspection and Work Order
        $reportWorkOrder = $this->actingAs($this->manager)->get(route('requests.in-house.schedule-report', ['propertyRequest' => $this->propertyRequest, 'stage' => 'work-order']));
        $reportWorkOrder->assertOk()
            ->assertSee('Inspection')
            ->assertSee('Oct 02, 2026 · 02:45 PM')
            ->assertSee('Work Order')
            ->assertSee('Execution of approved maintenance work')
            ->assertSee('Oct 05, 2026')
            ->assertDontSee('Oct 08, 2026');
    }

    public function test_equipment_is_saved_in_inspection_and_inherited_to_work_order_and_printed_in_pdf(): void
    {
        $this->assignAndProceed();

        // 1. Submit Inspection schedule with equipment
        $this->actingAs($this->manager)->patch(route('requests.in-house.schedule', [$this->propertyRequest, 'inspection']), [
            'in_house_personnel' => ['Maintenance Team'],
            'in_house_equipment' => ['Multimeter', 'Ladder 6ft'],
            'schedule_start_date' => '2026-10-01',
            'schedule_end_date' => '2026-10-02',
        ])->assertSessionHasNoErrors();

        $fresh = $this->propertyRequest->fresh();
        $this->assertSame(['Multimeter', 'Ladder 6ft'], $fresh->in_house_inspection_equipment_list);

        // 2. Check the Inspection Print PDF file contains the tools inputted for Inspection
        $inspectionReport = $this->actingAs($this->manager)->get(route('requests.in-house.schedule-report', [
            'propertyRequest' => $this->propertyRequest,
            'stage' => 'inspection',
        ]));
        $inspectionReport->assertOk()
            ->assertSee('Required Equipment & Tools (Inspection)', false)
            ->assertSee('Multimeter')
            ->assertSee('Ladder 6ft');

        // 3. Complete Inspection so Work Order section becomes active
        $this->actingAs($this->manager)->post(route('requests.in-house.inspection-complete', $this->propertyRequest), [
            'inspection_files' => [UploadedFile::fake()->create('inspection.pdf', 50, 'application/pdf')],
            'remarks' => 'Inspection completed successfully.',
        ])->assertSessionHasNoErrors();

        // 4. In the Work Order section, the equipment should be inherited from the Inspection Report
        $workOrderPage = $this->actingAs($this->manager)->get(route('requests.show', $this->propertyRequest));
        $workOrderPage->assertOk()
            ->assertSee('value="Multimeter"', false)
            ->assertSee('value="Ladder 6ft"', false);

        // 5. In Work Order schedule, PM Manager can edit/keep existing and add new equipment
        $this->actingAs($this->manager)->patch(route('requests.in-house.schedule', [$this->propertyRequest, 'work-order']), [
            'in_house_personnel' => ['Maintenance Team'],
            'in_house_equipment' => ['Multimeter', 'Ladder 6ft', 'Hammer Drill', 'Safety Glasses'],
            'schedule_start_date' => '2026-10-03',
            'schedule_end_date' => '2026-10-05',
        ])->assertSessionHasNoErrors();

        $freshWorkOrder = $this->propertyRequest->fresh();
        // Inspection equipment remains intact
        $this->assertSame(['Multimeter', 'Ladder 6ft'], $freshWorkOrder->in_house_inspection_equipment_list);
        // Work Order equipment has the edited/new equipment
        $this->assertSame(['Multimeter', 'Ladder 6ft', 'Hammer Drill', 'Safety Glasses'], $freshWorkOrder->in_house_work_order_equipment_list);

        // 6. Check the Work Order Print PDF file contains the tools for Work Order
        $workOrderReport = $this->actingAs($this->manager)->get(route('requests.in-house.schedule-report', [
            'propertyRequest' => $this->propertyRequest,
            'stage' => 'work-order',
        ]));
        $workOrderReport->assertOk()
            ->assertSee('Required Equipment & Tools (Work Order)', false)
            ->assertSee('Multimeter')
            ->assertSee('Ladder 6ft')
            ->assertSee('Hammer Drill')
            ->assertSee('Safety Glasses');
    }

    public function test_dealer_and_pm_manager_can_view_schedules_before_and_after_completion(): void
    {
        $this->assignAndProceed();
        $this->propertyRequest->update([
            'in_house_personnel' => 'Maintenance Team',
            'in_house_inspection_start_date' => today()->subDays(3),
            'in_house_inspection_end_date' => today()->subDays(2),
            'in_house_inspection_completed_at' => now()->subDays(2),
            'in_house_work_order_start_date' => today()->subDay(),
            'in_house_work_order_end_date' => today(),
        ]);

        foreach ([false, true] as $completed) {
            if ($completed) {
                $this->propertyRequest->update([
                    'in_house_work_order_completed_at' => now(),
                    'in_house_completed_at' => now(),
                    'completed_at' => now(),
                    'status' => 'completed',
                ]);
            }

            foreach ([$this->dealer, $this->manager] as $viewer) {
                $page = $this->actingAs($viewer)->get(route('requests.show', $this->propertyRequest));
                $page->assertOk()->assertSee('View Schedule');

                foreach (['inspection', 'work-order'] as $stage) {
                    $url = route('requests.in-house.schedule-report', [
                        'propertyRequest' => $this->propertyRequest,
                        'stage' => $stage,
                    ]);
                    $page->assertSee($url);
                    $this->get($url)->assertOk()->assertSee('Maintenance Team');
                }
            }
        }
    }

    public function test_schedule_report_respects_dealer_request_visibility(): void
    {
        $this->assignAndProceed();
        $sameBranch = User::factory()->create(['role' => 'dealer', 'dealer_id' => $this->dealer->dealer_id]);
        $otherBranch = Dealer::create([
            'source_no' => 802, 'name' => 'Other Schedule Site', 'city' => 'Pasig',
            'area' => 'Metro Manila', 'brand' => 'Gateway',
        ]);
        $otherDealer = User::factory()->create(['role' => 'dealer', 'dealer_id' => $otherBranch->id]);
        $unassignedDealer = User::factory()->create(['role' => 'dealer', 'dealer_id' => null]);

        $url = route('requests.in-house.schedule-report', $this->propertyRequest);
        $this->actingAs($sameBranch)->get($url)->assertOk();
        $this->actingAs($otherDealer)->get($url)->assertForbidden();
        $this->actingAs($unassignedDealer)->get($url)->assertForbidden();
    }

    private function assignAndProceed(): void
    {
        $this->actingAs($this->manager)->patch(route('requests.assignment.update', $this->propertyRequest), [
            'assignment_type' => 'in_house',
            'priority' => 'regular',
            'remarks' => 'Use the internal maintenance team.',
        ])->assertSessionHasNoErrors();
        $this->post(route('requests.assignment.proceed', $this->propertyRequest))->assertSessionHasNoErrors();
        $this->propertyRequest->refresh();
    }
}
