<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\User;
use Database\Seeders\DealerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OthersAssignmentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $pmManager;
    private User $pmAdmin;
    private User $dealerUser;
    private User $dialA;
    private Dealer $dealer;
    private PropertyRequest $propertyRequest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DealerSeeder::class);
        Storage::fake('local');

        $this->dealer = Dealer::firstOrFail();
        $this->dealerUser = User::factory()->create([
            'role' => 'dealer',
            'dealer_id' => $this->dealer->id,
        ]);
        $this->pmManager = User::factory()->create([
            'role' => 'pm_manager',
            'name' => 'Manager Maria',
        ]);
        $this->pmAdmin = User::factory()->create([
            'role' => 'pm_admin',
            'name' => 'Admin Alex',
        ]);
        $this->dialA = User::factory()->create([
            'role' => 'dial_a',
            'name' => 'Dial Support',
        ]);

        $this->propertyRequest = PropertyRequest::create([
            'reference_no' => 'REQ-OTHERS-001',
            'dealer_id' => $this->dealer->id,
            'dealer_name' => $this->dealer->name,
            'submitted_by' => $this->dealerUser->id,
            'submitter_name' => $this->dealerUser->name,
            'designation' => 'Store Officer',
            'branch' => $this->dealer->city,
            'area' => $this->dealer->area,
            'request_type' => 'Airconditioning',
            'priority' => 'regular',
            'description' => 'AC unit is leaking.',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);
    }

    public function test_assignment_panel_renders_others_option_and_free_text_field(): void
    {
        $response = $this->actingAs($this->pmManager)->get(route('requests.show', $this->propertyRequest));

        $response->assertOk();
        $response->assertSee('value="others"', false);
        $response->assertSee('Others</option>', false);
        $response->assertSee('name="assignment_type_other"', false);
        $response->assertSee('Specify Others');
    }

    public function test_assigning_to_others_requires_free_text_box_value(): void
    {
        $response = $this->actingAs($this->pmManager)->patch(route('requests.assignment.update', $this->propertyRequest), [
            'assignment_type' => 'others',
            'assignment_type_other' => '',
            'priority' => 'regular',
            'remarks' => 'Assigned to external provider.',
        ]);

        $response->assertSessionHasErrors('assignment_type_other');
        $this->assertSame('pending_review', $this->propertyRequest->fresh()->assignment_type);
    }

    public function test_pm_manager_can_assign_to_others_with_free_text_and_proceed(): void
    {
        $response = $this->actingAs($this->pmManager)->patch(route('requests.assignment.update', $this->propertyRequest), [
            'assignment_type' => 'others',
            'assignment_type_other' => 'CoolTech Services',
            'priority' => 'urgent',
            'remarks' => 'Assigned to CoolTech for specialized AC repair.',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        $fresh = $this->propertyRequest->fresh();
        $this->assertSame('others', $fresh->assignment_type);
        $this->assertSame('CoolTech Services', $fresh->assignment_type_other);
        $this->assertSame('urgent', $fresh->priority);
        $this->assertSame('assigned', $fresh->assignment_phase);
        $this->assertTrue($fresh->isInHouse());
        $this->assertTrue($fresh->isOthers());
        $this->assertSame('Others (CoolTech Services)', $fresh->assignment_label);

        // PM Manager proceeds with assignment
        $proceedResponse = $this->actingAs($this->pmManager)->post(route('requests.assignment.proceed', $this->propertyRequest));
        $proceedResponse->assertRedirect();

        $fresh = $this->propertyRequest->fresh();
        $this->assertTrue($fresh->hasProceeded());
    }

    public function test_others_behaves_just_like_in_house_throughout_the_workflow(): void
    {
        // 1. Assign to Others
        $this->actingAs($this->pmManager)->patch(route('requests.assignment.update', $this->propertyRequest), [
            'assignment_type' => 'others',
            'assignment_type_other' => 'Third-Party Contractor',
            'priority' => 'regular',
            'remarks' => 'Assigned externally.',
        ])->assertSessionHasNoErrors();

        // 2. Proceed
        $this->actingAs($this->pmManager)->post(route('requests.assignment.proceed', $this->propertyRequest))
            ->assertSessionHasNoErrors();

        $this->assertTrue($this->propertyRequest->fresh()->isInHouse());

        // 3. Step 1: Inspection Schedule
        $showBeforeSchedule = $this->actingAs($this->pmManager)->get(route('requests.show', $this->propertyRequest));
        $showBeforeSchedule->assertOk()->assertSee('Third-Party Contractor Schedule');

        $this->actingAs($this->pmManager)->patch(route('requests.in-house.schedule', [$this->propertyRequest, 'inspection']), [
            'in_house_personnel' => ['Contractor Engr. Cruz'],
            'schedule_start_date' => today()->toDateString(),
            'schedule_end_date' => today()->addDays(1)->toDateString(),
        ])->assertSessionHasNoErrors();

        $fresh = $this->propertyRequest->fresh();
        $this->assertNotNull($fresh->in_house_inspection_start_date);
        $this->assertSame('Third-Party Contractor Schedule (Contractor Engr. Cruz)', $fresh->schedule_kicker);

        $showAfterSchedule = $this->actingAs($this->pmManager)->get(route('requests.show', $this->propertyRequest));
        $showAfterSchedule->assertOk()->assertSee('Third-Party Contractor Schedule (Contractor Engr. Cruz)');

        // Verify printed/view schedule report PDF contains Others terms
        $scheduleReport = $this->actingAs($this->pmManager)->get(route('requests.in-house.schedule-report', [
            'propertyRequest' => $this->propertyRequest,
            'stage' => 'inspection',
        ]));
        $scheduleReport->assertOk()
            ->assertSee('Third-Party Contractor Schedule')
            ->assertSee('Third-Party Contractor assignment')
            ->assertSee('Contractor Engr. Cruz');

        // 4. Step 1: Inspection Complete
        $inspFile = UploadedFile::fake()->create('inspection-report.jpg', 100, 'image/jpeg');
        $this->actingAs($this->pmManager)->post(route('requests.in-house.inspection-complete', $this->propertyRequest), [
            'inspection_files' => [$inspFile],
            'remarks' => 'Inspection completed by contractor.',
        ])->assertSessionHasNoErrors();

        $fresh = $this->propertyRequest->fresh();
        $this->assertNotNull($fresh->in_house_inspection_completed_at);

        // 5. Step 2: Work Order
        $this->actingAs($this->pmManager)->patch(route('requests.in-house.work-order', $this->propertyRequest), [
            'in_house_work_order' => 'Replace expansion valve and recharge refrigerant.',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->pmManager)->patchJson(route('requests.in-house.schedule', [$this->propertyRequest, 'work-order']), [
            'in_house_personnel' => ['Contractor HVAC Specialist'],
            'schedule_start_date' => today()->addDays(2)->toDateString(),
            'schedule_end_date' => today()->addDays(3)->toDateString(),
        ])->assertOk();

        $showWorkOrder = $this->actingAs($this->pmManager)->get(route('requests.show', $this->propertyRequest));
        $showWorkOrder->assertOk()->assertSee('Third-Party Contractor Schedule (Contractor HVAC Specialist)');

        $woFile = UploadedFile::fake()->create('work-order-signed.pdf', 150, 'application/pdf');
        $this->actingAs($this->pmManager)->post(route('requests.in-house.work-order-complete', $this->propertyRequest), [
            'work_order_files' => [$woFile],
            'remarks' => 'Contractor finished the valve replacement.',
        ])->assertSessionHasNoErrors();

        $fresh = $this->propertyRequest->fresh();
        $this->assertNotNull($fresh->in_house_work_order_completed_at);

        // 6. Step 3: Completion / Service Report
        $reportFile = UploadedFile::fake()->create('contractor-service-report.pdf', 200, 'application/pdf');
        $this->actingAs($this->pmManager)->post(route('requests.in-house.completion', $this->propertyRequest), [
            'completion_files' => [$reportFile],
            'remarks' => 'All AC works verified by PM Manager.',
        ])->assertSessionHasNoErrors();

        $fresh = $this->propertyRequest->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertNotNull($fresh->completed_at);
        $this->assertNotNull($fresh->in_house_completed_at);
    }

    public function test_dial_a_cannot_access_others_request(): void
    {
        $this->propertyRequest->update([
            'assignment_type' => 'others',
            'assignment_type_other' => 'External Contractor',
            'assignment_phase' => 'proceeded',
            'assignment_proceeded_at' => now(),
        ]);

        $response = $this->actingAs($this->dialA)->get(route('requests.show', $this->propertyRequest));
        $response->assertForbidden();
    }

    public function test_requests_index_filter_by_others(): void
    {
        $this->propertyRequest->update([
            'assignment_type' => 'others',
            'assignment_type_other' => 'External Contractor',
            'assignment_phase' => 'proceeded',
            'assignment_proceeded_at' => now(),
        ]);

        $response = $this->actingAs($this->pmManager)->get(route('requests.index', ['assign_type' => 'others']));
        $response->assertOk();
        $response->assertSee($this->propertyRequest->reference_no);

        $responseDialA = $this->actingAs($this->pmManager)->get(route('requests.index', ['assign_type' => 'dial_a']));
        $responseDialA->assertOk();
        $responseDialA->assertDontSee($this->propertyRequest->reference_no);
    }
}
