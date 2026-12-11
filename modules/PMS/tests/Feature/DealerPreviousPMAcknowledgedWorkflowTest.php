<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\RequestAttachment;
use App\Models\User;
use Database\Seeders\DealerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DealerPreviousPMAcknowledgedWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $dealer;
    private User $manager;
    private User $dialA;
    private Dealer $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DealerSeeder::class);
        $this->branch = Dealer::where('city', 'Pasig')->first() ?? Dealer::create([
            'source_no' => 999, 'name' => 'Dealer Branch', 'city' => 'Pasig', 'area' => 'Metro Manila', 'brand' => 'Mitsubishi',
        ]);
        $this->dealer = User::factory()->create(['role' => 'dealer', 'dealer_id' => $this->branch->id]);
        $this->manager = User::factory()->create(['role' => 'pm_manager']);
        $this->dialA = User::factory()->create(['role' => 'dial_a']);
    }

    public function test_interacted_request_is_not_counted_in_for_acknowledgement_when_undone_to_awaiting_pm_review(): void
    {
        // 1. Initial request submitted by dealer
        $req = PropertyRequest::create([
            'reference_no' => 'REQ-TEST-001',
            'dealer_id' => $this->branch->id,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Test Description',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        // Dealer sees it as For Acknowledgement by PM Manager initially
        $initialResp = $this->actingAs($this->dealer)->get(route('requests.index'));
        $initialResp->assertOk();
        $initialResp->assertViewHas('counts', fn ($counts) => $counts['ack_pm_manager'] === 1 && $counts['not_acknowledged'] === 1);

        // 2. PM Manager acknowledges and assigns to In-House
        $this->actingAs($this->manager)->patch(route('requests.assignment.update', $req), [
            'assignment_type' => 'in_house',
            'priority' => 'regular',
            'remarks' => 'Assigned to in-house utilities team for inspection',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->manager)->post(route('requests.assignment.proceed', $req))
            ->assertSessionHasNoErrors();

        // Save schedule
        $req->refresh();
        $req->update([
            'in_house_personnel' => 'Utilities Team',
            'in_house_inspection_start_date' => today(),
            'in_house_inspection_end_date' => today()->addDay(),
            'has_been_interacted' => true,
        ]);

        // Create an in-house inspection attachment by PM Manager
        $attachment = RequestAttachment::create([
            'property_request_id' => $req->id,
            'category' => 'in_house_inspection',
            'path' => 'request-attachments/in_house_inspection/test_inspection.pdf',
            'original_name' => 'pm_inspection_report.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
            'uploaded_by_id' => $this->manager->id,
            'uploaded_by_name' => $this->manager->name,
            'uploaded_by_role' => 'pm_manager',
        ]);

        $req->update([
            'in_house_inspection_completed_at' => now(),
            'in_house_inspection_remarks' => 'PM Manager completed inspection notes: requires repairs',
        ]);

        // 3. PM Manager undoes the inspection back into assigning
        $this->actingAs($this->manager)->patch(route('requests.in-house.workflow.undo', [
            'propertyRequest' => $req,
            'stage' => 'inspection',
        ]))->assertSessionHasNoErrors();

        $this->actingAs($this->manager)->patch(route('requests.in-house.workflow.undo', [
            'propertyRequest' => $req,
            'stage' => 'inspection-schedule',
        ]))->assertSessionHasNoErrors();

        // Undo Assigned
        $this->actingAs($this->manager)->post(route('requests.assignment.undo', $req), [
            'current_password' => 'password',
        ])->assertSessionHasNoErrors();

        $req->refresh();
        $this->assertTrue($req->isAwaitingPmReview());

        // 4. Absolute rule: The Dealers should NOT see it as "For Acknowledgement" even when it goes back to "Awaiting Pm Review"
        $dealerResp = $this->actingAs($this->dealer)->get(route('requests.index'));
        $dealerResp->assertOk();
        $dealerResp->assertViewHas('counts', function ($counts) {
            return $counts['ack_pm_manager'] === 0
                && $counts['not_acknowledged'] === 0
                && $counts['ack_dial_a'] === 0
                && $counts['ack_in_house'] === 0;
        });

        // Quick filter for not_acknowledged should NOT include this request
        $filterResp = $this->actingAs($this->dealer)->get(route('requests.index', ['status' => 'not_acknowledged']));
        $filterResp->assertOk();
        $filterResp->assertDontSee($req->reference_no);

        // Undo alone does not show the history dropdown before reassignment.
        foreach ([$this->dealer, $this->manager] as $viewer) {
            $this->actingAs($viewer)->get(route('requests.show', $req))->assertOk()
                ->assertDontSee('id="togglePreviousPmBtn"', false)
                ->assertDontSee('id="previousPmContainer"', false);
        }
        $this->assertSame('PM Manager completed inspection notes: requires repairs', $req->in_house_inspection_remarks);
        $this->assertSame(1, $req->inHouseInspectionFiles()->count());
    }

    public function test_changing_mind_from_in_house_to_dial_a_counts_in_current_dial_a_acknowledgement(): void
    {
        $req = PropertyRequest::create([
            'reference_no' => 'REQ-TEST-002',
            'dealer_id' => $this->branch->id,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Test Description',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        // PM Manager assigns to In-House
        $this->actingAs($this->manager)->patch(route('requests.assignment.update', $req), [
            'assignment_type' => 'in_house',
            'priority' => 'regular',
            'remarks' => 'Initial in-house remark',
        ]);
        $this->actingAs($this->manager)->post(route('requests.assignment.proceed', $req));

        $req->refresh();
        $req->update([
            'in_house_inspection_start_date' => today(),
            'in_house_inspection_end_date' => today()->addDay(),
            'in_house_inspection_remarks' => 'Initial in-house inspection note',
            'has_been_interacted' => true,
        ]);

        RequestAttachment::create([
            'property_request_id' => $req->id,
            'category' => 'in_house_inspection',
            'path' => 'request-attachments/in_house_inspection/initial.pdf',
            'original_name' => 'initial_inhouse.pdf',
            'mime_type' => 'application/pdf',
            'size' => 2048,
            'uploaded_by_id' => $this->manager->id,
            'uploaded_by_name' => $this->manager->name,
            'uploaded_by_role' => 'pm_manager',
        ]);

        // Undo back into assigning
        $this->actingAs($this->manager)->patch(route('requests.in-house.workflow.undo', [
            'propertyRequest' => $req,
            'stage' => 'inspection-schedule',
        ]))->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('requests.assignment.undo', $req), [
            'current_password' => 'password',
        ])->assertSessionHasNoErrors();

        // Now PM Manager changes mind from In-house to Dial-A!
        $this->actingAs($this->manager)->patch(route('requests.assignment.update', $req), [
            'assignment_type' => 'dial_a',
            'priority' => 'urgent',
            'remarks' => 'Changed mind: assigning to Dial-A instead',
        ]);
        $this->actingAs($this->manager)->post(route('requests.assignment.proceed', $req));

        $req->refresh();
        $this->assertEquals('dial_a', $req->assignment_type);
        $this->assertEquals('in_house', $req->previous_assignment_type);

        // The current Dial-A assignment needs a fresh acknowledgement.
        $dealerResp = $this->actingAs($this->dealer)->get(route('requests.index'));
        $dealerResp->assertOk();
        $dealerResp->assertViewHas('counts', function ($counts) {
            return $counts['not_acknowledged'] === 1
                && $counts['ack_dial_a'] === 1
                && $counts['ack_pm_manager'] === 0
                && $counts['ack_in_house'] === 0;
        });

        // Dealer sees previous remarks and attachments in the button
        $showResp = $this->actingAs($this->dealer)->get(route('requests.show', $req));
        $showResp->assertOk();
        $html = $showResp->getContent();

        $this->assertStringContainsString('id="togglePreviousPmBtn"', $html);
        $this->assertStringContainsString('In house', $html);
        $this->assertStringContainsString('Initial in-house remark', $html);
        $this->assertStringContainsString('Initial in-house inspection note', $html);
        $this->assertStringContainsString('initial_inhouse.pdf', $html);
    }

    public function test_changing_mind_from_dial_a_to_unscheduled_in_house_counts_in_for_acknowledgement(): void
    {
        $req = PropertyRequest::create([
            'reference_no' => 'REQ-TEST-003',
            'dealer_id' => $this->branch->id,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Test Description',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        // PM Manager assigns to Dial-A
        $this->actingAs($this->manager)->patch(route('requests.assignment.update', $req), [
            'assignment_type' => 'dial_a',
            'priority' => 'regular',
            'remarks' => 'Initial Dial-A assignment remark',
        ]);
        $this->actingAs($this->manager)->post(route('requests.assignment.proceed', $req));

        $req->refresh();
        $req->update([
            'inspection_date' => today(),
            'inspection_start_time' => '09:00:00',
            'inspection_remarks' => 'Initial Dial-A inspection note',
            'has_been_interacted' => true,
        ]);

        RequestAttachment::create([
            'property_request_id' => $req->id,
            'category' => 'inspection',
            'path' => 'request-attachments/inspection/dial_a_file.pdf',
            'original_name' => 'dial_a_inspection.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
            'uploaded_by_id' => $this->manager->id,
            'uploaded_by_name' => $this->manager->name,
            'uploaded_by_role' => 'pm_manager',
        ]);

        // Undo Dial-A inspection back to assigning
        $this->actingAs($this->manager)->patch(route('requests.workflow.undo', [
            'propertyRequest' => $req,
            'stage' => 'inspection-schedule',
        ]), ['current_password' => 'password']);

        $this->actingAs($this->manager)->post(route('requests.assignment.undo', $req), [
            'current_password' => 'password',
        ]);

        // PM Manager changes mind from Dial-A to In-House!
        $this->actingAs($this->manager)->patch(route('requests.assignment.update', $req), [
            'assignment_type' => 'in_house',
            'priority' => 'urgent',
            'remarks' => 'Changed mind: assigning to In-House instead',
        ]);
        $this->actingAs($this->manager)->post(route('requests.assignment.proceed', $req));

        $req->refresh();
        $this->assertEquals('in_house', $req->assignment_type);
        $this->assertEquals('dial_a', $req->previous_assignment_type);

        // The current In-House assignment needs a schedule, regardless of prior Dial-A activity.
        $dealerResp = $this->actingAs($this->dealer)->get(route('requests.index'));
        $dealerResp->assertOk();
        $dealerResp->assertViewHas('counts', function ($counts) {
            return $counts['not_acknowledged'] === 1
                && $counts['ack_dial_a'] === 0
                && $counts['ack_pm_manager'] === 0
                && $counts['ack_in_house'] === 1;
        });

        // The reverse reassignment does not show the history dropdown.
        $showResp = $this->actingAs($this->dealer)->get(route('requests.show', $req));
        $showResp->assertOk();
        $html = $showResp->getContent();

        $this->assertStringNotContainsString('id="togglePreviousPmBtn"', $html);
        $this->assertStringContainsString('Dial-A', $html);
        $this->assertStringContainsString('Initial Dial-A inspection note', $html);
        $this->assertStringContainsString('dial_a_inspection.pdf', $html);
    }

    public function test_dealer_user_can_see_previous_conducted_in_house_inspection_in_shared_container_when_reassigned_to_dial_a(): void
    {
        $req = PropertyRequest::create([
            'reference_no' => 'REQ-TEST-DROPDOWN-01',
            'dealer_id' => $this->branch->id,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Test Dropdown Description',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        // PM Manager assigns to In-House
        $this->actingAs($this->manager)->patch(route('requests.assignment.update', $req), [
            'assignment_type' => 'in_house',
            'priority' => 'regular',
            'remarks' => 'Assigned to in-house for initial inspection',
        ]);
        $this->actingAs($this->manager)->post(route('requests.assignment.proceed', $req));

        $req->refresh();

        // Schedule in-house inspection
        $req->update([
            'in_house_personnel' => 'Utilities Team Alpha',
            'in_house_inspection_start_date' => today(),
            'in_house_inspection_end_date' => today()->addDay(),
            'has_been_interacted' => true,
        ]);

        // PM Manager completes the inspection
        RequestAttachment::create([
            'property_request_id' => $req->id,
            'category' => 'in_house_inspection',
            'path' => 'request-attachments/in_house_inspection/prev_inhouse_report.pdf',
            'original_name' => 'prev_inhouse_report.pdf',
            'mime_type' => 'application/pdf',
            'size' => 2048,
            'uploaded_by_id' => $this->manager->id,
            'uploaded_by_name' => $this->manager->name,
            'uploaded_by_role' => 'pm_manager',
        ]);

        $req->update([
            'in_house_inspection_completed_at' => now(),
            'in_house_inspection_remarks' => 'In-house inspection completed: wiring needs replacement',
        ]);

        // Undo inspection
        $this->actingAs($this->manager)->patch(route('requests.in-house.workflow.undo', [
            'propertyRequest' => $req,
            'stage' => 'inspection',
        ]))->assertSessionHasNoErrors();

        // Undo schedule
        $this->actingAs($this->manager)->patch(route('requests.in-house.workflow.undo', [
            'propertyRequest' => $req,
            'stage' => 'inspection-schedule',
        ]))->assertSessionHasNoErrors();

        // Undo assignment
        $this->actingAs($this->manager)->post(route('requests.assignment.undo', $req), [
            'current_password' => 'password',
        ])->assertSessionHasNoErrors();

        // Reassign to Dial-A
        $this->actingAs($this->manager)->patch(route('requests.assignment.update', $req), [
            'assignment_type' => 'dial_a',
            'priority' => 'urgent',
            'remarks' => 'Changed to Dial-A after reconsidering',
        ]);
        $this->actingAs($this->manager)->post(route('requests.assignment.proceed', $req));

        $req->refresh();
        $this->assertEquals('dial_a', $req->assignment_type);
        $this->assertEquals('in_house', $req->previous_assignment_type);
        $this->assertEquals('in_house', $req->previous_inspection_type);

        // Dealer who sent the request views it: should see the shared assessment container
        $showResp = $this->actingAs($this->dealer)->get(route('requests.show', $req));
        $showResp->assertOk();
        $html = $showResp->getContent();

        // Shared container replaces the separate inspection dropdown
        $this->assertStringContainsString('id="previousPmContainer"', $html);
        $this->assertStringNotContainsString('Previous Conducted Inspection (In house)', $html);
        $this->assertStringContainsString('Previous Inspection', $html);

        // Inspection details visible inside the shared container
        $this->assertStringContainsString('Utilities Team Alpha', $html);
        $this->assertStringContainsString('In-house inspection completed: wiring needs replacement', $html);
        $this->assertStringContainsString('prev_inhouse_report.pdf', $html);
        $this->assertAssessmentContainer($html, ['In-house inspection completed: wiring needs replacement', 'prev_inhouse_report.pdf']);

        // PM Manager also sees the shared container
        $managerResp = $this->actingAs($this->manager)->get(route('requests.show', $req));
        $managerResp->assertOk();
        $managerHtml = $managerResp->getContent();
        $this->assertStringContainsString('id="previousPmContainer"', $managerHtml);
        $this->assertStringNotContainsString('Previous Conducted Inspection (In house)', $managerHtml);
    }

    public function test_reverse_reassignment_keeps_history_dropdown_hidden(): void
    {
        $req = PropertyRequest::create([
            'reference_no' => 'REQ-TEST-DROPDOWN-02',
            'dealer_id' => $this->branch->id,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Test Dropdown Dial-A Description',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        // PM Manager assigns to Dial-A
        $this->actingAs($this->manager)->patch(route('requests.assignment.update', $req), [
            'assignment_type' => 'dial_a',
            'priority' => 'regular',
            'remarks' => 'Assigned to Dial-A initially',
        ]);
        $this->actingAs($this->manager)->post(route('requests.assignment.proceed', $req));

        $req->refresh();

        // Set Dial-A inspection details
        $req->update([
            'inspection_date' => today(),
            'inspection_end_date' => today()->addDay(),
            'inspection_start_time' => '08:00',
            'inspection_end_time' => '17:00',
            'representative_1' => 'Rep Alpha',
            'representative_2' => 'Rep Bravo',
            'inspection_completed_at' => now(),
            'inspection_remarks' => 'Dial-A inspection done: HVAC ducts need servicing',
            'has_been_interacted' => true,
        ]);

        RequestAttachment::create([
            'property_request_id' => $req->id,
            'category' => 'inspection',
            'path' => 'request-attachments/inspection/prev_diala_report.pdf',
            'original_name' => 'prev_diala_report.pdf',
            'mime_type' => 'application/pdf',
            'size' => 3072,
            'uploaded_by_id' => $this->dialA->id,
            'uploaded_by_name' => $this->dialA->name,
            'uploaded_by_role' => 'dial_a',
        ]);

        // Undo Dial-A inspection and assignment
        $this->actingAs($this->manager)->patch(route('requests.workflow.undo', [
            'propertyRequest' => $req,
            'stage' => 'inspection-schedule',
        ]), ['current_password' => 'password']);

        $this->actingAs($this->manager)->post(route('requests.assignment.undo', $req), [
            'current_password' => 'password',
        ]);

        // Reassign to In-House
        $this->actingAs($this->manager)->patch(route('requests.assignment.update', $req), [
            'assignment_type' => 'in_house',
            'priority' => 'urgent',
            'remarks' => 'Changed to In-House after review',
        ]);
        $this->actingAs($this->manager)->post(route('requests.assignment.proceed', $req));

        $req->refresh();
        $this->assertEquals('in_house', $req->assignment_type);
        $this->assertEquals('dial_a', $req->previous_assignment_type);
        $this->assertEquals('dial_a', $req->previous_inspection_type);

        // Dealer sees the activity details without a history dropdown.
        $showResp = $this->actingAs($this->dealer)->get(route('requests.show', $req));
        $showResp->assertOk();
        $html = $showResp->getContent();

        // Neither history dropdown appears for the reverse reassignment.
        $this->assertStringNotContainsString('id="previousPmContainer"', $html);
        $this->assertStringNotContainsString('Previous Conducted Inspection (Dial-A)', $html);

        // Retained inspection details remain available in the activity.
        $this->assertStringContainsString('Dial-A inspection done: HVAC ducts need servicing', $html);
        $this->assertStringContainsString('prev_diala_report.pdf', $html);

        // The PM Manager also has no history dropdown.
        $managerResp = $this->actingAs($this->manager)->get(route('requests.show', $req));
        $managerResp->assertOk();
        $managerHtml = $managerResp->getContent();
        $this->assertStringNotContainsString('id="previousPmContainer"', $managerHtml);
        $this->assertStringNotContainsString('Previous Conducted Inspection (Dial-A)', $managerHtml);
    }
    public function test_history_only_appears_after_in_house_is_reassigned_to_dial_a(): void
    {
        $request = PropertyRequest::create([
            'reference_no' => 'REQ-CONSOLIDATED',
            'dealer_id' => $this->branch->id,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Consolidated assessment progression',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);
        $this->actingAs($this->manager)->get(route('requests.show', $request))
            ->assertOk()->assertDontSee('id="previousPmContainer"', false);

        $request->update([
            'assignment_type' => 'in_house',
            'assignment_phase' => 'proceeded',
            'priority_remarks' => 'PM assessment for consolidated history',
            'in_house_inspection_start_date' => today(),
            'in_house_inspection_end_date' => today(),
        ]);
        $page = $this->get(route('requests.show', $request))->assertOk();
        $page->assertDontSee('id="previousPmContainer"', false)->assertSee('PM assessment for consolidated history');

        $request->update([
            'in_house_inspection_completed_at' => now(),
            'in_house_inspection_remarks' => 'Inspection assessment for consolidated history',
            'in_house_work_order_start_date' => today(),
            'in_house_work_order_end_date' => today(),
            'in_house_work_order_completed_at' => now(),
            'in_house_work_order_remarks' => 'Work order assessment for consolidated history',
            'in_house_completed_at' => now(),
        ]);
        foreach (['in_house_inspection', 'in_house_work_order', 'in_house_completion'] as $category) {
            $request->attachments()->create([
                'category' => $category,
                'path' => 'request-attachments/'.$category.'.pdf',
                'original_name' => $category.'.pdf',
                'mime_type' => 'application/pdf',
                'size' => 1024,
                'uploaded_by_id' => $this->manager->id,
            ]);
        }
        foreach ([$this->manager, $this->dealer] as $viewer) {
            $page = $this->actingAs($viewer)->get(route('requests.show', $request))->assertOk();
            $page->assertDontSee('id="previousPmContainer"', false)->assertSee([
                'PM assessment for consolidated history',
                'Inspection assessment for consolidated history',
                'Work order assessment for consolidated history',
                'in_house_inspection.pdf',
                'in_house_work_order.pdf',
                'in_house_completion.pdf',
            ]);
        }

        // Retained data alone does not show history while assignment is undone.
        $request->update([
            'assignment_phase' => 'unassigned',
            'in_house_inspection_completed_at' => null,
            'in_house_work_order_completed_at' => null,
            'in_house_completed_at' => null,
            'in_house_completion_start_date' => null,
        ]);
        $page = $this->actingAs($this->manager)->get(route('requests.show', $request))->assertOk();
        $page->assertDontSee('id="previousPmContainer"', false);

        // Reassigning the same type still does not enable history.
        $request->update(['previous_assignment_type' => 'in_house', 'assignment_phase' => 'assigned']);
        $this->get(route('requests.show', $request))->assertOk()->assertDontSee('id="previousPmContainer"', false);
        $request->update(['assignment_phase' => 'proceeded']);
        $this->get(route('requests.show', $request))->assertOk()->assertDontSee('id="previousPmContainer"', false);

        // Saving the change to Dial-A enables the consolidated history.
        $request->update(['assignment_type' => 'dial_a', 'assignment_phase' => 'assigned']);
        $page = $this->get(route('requests.show', $request))->assertOk();
        $this->assertAssessmentContainer($page->getContent(), [
            'Inspection assessment for consolidated history',
            'Work order assessment for consolidated history',
            'in_house_completion.pdf',
        ]);

        $request->update([
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
            'inspection_date' => today(),
            'inspection_completed_at' => now(),
            'inspection_remarks' => 'Dial-A inspection assessment',
            'work_order_start_date' => today(),
            'work_order_completed_at' => now(),
            'work_order_remarks' => 'Dial-A work order assessment',
            'service_report_date' => today(),
            'service_report_completed_at' => now(),
            'service_report_remarks' => 'Dial-A service report assessment',
        ]);
        foreach (['inspection', 'work_order', 'service_report'] as $category) {
            $request->attachments()->create([
                'category' => $category,
                'path' => 'request-attachments/dial_a_'.$category.'.pdf',
                'original_name' => 'dial_a_'.$category.'.pdf',
                'mime_type' => 'application/pdf',
                'size' => 1024,
                'uploaded_by_id' => $this->dialA->id,
            ]);
        }
        foreach ([$this->manager, $this->dealer] as $viewer) {
            $page = $this->actingAs($viewer)->get(route('requests.show', $request))->assertOk();
            $this->assertAssessmentContainer($page->getContent(), [
                'Inspection assessment for consolidated history',
                'Work order assessment for consolidated history',
                'Dial-A inspection assessment',
                'Dial-A work order assessment',
                'Dial-A service report assessment',
                'dial_a_inspection.pdf',
                'dial_a_work_order.pdf',
                'dial_a_service_report.pdf',
            ]);
        }
        $request->update(['previous_assignment_type' => null]);
        $this->actingAs($this->manager)->get(route('requests.show', $request))->assertOk()
            ->assertDontSee('id="previousPmContainer"', false)
            ->assertSee('Dial-A inspection assessment')
            ->assertSee('dial_a_inspection.pdf');

    }

    private function assertAssessmentContainer(string $html, array $expected): void
    {
        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        $containers = $xpath->query('//*[@id="previousPmContainer"]');
        $this->assertCount(1, $containers);
        $this->assertCount(0, $xpath->query('//*[@id="previousInspectionDropdown"]'));
        $container = $containers->item(0);
        foreach ($expected as $text) {
            $this->assertStringContainsString($text, $container->textContent);
        }
        $container->parentNode->removeChild($container);
        foreach ($expected as $text) {
            $this->assertStringNotContainsString($text, $document->textContent);
        }
    }


    public function test_draft_in_house_inspection_remarks_and_attachment_display_in_previous_pm_container_without_completing(): void
    {
        Storage::fake();

        // 1. Create a request
        $req = PropertyRequest::create([
            'reference_no' => 'REQ-DRAFT-INSP-01',
            'dealer_id' => $this->branch->id,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Test Draft Inspection Description',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        // 2. PM Manager assigns to In-House and proceeds
        $this->actingAs($this->manager)->patch(route('requests.assignment.update', $req), [
            'assignment_type' => 'in_house',
            'priority' => 'regular',
            'remarks' => 'In-house initial assignment notes',
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('requests.assignment.proceed', $req))
            ->assertSessionHasNoErrors();

        // Schedule inspection
        $this->actingAs($this->manager)->patch(route('requests.in-house.schedule', [$req, 'inspection']), [
            'in_house_personnel' => ['Technician One'],
            'schedule_start_date' => today()->toDateString(),
            'schedule_end_date' => today()->addDay()->toDateString(),
        ])->assertSessionHasNoErrors();

        // 3. PM Manager saves remarks and attachment as draft without completing inspection
        $testFile = UploadedFile::fake()->create('draft_findings.pdf', 500, 'application/pdf');
        $saveResp = $this->actingAs($this->manager)->post(route('requests.in-house.inspection-complete', $req), [
            'action_type' => 'save_draft',
            'remarks' => 'Unfinished inspection findings: waiting for parts',
            'inspection_files' => [$testFile],
        ]);
        $saveResp->assertSessionHasNoErrors();
        $saveResp->assertRedirect(route('requests.show', [
            'propertyRequest' => $req,
            'highlight_stage' => 'step-inspection',
        ]).'#step-inspection');

        $req->refresh();
        $this->assertNull($req->in_house_inspection_completed_at, 'Inspection should NOT be marked completed');
        $this->assertSame('Unfinished inspection findings: waiting for parts', $req->in_house_inspection_remarks);
        $this->assertSame(1, $req->inHouseInspectionFiles()->count());

        // 4. PM Manager reassigns to Dial-A
        $this->actingAs($this->manager)->patch(route('requests.in-house.workflow.undo', [
            'propertyRequest' => $req,
            'stage' => 'inspection-schedule',
        ]))->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('requests.assignment.undo', $req), [
            'current_password' => 'password',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->manager)->patch(route('requests.assignment.update', $req), [
            'assignment_type' => 'dial_a',
            'priority' => 'urgent',
            'remarks' => 'Current Dial-A assignment remarks',
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('requests.assignment.proceed', $req))
            ->assertSessionHasNoErrors();

        $req->refresh();
        $this->assertSame('dial_a', $req->assignment_type);
        $this->assertSame('in_house', $req->previous_assignment_type);
        $this->assertTrue($req->shouldShowPreviousAssessments());

        // 5. View page
        $page = $this->actingAs($this->manager)->get(route('requests.show', $req))->assertOk();
        $html = $page->getContent();

        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        $containers = $xpath->query('//*[@id="previousPmContainer"]');
        $this->assertCount(1, $containers);
        $container = $containers->item(0);

        // Previous Assigning badge
        $this->assertStringContainsString('Previous Assigning: In house', $container->textContent);
        // Previous Remarks (PM Manager)
        $this->assertStringContainsString('In-house initial assignment notes', $container->textContent);
        // Previous Inspection remarks
        $this->assertStringContainsString('Unfinished inspection findings: waiting for parts', $container->textContent);
        // Previous Activity Attachments
        $this->assertStringContainsString('draft_findings.pdf', $container->textContent);

        // Verify redundant elements are NOT in previousPmContainer:
        $this->assertStringNotContainsString('Current Dial-A assignment remarks', $container->textContent);
        $this->assertStringNotContainsString('PM Assessment', $container->textContent);

        // Current Dial-A assignment remarks MUST be displayed outside previousPmContainer
        $this->assertStringContainsString('Current Dial-A assignment remarks', $html);
    }
}
