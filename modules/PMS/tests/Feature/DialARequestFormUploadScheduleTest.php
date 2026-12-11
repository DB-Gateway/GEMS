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

class DialARequestFormUploadScheduleTest extends TestCase
{
    use RefreshDatabase;

    private User $dialA;
    private User $dealerUser;
    private Dealer $dealer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DealerSeeder::class);
        Storage::fake('local');

        $this->dialA = User::factory()->create(['role' => 'dial_a', 'name' => 'Dial-A Lead']);
        $this->dealer = Dealer::first();
        $this->dealerUser = User::factory()->create(['role' => 'dealer', 'dealer_id' => $this->dealer->id]);
    }

    private function createDialARequest(array $overrides = []): PropertyRequest
    {
        return PropertyRequest::create(array_merge([
            'reference_no' => 'GPM-20260928-0001',
            'dealer_id' => $this->dealer->id,
            'dealer_name' => $this->dealer->brand ?: $this->dealer->name,
            'submitted_by' => $this->dealerUser->id,
            'assigned_support_id' => $this->dialA->id,
            'submitter_name' => $this->dealerUser->name,
            'designation' => 'Branch Staff',
            'branch' => $this->dealer->city ?: $this->dealer->branch,
            'area' => $this->dealer->area,
            'request_type' => 'General Repairs',
            'priority' => 'regular',
            'description' => 'Test request for Dial-A schedule request form upload.',
            'request_date' => today(),
            'due_date' => today()->addDays(7),
            'status' => 'pending',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
        ], $overrides));
    }

    public function test_dial_a_sees_upload_request_form_on_inspection_schedule_part(): void
    {
        $request = $this->createDialARequest();

        $response = $this->actingAs($this->dialA)->get(route('requests.show', $request));
        $response->assertOk();
        $response->assertSee('Upload Inspection/Work Order Request Form', false);
        $response->assertSee('id="inspection_request_form_files"', false);
        $response->assertSee('data-set-schedule-button', false);
        $response->assertSee('data-request-form-file', false);
    }

    public function test_dial_a_can_upload_request_form_when_setting_inspection_schedule(): void
    {
        $request = $this->createDialARequest();
        $file = UploadedFile::fake()->create('inspection-request-form.pdf', 300, 'application/pdf');

        $response = $this->actingAs($this->dialA)->patch(route('requests.inspection.date', $request), [
            'inspection_schedule_form' => '1',
            'inspection_date' => today()->format('Y-m-d'),
            'inspection_representatives' => ['Dial-A Inspector'],
            'inspection_request_form_files' => [$file],
        ]);

        $response->assertRedirect();
        $request->refresh();

        $this->assertSame(today()->format('Y-m-d'), $request->inspection_date->format('Y-m-d'));
        $this->assertSame('Dial-A Inspector', $request->representative_1);
        $this->assertCount(1, $request->inspectionFiles);
        $this->assertSame('inspection-request-form.pdf', $request->inspectionFiles->first()->original_name);
    }

    public function test_dial_a_sees_2nd_attachment_and_required_remarks_on_inspection_completion(): void
    {
        $request = $this->createDialARequest([
            'inspection_date' => today()->subDay(),
            'inspection_start_time' => '08:00',
            'representative_1' => 'Dial-A Inspector',
        ]);

        $response = $this->actingAs($this->dialA)->get(route('requests.show', $request));
        $response->assertOk();
        // 2nd attachment is not removed
        $response->assertSee('id="inspection_files"', false);
        $response->assertSee('Upload File<em>*</em>', false);
        // Remarks is required
        $response->assertSee('id="inspection_remarks"', false);
        $response->assertSee('Remarks<em>*</em>', false);
        $response->assertSee('required', false);
    }

    public function test_dial_a_sees_upload_request_form_on_work_order_schedule_part(): void
    {
        $request = $this->createDialARequest([
            'inspection_date' => today()->subDays(2),
            'inspection_completed_at' => now()->subDays(2),
        ]);

        $response = $this->actingAs($this->dialA)->get(route('requests.show', $request));
        $response->assertOk();
        $response->assertSee('Upload Inspection/Work Order Request Form', false);
        $response->assertSee('id="work_order_request_form_files"', false);
        $response->assertSee('data-set-schedule-button', false);
    }

    public function test_dial_a_can_upload_request_form_when_setting_work_order_schedule(): void
    {
        $request = $this->createDialARequest([
            'inspection_date' => today()->subDays(2),
            'inspection_completed_at' => now()->subDays(2),
        ]);
        $file = UploadedFile::fake()->create('wo-request-form.pdf', 300, 'application/pdf');

        $response = $this->actingAs($this->dialA)->patch(route('requests.work-order.date', $request), [
            'work_order_schedule_form' => '1',
            'work_order_start_date' => today()->format('Y-m-d'),
            'work_order_representatives' => ['Dial-A Tech 1'],
            'work_order_request_form_files' => [$file],
        ]);

        $response->assertRedirect();
        $request->refresh();

        $this->assertSame(today()->format('Y-m-d'), $request->work_order_start_date->format('Y-m-d'));
        $this->assertCount(1, $request->workOrderFiles);
        $this->assertSame('wo-request-form.pdf', $request->workOrderFiles->first()->original_name);
    }

    public function test_dial_a_sees_2nd_attachment_and_required_remarks_on_work_order_completion(): void
    {
        $request = $this->createDialARequest([
            'inspection_date' => today()->subDays(3),
            'inspection_completed_at' => now()->subDays(3),
            'work_order_start_date' => today()->subDay(),
            'work_order_start_time' => '08:00',
            'work_order_representatives' => ['Dial-A Tech 1'],
        ]);

        $response = $this->actingAs($this->dialA)->get(route('requests.show', $request));
        $response->assertOk();
        // 2nd attachment is not removed
        $response->assertSee('id="work_order_files"', false);
        $response->assertSee('Upload File<em>*</em>', false);
        // Remarks is required
        $response->assertSee('id="work_order_remarks"', false);
        $response->assertSee('Remarks<em>*</em>', false);
        $response->assertSee('required', false);
    }
}
