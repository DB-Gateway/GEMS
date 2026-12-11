<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\User;
use Database\Seeders\DealerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StepByStepUndoTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $dialA;
    private User $pmManager;
    private User $dealerUser;
    private Dealer $dealer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DealerSeeder::class);
        Storage::fake('local');

        $this->admin = User::factory()->create([
            'role' => 'admin',
            'name' => 'Admin Boss',
            'password' => bcrypt('AdminPassword123!'),
        ]);

        $this->dialA = User::factory()->create([
            'role' => 'dial_a',
            'name' => 'Dial-A Tech',
            'password' => bcrypt('DialAPassword123!'),
        ]);

        $this->pmManager = User::factory()->create([
            'role' => 'pm_manager',
            'name' => 'PM Leader',
            'password' => bcrypt('ManagerPassword123!'),
        ]);

        $this->dealer = Dealer::first();
        $this->dealerUser = User::factory()->create([
            'role' => 'dealer',
            'dealer_id' => $this->dealer->id,
            'password' => bcrypt('DealerPassword123!'),
        ]);
    }

    private function createDialARequest(): PropertyRequest
    {
        return PropertyRequest::create([
            'reference_no' => 'REQ-DIAL-STEP-01',
            'dealer_id' => $this->dealer->id,
            'dealer_name' => $this->dealer->brand ?: $this->dealer->name,
            'submitted_by' => $this->dealerUser->id,
            'assigned_support_id' => $this->dialA->id,
            'submitter_name' => $this->dealerUser->name,
            'designation' => 'Branch Staff',
            'branch' => $this->dealer->city ?: $this->dealer->branch,
            'area' => $this->dealer->area,
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Dial-A step undo test request.',
            'request_date' => today(),
            'due_date' => today()->addDays(7),
            'status' => 'pending',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
            'assignment_proceeded_at' => now(),
        ]);
    }

    private function createInHouseRequest(): PropertyRequest
    {
        return PropertyRequest::create([
            'reference_no' => 'REQ-INHOUSE-STEP-01',
            'dealer_id' => $this->dealer->id,
            'dealer_name' => $this->dealer->brand ?: $this->dealer->name,
            'submitted_by' => $this->dealerUser->id,
            'submitter_name' => $this->dealerUser->name,
            'designation' => 'Staff',
            'branch' => $this->dealer->city ?: $this->dealer->branch,
            'area' => $this->dealer->area,
            'request_type' => 'Carpentry & Woodworks',
            'priority' => 'regular',
            'description' => 'In-house step undo test request.',
            'request_date' => today(),
            'due_date' => today()->addDays(5),
            'status' => 'on_going',
            'assignment_type' => 'in_house',
            'assignment_phase' => 'proceeded',
            'assignment_proceeded_at' => now(),
        ]);
    }

    private function retainPhoto(PropertyRequest $request, string $category): void
    {
        $path = "request-attachments/{$category}/retained.png";
        Storage::put($path, 'retained photo');
        $request->attachments()->create([
            'category' => $category, 'path' => $path, 'original_name' => 'retained.png',
            'mime_type' => 'image/png', 'size' => 14,
        ]);
    }

    private function assertUploadOptional(string $html, string $id): void
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $input = $dom->getElementById($id);
        $this->assertNotNull($input, "Missing upload input {$id}");
        $this->assertFalse($input->hasAttribute('required'), "{$id} should accept retained attachments");
    }

    public function test_dial_a_can_complete_all_activities_again_using_retained_photos(): void
    {
        $this->travelTo(now()->setTime(14, 0));
        $request = $this->createDialARequest();
        $request->update([
            'inspection_date' => today(), 'inspection_start_time' => '08:00',
            'inspection_end_date' => today(), 'inspection_end_time' => '09:00',
            'inspection_completed_at' => now(), 'representative_1' => 'Inspector',
            'work_order_start_date' => today(), 'work_order_start_time' => '10:00',
            'work_order_completed_at' => now(), 'service_report_completed_at' => now(),
            'completed_at' => now(), 'status' => 'completed',
        ]);
        foreach (['inspection', 'work_order', 'service_report'] as $category) $this->retainPhoto($request, $category);
        foreach (['completion', 'service-report', 'work-order', 'work-order-schedule', 'inspection', 'inspection-schedule'] as $stage) {
            $this->actingAs($this->admin)->patch(route('requests.workflow.undo', [$request, $stage]), [
                'current_password' => 'AdminPassword123!',
            ])->assertSessionHasNoErrors();
        }
        $view = $this->actingAs($this->dialA)->get(route('requests.show', $request))->assertOk();
        $this->assertUploadOptional($view->getContent(), 'inspection_request_form_files');
        $this->patch(route('requests.inspection.date', $request), [
            'inspection_schedule_form' => 1, 'inspection_date' => today()->toDateString(),
            'inspection_start_time' => '08:00', 'inspection_representatives' => ['Inspector'],
        ])->assertSessionHasNoErrors();
        $view = $this->get(route('requests.show', $request))->assertOk();
        $this->assertUploadOptional($view->getContent(), 'inspection_files');
        $this->patch(route('requests.inspection.complete', $request), [
            'inspection_representatives' => ['Inspector'], 'remarks' => 'Inspection reconfirmed.',
        ])->assertSessionHasNoErrors();
        $view = $this->get(route('requests.show', $request))->assertOk();
        $this->assertUploadOptional($view->getContent(), 'work_order_request_form_files');
        $this->patch(route('requests.work-order.date', $request), [
            'work_order_schedule_form' => 1, 'work_order_start_date' => today()->toDateString(),
            'work_order_start_time' => '10:00', 'work_order_representatives' => ['Worker'],
        ])->assertSessionHasNoErrors();
        $view = $this->get(route('requests.show', $request))->assertOk();
        $this->assertUploadOptional($view->getContent(), 'work_order_files');
        $this->post(route('requests.work-order.complete', $request), [
            'work_order_start_date' => today()->toDateString(), 'work_order_end_date' => today()->toDateString(),
            'work_order_representatives' => ['Worker'], 'remarks' => 'Work reconfirmed.',
        ])->assertSessionHasNoErrors();
        $this->post(route('requests.service-report.complete', $request))->assertSessionHasNoErrors();
        $this->assertSame('completed', $request->fresh()->status);
        $this->assertSame(3, $request->attachments()->count());
        foreach ($request->attachments as $file) Storage::assertExists($file->path);
    }

    public function test_in_house_can_complete_all_activities_again_using_retained_photos(): void
    {
        $request = $this->createInHouseRequest();
        $request->update([
            'in_house_inspection_start_date' => today(), 'in_house_inspection_end_date' => today(),
            'in_house_inspection_completed_at' => now(), 'in_house_work_order_start_date' => today(),
            'in_house_work_order_end_date' => today(), 'in_house_work_order_completed_at' => now(),
            'in_house_completed_at' => now(), 'completed_at' => now(), 'status' => 'completed',
        ]);
        foreach (['in_house_inspection', 'in_house_work_order', 'in_house_completion'] as $category) $this->retainPhoto($request, $category);
        $this->actingAs($this->pmManager)->patch(route('requests.in-house.workflow.undo', [$request, 'inspection']), [
            'current_password' => 'ManagerPassword123!',
        ])->assertSessionHasNoErrors();
        $view = $this->get(route('requests.show', $request))->assertOk();
        $this->assertUploadOptional($view->getContent(), 'in_house_inspection_files');
        $this->post(route('requests.in-house.inspection-complete', $request))->assertSessionHasNoErrors();
        $request->refresh()->update(['in_house_work_order_start_date' => today(), 'in_house_work_order_end_date' => today()]);
        $view = $this->get(route('requests.show', $request))->assertOk();
        $this->assertUploadOptional($view->getContent(), 'in_house_work_order_files');
        $this->post(route('requests.in-house.work-order-complete', $request))->assertSessionHasNoErrors();
        $view = $this->get(route('requests.show', $request))->assertOk();
        $this->assertUploadOptional($view->getContent(), 'in_house_completion_files');
        $this->post(route('requests.in-house.completion', $request))->assertSessionHasNoErrors();
        $this->assertSame('completed', $request->fresh()->status);
        $this->assertSame(3, $request->attachments()->count());
        foreach ($request->attachments as $file) Storage::assertExists($file->path);
    }

    public function test_attachments_from_other_sections_do_not_satisfy_completion_requirements(): void
    {
        $dial = $this->createDialARequest();
        $dial->update(['inspection_date' => today(), 'work_order_start_date' => today()]);
        $house = $this->createInHouseRequest();
        $house->update(['in_house_inspection_start_date' => today(), 'in_house_work_order_start_date' => today()]);
        foreach ([$dial, $house] as $request) $this->retainPhoto($request, 'request');

        $this->actingAs($this->dialA)->patchJson(route('requests.inspection.complete', $dial))
            ->assertUnprocessable()->assertJsonValidationErrors('inspection_files');
        $dial->update(['inspection_completed_at' => now()]);
        $this->postJson(route('requests.work-order.complete', $dial))
            ->assertUnprocessable()->assertJsonValidationErrors('work_order_files');
        $dial->update(['work_order_completed_at' => now()]);
        $this->postJson(route('requests.service-report.complete', $dial))
            ->assertUnprocessable()->assertJsonValidationErrors('service_report');

        $this->actingAs($this->pmManager)->postJson(route('requests.in-house.inspection-complete', $house))
            ->assertUnprocessable()->assertJsonValidationErrors('inspection_files');
        $house->update(['in_house_inspection_completed_at' => now()]);
        $this->postJson(route('requests.in-house.work-order-complete', $house))
            ->assertUnprocessable()->assertJsonValidationErrors('work_order_files');
        $house->update(['in_house_work_order_completed_at' => now()]);
        $this->postJson(route('requests.in-house.completion', $house))
            ->assertUnprocessable()->assertJsonValidationErrors('completion_files');
        $this->assertNull($dial->fresh()->completed_at);
        $this->assertNull($house->fresh()->completed_at);
    }

    public function test_retained_photos_do_not_bypass_validation_of_new_uploads(): void
    {
        $dial = $this->createDialARequest();
        $dial->update(['inspection_date' => today(), 'inspection_completed_at' => now(), 'work_order_completed_at' => now()]);
        $house = $this->createInHouseRequest();
        $house->update(['in_house_inspection_start_date' => today(), 'in_house_work_order_completed_at' => now()]);
        foreach (['inspection', 'work_order', 'service_report'] as $category) $this->retainPhoto($dial, $category);
        foreach (['in_house_inspection', 'in_house_work_order', 'in_house_completion'] as $category) $this->retainPhoto($house, $category);
        $this->actingAs($this->dialA)->postJson(route('requests.service-report.complete', $dial), [
            'service_report_files' => [UploadedFile::fake()->create('bad.exe', 1)],
        ])->assertUnprocessable()->assertJsonValidationErrors('service_report_files.0');
        $this->actingAs($this->pmManager)->postJson(route('requests.in-house.completion', $house), [
            'completion_files' => [UploadedFile::fake()->create('bad.exe', 1)],
        ])->assertUnprocessable()->assertJsonValidationErrors('completion_files.0');
        $this->assertSame(3, $dial->attachments()->count());
        $this->assertSame(3, $house->attachments()->count());
    }

    public function test_dial_a_inspection_schedule_can_be_undone_by_administrator(): void
    {
        $request = $this->createDialARequest();

        // 1. Dial-A sets inspection date
        $this->actingAs($this->dialA)->patch(route('requests.inspection.date', $request), [
            'inspection_date' => today()->format('Y-m-d'),
            'inspection_representatives' => ['Inspector Alpha'],
        ])->assertRedirect();

        $request->refresh();
        $this->assertNotNull($request->inspection_date);
        $this->assertSame('Inspector Alpha', $request->representative_1);
        $this->assertSame('on_going', $request->status);

        // 2. Admin visits show page: sees "Undo Inspection Schedule"
        $adminView = $this->actingAs($this->admin)->get(route('requests.show', $request));
        $adminView->assertOk()
            ->assertSee('Undo Inspection Schedule')
            ->assertDontSee('Undo Inspection Completion')
            ->assertSee(route('requests.workflow.undo', [$request, 'inspection-schedule']), false);

        // Dial-A does NOT see undo button
        $dialAView = $this->actingAs($this->dialA)->get(route('requests.show', $request));
        $dialAView->assertDontSee('Undo Inspection Schedule');

        // 3. Admin undoes inspection schedule with password
        $undoResponse = $this->actingAs($this->admin)->patch(route('requests.workflow.undo', [$request, 'inspection-schedule']), [
            'current_password' => 'AdminPassword123!',
        ]);
        $undoResponse->assertRedirect();
        $undoResponse->assertSessionHas('status');

        $request->refresh();
        $this->assertNull($request->inspection_date);
        $this->assertNull($request->inspection_start_time);
        $this->assertNull($request->representative_1);
        $this->assertSame('pending', $request->status);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'workflow_step_undone',
            'subject_id' => $request->id,
            'subject_type' => 'PropertyRequest',
        ]);
    }

    public function test_dial_a_step_by_step_undo_from_inspection_completion_to_schedule(): void
    {
        $request = $this->createDialARequest();
        $file = UploadedFile::fake()->create('inspection.pdf', 200, 'application/pdf');

        // Set date and complete inspection
        $request->update([
            'inspection_date' => today(),
            'inspection_end_date' => today(),
            'inspection_start_time' => '08:00',
            'inspection_end_time' => '10:00',
            'representative_1' => 'Inspector Alpha',
            'inspection_completed_at' => now(),
            'status' => 'on_going',
        ]);
        $request->attachments()->create([
            'category' => 'inspection',
            'path' => 'request-attachments/inspection/sample.pdf',
            'original_name' => 'sample.pdf',
            'mime_type' => 'application/pdf',
            'size' => 100,
        ]);

        // Admin sees Undo Inspection
        $view1 = $this->actingAs($this->admin)->get(route('requests.show', $request));
        $view1->assertSee('Undo Inspection');

        // Step 1: Undo Inspection Completion
        $this->actingAs($this->admin)->patch(route('requests.workflow.undo', [$request, 'inspection']), [
            'current_password' => 'AdminPassword123!',
        ])->assertRedirect();

        $request->refresh();
        $this->assertNull($request->inspection_completed_at);
        $this->assertNotNull($request->inspection_date);
        $this->assertSame('Inspector Alpha', $request->representative_1);

        // Now Admin sees Undo Inspection Schedule!
        $view2 = $this->actingAs($this->admin)->get(route('requests.show', $request));
        $view2->assertSee('Undo Inspection Schedule');

        // Step 2: Undo Inspection Schedule
        $this->actingAs($this->admin)->patch(route('requests.workflow.undo', [$request, 'inspection-schedule']), [
            'current_password' => 'AdminPassword123!',
        ])->assertRedirect();

        $request->refresh();
        $this->assertNull($request->inspection_date);
        $this->assertNull($request->representative_1);
        $this->assertSame('pending', $request->status);
    }

    public function test_dial_a_work_order_schedule_and_completion_step_by_step_undo(): void
    {
        $request = $this->createDialARequest();
        $request->update([
            'inspection_date' => today(),
            'inspection_completed_at' => now(),
            'status' => 'on_going',
        ]);

        // 1. Set work order date
        $this->actingAs($this->dialA)->patch(route('requests.work-order.date', $request), [
            'work_order_start_date' => today()->format('Y-m-d'),
            'work_order_representatives' => ['Worker One'],
        ])->assertRedirect();

        $request->refresh();
        $this->assertNotNull($request->work_order_start_date);
        $this->assertNull($request->work_order_completed_at);

        // Admin sees Undo Work Order Schedule
        $adminView = $this->actingAs($this->admin)->get(route('requests.show', $request));
        $adminView->assertSee('Undo Work Order Schedule');

        // Complete work order
        $request->update([
            'work_order_end_date' => today(),
            'work_order_start_time' => '09:00:00',
            'work_order_end_time' => '11:00:00',
            'work_order_completed_at' => now(),
        ]);

        // Admin sees Undo Work Order
        $adminView2 = $this->actingAs($this->admin)->get(route('requests.show', $request));
        $adminView2->assertSee('Undo Work Order');

        // Step 1: Undo Work Order Completion
        $this->actingAs($this->admin)->patch(route('requests.workflow.undo', [$request, 'work-order']), [
            'current_password' => 'AdminPassword123!',
        ])->assertRedirect();

        $request->refresh();
        $this->assertNull($request->work_order_completed_at);
        $this->assertNotNull($request->work_order_start_date);

        // Step 2: Undo Work Order Schedule
        $this->actingAs($this->admin)->patch(route('requests.workflow.undo', [$request, 'work-order-schedule']), [
            'current_password' => 'AdminPassword123!',
        ])->assertRedirect();

        $request->refresh();
        $this->assertNull($request->work_order_start_date);
        $this->assertNull($request->work_order_representatives);
    }

    public function test_in_house_inspection_schedule_can_be_undone_by_administrator(): void
    {
        $request = $this->createInHouseRequest();

        // 1. PM Manager schedules in-house inspection
        $this->actingAs($this->pmManager)->patch(route('requests.in-house.schedule', [$request, 'inspection']), [
            'in_house_personnel' => ['Technician John'],
            'schedule_start_date' => today()->format('Y-m-d'),
            'schedule_end_date' => today()->addDays(2)->format('Y-m-d'),
        ])->assertRedirect();

        $request->refresh();
        $this->assertNotNull($request->in_house_inspection_start_date);
        $this->assertNull($request->in_house_inspection_completed_at);

        // 2. Admin visits: sees "Undo Inspection Schedule"
        $adminView = $this->actingAs($this->admin)->get(route('requests.show', $request));
        $adminView->assertSee('Undo Inspection Schedule')
            ->assertSee(route('requests.in-house.workflow.undo', [$request, 'inspection-schedule']), false);

        // PM Manager sees undo button
        $managerView = $this->actingAs($this->pmManager)->get(route('requests.show', $request));
        $managerView->assertSee('Undo Inspection Schedule');

        // 3. Admin undoes inspection schedule
        $response = $this->actingAs($this->admin)->patchJson(route('requests.in-house.workflow.undo', [$request, 'inspection-schedule']), [
            'current_password' => 'AdminPassword123!',
        ]);
        $response->assertOk();

        $request->refresh();
        $this->assertNull($request->in_house_inspection_start_date);
        $this->assertNull($request->in_house_inspection_end_date);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'in_house_workflow_step_undone',
            'subject_id' => $request->id,
            'subject_type' => 'PropertyRequest',
        ]);
    }

    public function test_in_house_work_order_schedule_can_be_undone_by_administrator(): void
    {
        $request = $this->createInHouseRequest();
        $request->update([
            'in_house_inspection_start_date' => today(),
            'in_house_inspection_end_date' => today()->addDay(),
            'in_house_inspection_completed_at' => now(),
        ]);

        // PM Manager schedules in-house work order
        $this->actingAs($this->pmManager)->patch(route('requests.in-house.schedule', [$request, 'work-order']), [
            'in_house_personnel' => ['Technician Team'],
            'schedule_start_date' => today()->format('Y-m-d'),
            'schedule_end_date' => today()->addDays(3)->format('Y-m-d'),
        ])->assertRedirect();

        $request->refresh();
        $this->assertNotNull($request->in_house_work_order_start_date);
        $this->assertNull($request->in_house_work_order_completed_at);

        // Admin visits: sees "Undo Work Order Schedule"
        $adminView = $this->actingAs($this->admin)->get(route('requests.show', $request));
        $adminView->assertSee('Undo Work Order Schedule')
            ->assertSee(route('requests.in-house.workflow.undo', [$request, 'work-order-schedule']), false);

        // Admin undoes work order schedule
        $response = $this->actingAs($this->admin)->patchJson(route('requests.in-house.workflow.undo', [$request, 'work-order-schedule']), [
            'current_password' => 'AdminPassword123!',
        ]);
        $response->assertOk();

        $request->refresh();
        $this->assertNull($request->in_house_work_order_start_date);
        $this->assertNull($request->in_house_work_order_end_date);
    }

    public function test_undo_requires_correct_password_for_new_stages(): void
    {
        $dialARequest = $this->createDialARequest();
        $dialARequest->update(['inspection_date' => today()]);

        // Without password
        $this->actingAs($this->admin)->patch(route('requests.workflow.undo', [$dialARequest, 'inspection-schedule']), [])
            ->assertSessionHasErrors('current_password');

        // With wrong password
        $this->actingAs($this->admin)->patch(route('requests.workflow.undo', [$dialARequest, 'inspection-schedule']), [
            'current_password' => 'WrongSecret!',
        ])->assertSessionHasErrors('current_password');

        $inHouseRequest = $this->createInHouseRequest();
        $inHouseRequest->update([
            'in_house_inspection_start_date' => today(),
            'in_house_inspection_end_date' => today()->addDay(),
        ]);

        $this->actingAs($this->admin)->patchJson(route('requests.in-house.workflow.undo', [$inHouseRequest, 'inspection-schedule']), [
            'current_password' => 'WrongSecret!',
        ])->assertUnprocessable();
    }

    public function test_pm_manager_can_undo_dial_a_workflow_step_by_step_and_cannot_delete_request(): void
    {
        $request = $this->createDialARequest();
        $request->update([
            'inspection_date' => today(),
            'inspection_completed_at' => now(),
            'work_order_start_date' => today(),
            'work_order_completed_at' => now(),
            'service_report_completed_at' => now(),
            'completed_at' => now(),
            'status' => 'completed',
        ]);

        // PM Manager visits show page: sees Undo Completion, but NOT Delete Request
        $managerView = $this->actingAs($this->pmManager)->get(route('requests.show', $request));
        $managerView->assertOk()
            ->assertSee('Undo Completion')
            ->assertDontSee('Delete Request')
            ->assertSee('id="adminPasswordOverlay"', false);

        // PM Manager cannot delete the request
        $this->actingAs($this->pmManager)->delete(route('requests.destroy', $request), [
            'current_password' => 'ManagerPassword123!',
        ])->assertForbidden();

        // 1. Undo Completion
        $this->actingAs($this->pmManager)->patch(route('requests.workflow.undo', [$request, 'completion']), [
            'current_password' => 'ManagerPassword123!',
        ])->assertRedirect();
        $request->refresh();
        $this->assertNull($request->completed_at);
        $this->assertSame('on_going', $request->status);

        // 2. Undo Service Report
        $this->actingAs($this->pmManager)->patch(route('requests.workflow.undo', [$request, 'service-report']), [
            'current_password' => 'ManagerPassword123!',
        ])->assertRedirect();
        $request->refresh();
        $this->assertNull($request->service_report_completed_at);

        // 3. Undo Work Order Completion
        $this->actingAs($this->pmManager)->patch(route('requests.workflow.undo', [$request, 'work-order']), [
            'current_password' => 'ManagerPassword123!',
        ])->assertRedirect();
        $request->refresh();
        $this->assertNull($request->work_order_completed_at);

        // 4. Undo Work Order Schedule
        $this->actingAs($this->pmManager)->patch(route('requests.workflow.undo', [$request, 'work-order-schedule']), [
            'current_password' => 'ManagerPassword123!',
        ])->assertRedirect();
        $request->refresh();
        $this->assertNull($request->work_order_start_date);

        // 5. Undo Inspection Completion
        $this->actingAs($this->pmManager)->patch(route('requests.workflow.undo', [$request, 'inspection']), [
            'current_password' => 'ManagerPassword123!',
        ])->assertRedirect();
        $request->refresh();
        $this->assertNull($request->inspection_completed_at);

        // 6. Undo Inspection Schedule
        $this->actingAs($this->pmManager)->patch(route('requests.workflow.undo', [$request, 'inspection-schedule']), [
            'current_password' => 'ManagerPassword123!',
        ])->assertRedirect();
        $request->refresh();
        $this->assertNull($request->inspection_date);
    }

    public function test_pm_manager_can_undo_in_house_steps(): void
    {
        $request = $this->createInHouseRequest();
        $request->update([
            'in_house_inspection_start_date' => today(),
            'in_house_inspection_end_date' => today()->addDay(),
            'in_house_inspection_completed_at' => now(),
            'in_house_work_order_start_date' => today()->addDays(2),
            'in_house_work_order_end_date' => today()->addDays(3),
            'in_house_work_order_completed_at' => now(),
            'in_house_completed_at' => now(),
            'completed_at' => now(),
            'status' => 'completed',
        ]);

        // PM Manager sees in-house undo buttons and modal, but NOT delete request
        $managerView = $this->actingAs($this->pmManager)->get(route('requests.show', $request));
        $managerView->assertOk()
            ->assertSee('Undo Service Report')
            ->assertDontSee('Delete Request');

        // PM Manager undoes completion
        $this->actingAs($this->pmManager)->patchJson(route('requests.in-house.workflow.undo', [$request, 'completion']), [
            'current_password' => 'ManagerPassword123!',
        ])->assertOk();
        $this->assertNull($request->fresh()->in_house_completed_at);

        // PM Manager undoes inspection
        $this->actingAs($this->pmManager)->patchJson(route('requests.in-house.workflow.undo', [$request, 'inspection']), [
            'current_password' => 'ManagerPassword123!',
        ])->assertOk();
        $this->assertNull($request->fresh()->in_house_inspection_completed_at);
    }

    public function test_pm_manager_can_undo_assignment_after_proceed_when_no_workflow_steps_active(): void
    {
        $request = $this->createDialARequest();

        // PM Manager views request: sees "Undo Assigned" button at request-assignment
        $view = $this->actingAs($this->pmManager)->get(route('requests.show', $request));
        $view->assertOk()
            ->assertSee('Undo Assigned')
            ->assertDontSee('To undo the assignment, the in-progress workflow steps must be undone first.');

        // Non-PM roles cannot undo assignment
        $pmAdmin = User::factory()->create(['role' => 'pm_admin', 'password' => bcrypt('PmAdminPass123!')]);
        $this->actingAs($pmAdmin)->postJson(route('requests.assignment.undo', $request), [
            'current_password' => 'PmAdminPass123!',
        ])->assertForbidden();

        $this->actingAs($this->dialA)->postJson(route('requests.assignment.undo', $request), [
            'current_password' => 'DialAPassword123!',
        ])->assertForbidden();

        // PM Manager with wrong password fails
        $this->actingAs($this->pmManager)->postJson(route('requests.assignment.undo', $request), [
            'current_password' => 'WrongPassword!',
        ])->assertUnprocessable();

        // PM Manager with correct password succeeds
        $response = $this->actingAs($this->pmManager)->post(route('requests.assignment.undo', $request), [
            'current_password' => 'ManagerPassword123!',
        ]);
        $response->assertRedirect();
        $response->assertSessionHas('status', 'Assignment undone. The PM team can edit priority, remarks, and assignment again.');

        $request->refresh();
        $this->assertTrue($request->isAwaitingPmReview());
        $this->assertSame('unassigned', $request->assignment_phase);
        $this->assertNull($request->assignment_proceeded_at);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'request_assignment_undone',
            'subject_id' => $request->id,
            'subject_type' => 'PropertyRequest',
        ]);
    }

    public function test_undo_assignment_requires_workflow_steps_to_be_undone_first_as_prerequisites(): void
    {
        // 1. In-House request with inspection schedule
        $inHouseRequest = $this->createInHouseRequest();
        $inHouseRequest->update([
            'in_house_inspection_start_date' => today(),
            'in_house_inspection_end_date' => today()->addDay(),
        ]);

        // In UI, Undo Assigned button is NOT rendered; no prerequisite message is displayed
        $view1 = $this->actingAs($this->pmManager)->get(route('requests.show', $inHouseRequest));
        $view1->assertOk()
            ->assertDontSee('Undo Inspection Schedule before undoing the assignment.')
            ->assertDontSee('before undoing the assignment.')
            ->assertDontSee('data-action-title="Undo Assigned"', false);

        // Attempting to post to requests.assignment.undo directly fails with prerequisite validation error
        $this->actingAs($this->pmManager)->postJson(route('requests.assignment.undo', $inHouseRequest), [
            'current_password' => 'ManagerPassword123!',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['assignment'])
            ->assertJsonFragment(['assignment' => ['Undo Inspection Schedule before undoing the assignment.']]);

        // Undo Inspection Schedule
        $this->actingAs($this->pmManager)->patchJson(route('requests.in-house.workflow.undo', [$inHouseRequest, 'inspection-schedule']), [
            'current_password' => 'ManagerPassword123!',
        ])->assertOk();

        // Now PM Manager can undo assignment!
        $this->actingAs($this->pmManager)->postJson(route('requests.assignment.undo', $inHouseRequest), [
            'current_password' => 'ManagerPassword123!',
        ])->assertOk();
        $this->assertTrue($inHouseRequest->fresh()->isAwaitingPmReview());

        // 2. Dial-A request with inspection date
        $dialARequest = $this->createDialARequest();
        $dialARequest->update(['inspection_date' => today()]);

        // Attempting to undo assignment fails with prerequisite error
        $this->actingAs($this->pmManager)->postJson(route('requests.assignment.undo', $dialARequest), [
            'current_password' => 'ManagerPassword123!',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['assignment'])
            ->assertJsonFragment(['assignment' => ['Undo Inspection Schedule before undoing the assignment.']]);

        // Undo Inspection Schedule
        $this->actingAs($this->pmManager)->patch(route('requests.workflow.undo', [$dialARequest, 'inspection-schedule']), [
            'current_password' => 'ManagerPassword123!',
        ])->assertRedirect();

        // Now PM Manager can undo assignment!
        $this->actingAs($this->pmManager)->post(route('requests.assignment.undo', $dialARequest), [
            'current_password' => 'ManagerPassword123!',
        ])->assertRedirect();
        $this->assertTrue($dialARequest->fresh()->isAwaitingPmReview());
    }

    public function test_dial_a_undo_workflow_step_by_step_all_the_way_to_undo_assignment(): void
    {
        $request = $this->createDialARequest();
        $request->update([
            'inspection_date' => today(),
            'inspection_completed_at' => now(),
            'work_order_start_date' => today(),
            'work_order_completed_at' => now(),
            'service_report_completed_at' => now(),
            'completed_at' => now(),
            'status' => 'completed',
        ]);

        // Initial state: Only Undo Completion is visible. Upper undo buttons are hidden!
        $viewInitial = $this->actingAs($this->pmManager)->get(route('requests.show', $request));
        $viewInitial->assertOk()
            ->assertSee('Undo Completion')
            ->assertDontSee(route('requests.workflow.undo', [$request, 'service-report']), false)
            ->assertDontSee(route('requests.workflow.undo', [$request, 'work-order']), false)
            ->assertDontSee(route('requests.workflow.undo', [$request, 'work-order-schedule']), false)
            ->assertDontSee(route('requests.workflow.undo', [$request, 'inspection']), false)
            ->assertDontSee(route('requests.workflow.undo', [$request, 'inspection-schedule']), false)
            ->assertDontSee('data-action-title="Undo Assigned"', false)
            ->assertDontSee('before undoing the assignment.');

        // Step 1: Undo Completion
        $this->actingAs($this->pmManager)->patch(route('requests.workflow.undo', [$request, 'completion']), [
            'current_password' => 'ManagerPassword123!',
        ])->assertRedirect();

        // After Step 1: Only Undo Service Report is visible. Upper undo buttons are hidden!
        $viewStep1 = $this->actingAs($this->pmManager)->get(route('requests.show', $request));
        $viewStep1->assertOk()
            ->assertDontSee(route('requests.workflow.undo', [$request, 'completion']), false)
            ->assertSee('Undo Service Report')
            ->assertDontSee(route('requests.workflow.undo', [$request, 'work-order']), false)
            ->assertDontSee(route('requests.workflow.undo', [$request, 'work-order-schedule']), false)
            ->assertDontSee(route('requests.workflow.undo', [$request, 'inspection']), false)
            ->assertDontSee(route('requests.workflow.undo', [$request, 'inspection-schedule']), false)
            ->assertDontSee('data-action-title="Undo Assigned"', false)
            ->assertDontSee('before undoing the assignment.');

        // Step 2: Undo Service Report
        $this->actingAs($this->pmManager)->patch(route('requests.workflow.undo', [$request, 'service-report']), [
            'current_password' => 'ManagerPassword123!',
        ])->assertRedirect();

        // After Step 2: Only Undo Work Order is visible. Upper undo buttons are hidden!
        $viewStep2 = $this->actingAs($this->pmManager)->get(route('requests.show', $request));
        $viewStep2->assertOk()
            ->assertDontSee(route('requests.workflow.undo', [$request, 'service-report']), false)
            ->assertSee('Undo Work Order')
            ->assertDontSee(route('requests.workflow.undo', [$request, 'work-order-schedule']), false)
            ->assertDontSee(route('requests.workflow.undo', [$request, 'inspection']), false)
            ->assertDontSee(route('requests.workflow.undo', [$request, 'inspection-schedule']), false)
            ->assertDontSee('data-action-title="Undo Assigned"', false)
            ->assertDontSee('before undoing the assignment.');

        // Step 3: Undo Work Order
        $this->actingAs($this->pmManager)->patch(route('requests.workflow.undo', [$request, 'work-order']), [
            'current_password' => 'ManagerPassword123!',
        ])->assertRedirect();

        // After Step 3: Only Undo Work Order Schedule is visible. Upper undo buttons are hidden!
        $viewStep3 = $this->actingAs($this->pmManager)->get(route('requests.show', $request));
        $viewStep3->assertOk()
            ->assertDontSee(route('requests.workflow.undo', [$request, 'work-order']), false)
            ->assertSee('Undo Work Order Schedule')
            ->assertDontSee(route('requests.workflow.undo', [$request, 'inspection']), false)
            ->assertDontSee(route('requests.workflow.undo', [$request, 'inspection-schedule']), false)
            ->assertDontSee('data-action-title="Undo Assigned"', false)
            ->assertDontSee('before undoing the assignment.');

        // Step 4: Undo Work Order Schedule
        $this->actingAs($this->pmManager)->patch(route('requests.workflow.undo', [$request, 'work-order-schedule']), [
            'current_password' => 'ManagerPassword123!',
        ])->assertRedirect();

        // After Step 4: Only Undo Inspection is visible. Upper undo buttons are hidden!
        $viewStep4 = $this->actingAs($this->pmManager)->get(route('requests.show', $request));
        $viewStep4->assertOk()
            ->assertDontSee(route('requests.workflow.undo', [$request, 'work-order-schedule']), false)
            ->assertSee('Undo Inspection')
            ->assertDontSee(route('requests.workflow.undo', [$request, 'inspection-schedule']), false)
            ->assertDontSee('data-action-title="Undo Assigned"', false)
            ->assertDontSee('before undoing the assignment.');

        // Step 5: Undo Inspection
        $this->actingAs($this->pmManager)->patch(route('requests.workflow.undo', [$request, 'inspection']), [
            'current_password' => 'ManagerPassword123!',
        ])->assertRedirect();

        // After Step 5: Only Undo Inspection Schedule is visible. Assignment undo is hidden!
        $viewStep5 = $this->actingAs($this->pmManager)->get(route('requests.show', $request));
        $viewStep5->assertOk()
            ->assertDontSee(route('requests.workflow.undo', [$request, 'inspection']), false)
            ->assertSee('Undo Inspection Schedule')
            ->assertDontSee('data-action-title="Undo Assigned"', false)
            ->assertDontSee('before undoing the assignment.');

        // Step 6: Undo Inspection Schedule
        $this->actingAs($this->pmManager)->patch(route('requests.workflow.undo', [$request, 'inspection-schedule']), [
            'current_password' => 'ManagerPassword123!',
        ])->assertRedirect();

        // Step 7: All workflow steps undone -> Undo Assigned at request-assignment is now visible!
        $this->actingAs($this->pmManager)->get(route('requests.show', $request))
            ->assertOk()
            ->assertSee('Undo Assigned')
            ->assertDontSee('before undoing the assignment.');

        $this->actingAs($this->pmManager)->post(route('requests.assignment.undo', $request), [
            'current_password' => 'ManagerPassword123!',
        ])->assertRedirect();

        $request->refresh();
        $this->assertTrue($request->isAwaitingPmReview());
    }
}
