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

class DialAActivityRemarksTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $dialA;
    private User $manager;
    private User $dealerUser;
    private Dealer $dealer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DealerSeeder::class);
        Storage::fake('local');

        $this->admin = User::factory()->create(['role' => 'admin', 'name' => 'Admin User']);
        $this->dialA = User::factory()->create(['role' => 'dial_a', 'name' => 'Dial-A Lead']);
        $this->manager = User::factory()->create(['role' => 'pm_manager', 'name' => 'PM Manager']);
        $this->dealer = Dealer::first();
        $this->dealerUser = User::factory()->create(['role' => 'dealer', 'dealer_id' => $this->dealer->id]);
    }

    private function createBaseRequest(array $overrides = []): PropertyRequest
    {
        return PropertyRequest::create(array_merge([
            'reference_no' => 'GPM-20260924-0001',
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
            'description' => 'Test Dial-A activity optional remarks workflow.',
            'request_date' => today(),
            'due_date' => today()->addDays(7),
            'status' => 'pending',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
        ], $overrides));
    }

    public function test_dial_a_sees_remarks_field_in_inspection_attaching_portion(): void
    {
        $propertyRequest = $this->createBaseRequest([
            'inspection_date' => today()->subDay(),
            'inspection_start_time' => '08:00',
            'representative_1' => 'Dial-A Rep 1',
        ]);

        $response = $this->actingAs($this->dialA)->get(route('requests.show', $propertyRequest));
        $response->assertOk();
        $response->assertSee('id="inspection-complete-form"', false);
        $response->assertSee('id="inspection_remarks"', false);
        $response->assertSee('Remarks<em>*</em>', false);
    }

    public function test_inspection_completion_saves_optional_remarks(): void
    {
        $propertyRequest = $this->createBaseRequest([
            'inspection_date' => today()->subDay(),
            'inspection_start_time' => '08:00',
            'representative_1' => 'Dial-A Rep 1',
        ]);

        $file = UploadedFile::fake()->create('inspection-findings.pdf', 300, 'application/pdf');

        $response = $this->actingAs($this->dialA)->patch(route('requests.inspection.complete', $propertyRequest), [
            'inspection_date' => today()->subDay()->format('Y-m-d'),
            'inspection_end_date' => today()->format('Y-m-d'),
            'inspection_start_time' => '08:00',
            'inspection_end_time' => '09:30',
            'inspection_representatives' => ['Dial-A Rep 1'],
            'inspection_files' => [$file],
            'remarks' => 'Site inspected thoroughly. Breaker panel replaced.',
        ]);

        $response->assertRedirect();
        $propertyRequest->refresh();

        $this->assertNotNull($propertyRequest->inspection_completed_at);
        $this->assertSame('Site inspected thoroughly. Breaker panel replaced.', $propertyRequest->inspection_remarks);

        // Verify remarks recorded in AuditLog
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'inspection_completed',
            'subject_id' => $propertyRequest->id,
        ]);
        $latestLog = AuditLog::where('action', 'inspection_completed')->where('subject_id', $propertyRequest->id)->latest()->first();
        $this->assertSame('Site inspected thoroughly. Breaker panel replaced.', $latestLog->metadata['remarks'] ?? null);

        // Verify remarks visible in UI for Dial-A, Manager, and Dealer
        $dialAView = $this->actingAs($this->dialA)->get(route('requests.show', $propertyRequest));
        $dialAView->assertOk()->assertSee('Site inspected thoroughly. Breaker panel replaced.');

        $managerView = $this->actingAs($this->manager)->get(route('requests.show', $propertyRequest));
        $managerView->assertOk()->assertSee('Site inspected thoroughly. Breaker panel replaced.');

        $dealerView = $this->actingAs($this->dealerUser)->get(route('requests.show', $propertyRequest));
        $dealerView->assertOk()->assertSee('Site inspected thoroughly. Breaker panel replaced.');
    }

    public function test_inspection_completion_without_remarks_succeeds(): void
    {
        $propertyRequest = $this->createBaseRequest([
            'inspection_date' => today()->subDay(),
            'inspection_start_time' => '08:00',
            'representative_1' => 'Dial-A Rep 1',
        ]);

        $file = UploadedFile::fake()->create('inspection-findings.pdf', 300, 'application/pdf');

        $response = $this->actingAs($this->dialA)->patch(route('requests.inspection.complete', $propertyRequest), [
            'inspection_date' => today()->subDay()->format('Y-m-d'),
            'inspection_end_date' => today()->format('Y-m-d'),
            'inspection_start_time' => '08:00',
            'inspection_end_time' => '09:30',
            'inspection_representatives' => ['Dial-A Rep 1'],
            'inspection_files' => [$file],
        ]);

        $response->assertRedirect();
        $propertyRequest->refresh();
        $this->assertNotNull($propertyRequest->inspection_completed_at);
        $this->assertNull($propertyRequest->inspection_remarks);
    }

    public function test_dial_a_sees_remarks_field_in_work_order_attaching_portion(): void
    {
        $propertyRequest = $this->createBaseRequest([
            'inspection_date' => today()->subDays(2),
            'inspection_completed_at' => now()->subDays(2),
            'work_order_start_date' => today()->subDay(),
            'work_order_start_time' => '09:00',
            'work_order_representatives' => ['Dial-A Tech 1'],
        ]);

        $response = $this->actingAs($this->dialA)->get(route('requests.show', $propertyRequest));
        $response->assertOk();
        $response->assertSee('data-work-order-completion-form', false);
        $response->assertSee('id="work_order_remarks"', false);
        $response->assertSee('Remarks<em>*</em>', false);
    }

    public function test_work_order_completion_saves_optional_remarks(): void
    {
        $propertyRequest = $this->createBaseRequest([
            'inspection_date' => today()->subDays(2),
            'inspection_completed_at' => now()->subDays(2),
            'work_order_start_date' => today()->subDay(),
            'work_order_start_time' => '09:00',
            'work_order_representatives' => ['Dial-A Tech 1'],
        ]);

        $file = UploadedFile::fake()->create('work-order-signed.pdf', 400, 'application/pdf');

        $response = $this->actingAs($this->dialA)->post(route('requests.work-order.complete', $propertyRequest), [
            'work_order_start_date' => today()->subDay()->format('Y-m-d'),
            'work_order_end_date' => today()->format('Y-m-d'),
            'work_order_start_time' => '09:00:00',
            'work_order_end_time' => '17:00:00',
            'work_order_representatives' => ['Dial-A Tech 1'],
            'work_order_files' => [$file],
            'remarks' => 'All rewiring finished per scope.',
        ]);

        $response->assertRedirect();
        $propertyRequest->refresh();

        $this->assertNotNull($propertyRequest->work_order_completed_at);
        $this->assertSame('All rewiring finished per scope.', $propertyRequest->work_order_remarks);

        // Verify remarks recorded in AuditLog
        $latestLog = AuditLog::where('action', 'work_order_completed')->where('subject_id', $propertyRequest->id)->latest()->first();
        $this->assertSame('All rewiring finished per scope.', $latestLog->metadata['remarks'] ?? null);

        // Verify remarks visible in UI
        $dialAView = $this->actingAs($this->dialA)->get(route('requests.show', $propertyRequest));
        $dialAView->assertOk()->assertSee('All rewiring finished per scope.');

        $managerView = $this->actingAs($this->manager)->get(route('requests.show', $propertyRequest));
        $managerView->assertOk()->assertSee('All rewiring finished per scope.');

        $dealerView = $this->actingAs($this->dealerUser)->get(route('requests.show', $propertyRequest));
        $dealerView->assertOk()->assertSee('All rewiring finished per scope.');
    }

    public function test_dial_a_sees_remarks_field_in_service_report_attaching_portion(): void
    {
        $propertyRequest = $this->createBaseRequest([
            'inspection_date' => today()->subDays(2),
            'inspection_completed_at' => now()->subDays(2),
            'work_order_start_date' => today()->subDay(),
            'work_order_completed_at' => now()->subDay(),
        ]);

        $response = $this->actingAs($this->dialA)->get(route('requests.show', $propertyRequest));
        $response->assertOk();
        $response->assertSee('id="service_report_remarks"', false);
        $response->assertSee('Remarks (optional)');
    }

    public function test_service_report_upload_saves_optional_remarks(): void
    {
        $propertyRequest = $this->createBaseRequest([
            'inspection_date' => today()->subDays(2),
            'inspection_completed_at' => now()->subDays(2),
            'work_order_start_date' => today()->subDay(),
            'work_order_completed_at' => now()->subDay(),
        ]);

        $file = UploadedFile::fake()->create('service-report.pdf', 500, 'application/pdf');

        $response = $this->actingAs($this->dialA)->post(route('requests.service-report.upload', $propertyRequest), [
            'service_report_files' => [$file],
            'remarks' => 'Final service report signed by branch manager.',
        ]);

        $response->assertRedirect();
        $propertyRequest->refresh();

        $this->assertNotNull($propertyRequest->service_report_completed_at);
        $this->assertSame('Final service report signed by branch manager.', $propertyRequest->service_report_remarks);

        // Verify remarks recorded in AuditLog
        $latestLog = AuditLog::where('action', 'service_report_uploaded')->where('subject_id', $propertyRequest->id)->latest()->first();
        $this->assertSame('Final service report signed by branch manager.', $latestLog->metadata['remarks'] ?? null);

        // Now test finishing the request
        $finishResponse = $this->actingAs($this->dialA)->post(route('requests.finish', $propertyRequest));
        $finishResponse->assertRedirect();
        $propertyRequest->refresh();

        $this->assertSame('completed', $propertyRequest->status);
        $this->assertSame('Final service report signed by branch manager.', $propertyRequest->service_report_remarks);

        // Verify activity_progress attribute contains remarks
        $activityProgress = $propertyRequest->activity_progress;
        $this->assertSame('Final service report signed by branch manager.', $activityProgress[2]['remarks'] ?? null);

        // Verify visible in UI
        $dialAView = $this->actingAs($this->dialA)->get(route('requests.show', $propertyRequest));
        $dialAView->assertOk()->assertSee('Final service report signed by branch manager.');

        $managerView = $this->actingAs($this->manager)->get(route('requests.show', $propertyRequest));
        $managerView->assertOk()->assertSee('Final service report signed by branch manager.');

        $dealerView = $this->actingAs($this->dealerUser)->get(route('requests.show', $propertyRequest));
        $dealerView->assertOk()->assertSee('Final service report signed by branch manager.');
    }
}
