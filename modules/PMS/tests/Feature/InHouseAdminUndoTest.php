<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InHouseAdminUndoTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $manager;
    private User $pmAdmin;
    private User $dealerUser;
    private PropertyRequest $propertyRequest;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->admin = User::factory()->create([
            'role' => 'admin',
            'password' => bcrypt('AdminSecret123!'),
        ]);

        $this->manager = User::factory()->create([
            'role' => 'pm_manager',
            'password' => bcrypt('ManagerSecret123!'),
        ]);

        $this->pmAdmin = User::factory()->create([
            'role' => 'pm_admin',
            'password' => bcrypt('PmAdminSecret123!'),
        ]);

        $dealer = Dealer::create([
            'source_no' => 901,
            'name' => 'Gateway Chevrolet Pasig',
            'brand' => 'Chevrolet',
            'city' => 'Pasig',
            'area' => 'Metro Manila',
        ]);

        $this->dealerUser = User::factory()->create([
            'role' => 'dealer',
            'dealer_id' => $dealer->id,
            'password' => bcrypt('DealerSecret123!'),
        ]);

        $this->propertyRequest = PropertyRequest::create([
            'reference_no' => 'REQ-ADM-UNDO-01',
            'dealer_id' => $dealer->id,
            'dealer_name' => $dealer->name,
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'submitted_by' => $this->dealerUser->id,
            'submitter_name' => $this->dealerUser->name,
            'designation' => 'Staff',
            'request_type' => 'Aircon Repair',
            'priority' => 'regular',
            'description' => 'Fix AC unit.',
            'request_date' => today(),
            'due_date' => today()->addDays(5),
            'status' => 'pending',
            'assignment_type' => 'in_house',
            'assignment_phase' => 'proceeded',
            'assignment_proceeded_at' => now(),
            'in_house_personnel' => 'Utilities | Maintenance A',
            'in_house_inspection_start_date' => '2026-10-01',
            'in_house_inspection_end_date' => '2026-10-02',
            'in_house_inspection_completed_at' => now()->subDays(3),
            'in_house_inspection_remarks' => 'Inspection notes retained.',
            'in_house_work_order_start_date' => '2026-10-03',
            'in_house_work_order_end_date' => '2026-10-04',
            'in_house_work_order' => 'Work order notes retained.',
            'in_house_work_order_completed_at' => now()->subDays(2),
            'in_house_completed_at' => now()->subDay(),
            'completed_at' => now()->subDay(),
        ]);
    }

    public function test_only_administrator_sees_in_house_undo_buttons_in_ui(): void
    {
        // 1. Administrator sees all undo controls and the admin password modal
        $adminView = $this->actingAs($this->admin)->get(route('requests.show', $this->propertyRequest));
        $adminView->assertOk()
            ->assertSee('Undo Inspection')
            ->assertSee('Undo Work Order')
            ->assertSee('Undo Service Report')
            ->assertSee(route('requests.in-house.workflow.undo', [$this->propertyRequest, 'inspection']), false)
            ->assertSee(route('requests.in-house.workflow.undo', [$this->propertyRequest, 'work-order']), false)
            ->assertSee(route('requests.in-house.workflow.undo', [$this->propertyRequest, 'completion']), false)
            ->assertSee('data-admin-password-form', false)
            ->assertSee('id="adminPasswordOverlay"', false);

        // 2. PM Manager sees undo buttons and password modal, but NOT delete request
        $managerView = $this->actingAs($this->manager)->get(route('requests.show', $this->propertyRequest));
        $managerView->assertOk()
            ->assertSee('Undo Inspection')
            ->assertSee('Undo Work Order')
            ->assertSee('Undo Service Report')
            ->assertSee(route('requests.in-house.workflow.undo', [$this->propertyRequest, 'inspection']), false)
            ->assertSee(route('requests.in-house.workflow.undo', [$this->propertyRequest, 'work-order']), false)
            ->assertSee(route('requests.in-house.workflow.undo', [$this->propertyRequest, 'completion']), false)
            ->assertSee('id="adminPasswordOverlay"', false)
            ->assertDontSee('Delete Request');

        // 3. PM Admin sees NO undo buttons on in-house steps
        $pmAdminView = $this->actingAs($this->pmAdmin)->get(route('requests.show', $this->propertyRequest));
        $pmAdminView->assertOk()
            ->assertDontSee('Undo Inspection')
            ->assertDontSee('Undo Work Order')
            ->assertDontSee('Undo Service Report');

        // 4. Dealer sees NO undo buttons
        $dealerView = $this->actingAs($this->dealerUser)->get(route('requests.show', $this->propertyRequest));
        $dealerView->assertOk()
            ->assertDontSee('Undo Inspection')
            ->assertDontSee('Undo Work Order')
            ->assertDontSee('Undo Service Report');
    }

    public function test_administrator_must_provide_correct_password_to_undo(): void
    {
        // Without password
        $this->actingAs($this->admin)->patchJson(route('requests.in-house.workflow.undo', [$this->propertyRequest, 'completion']), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('current_password');

        // With invalid password
        $this->actingAs($this->admin)->patchJson(route('requests.in-house.workflow.undo', [$this->propertyRequest, 'completion']), [
            'current_password' => 'WrongPassword!',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('current_password');

        $this->assertNotNull($this->propertyRequest->fresh()->in_house_completed_at);
    }

    public function test_administrator_can_undo_completion_step(): void
    {
        $response = $this->actingAs($this->admin)->patchJson(route('requests.in-house.workflow.undo', [$this->propertyRequest, 'completion']), [
            'current_password' => 'AdminSecret123!',
        ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Service Report was undone. Saved files and entered details were retained.',
            ]);

        $req = $this->propertyRequest->fresh();
        $this->assertNull($req->in_house_completed_at);
        $this->assertNull($req->completed_at);
        $this->assertSame('on_going', $req->status);

        // Work Order and Inspection remain completed
        $this->assertNotNull($req->in_house_work_order_completed_at);
        $this->assertNotNull($req->in_house_inspection_completed_at);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'in_house_workflow_step_undone',
            'subject_id' => $req->id,
            'subject_type' => 'PropertyRequest',
        ]);
    }

    public function test_administrator_can_undo_work_order_and_cascades_to_completion(): void
    {
        $response = $this->actingAs($this->admin)->patchJson(route('requests.in-house.workflow.undo', [$this->propertyRequest, 'work-order']), [
            'current_password' => 'AdminSecret123!',
        ]);

        $response->assertOk();

        $req = $this->propertyRequest->fresh();
        $this->assertNull($req->in_house_work_order_completed_at);
        $this->assertNull($req->in_house_work_order_start_date);
        $this->assertNull($req->in_house_work_order_end_date);
        $this->assertNull($req->in_house_completed_at);
        $this->assertNull($req->completed_at);
        $this->assertSame('on_going', $req->status);

        // Previous text is retained
        $this->assertSame('Work order notes retained.', $req->in_house_work_order);
        // Inspection remains completed
        $this->assertNotNull($req->in_house_inspection_completed_at);
    }

    public function test_administrator_can_undo_inspection_and_cascades_all_downstream(): void
    {
        $response = $this->actingAs($this->admin)->patchJson(route('requests.in-house.workflow.undo', [$this->propertyRequest, 'inspection']), [
            'current_password' => 'AdminSecret123!',
        ]);

        $response->assertOk();

        $req = $this->propertyRequest->fresh();
        // Inspection completed is null
        $this->assertNull($req->in_house_inspection_completed_at);
        // Downstream work order and completion are reopened
        $this->assertNull($req->in_house_work_order_completed_at);
        $this->assertNull($req->in_house_work_order_start_date);
        $this->assertNull($req->in_house_work_order_end_date);
        $this->assertNull($req->in_house_completed_at);
        $this->assertNull($req->completed_at);
        $this->assertSame('on_going', $req->status);

        // Inspection remarks retained
        $this->assertSame('Inspection notes retained.', $req->in_house_inspection_remarks);
    }

    public function test_unauthorized_roles_cannot_call_in_house_undo_endpoint(): void
    {
        $dialA = User::factory()->create(['role' => 'dial_a']);

        foreach ([$this->dealerUser, $this->pmAdmin, $dialA] as $unauthorized) {
            $this->actingAs($unauthorized)->patchJson(route('requests.in-house.workflow.undo', [$this->propertyRequest, 'work-order']), [
                'current_password' => 'AnyPassword!',
            ])->assertForbidden();
        }
    }
}
