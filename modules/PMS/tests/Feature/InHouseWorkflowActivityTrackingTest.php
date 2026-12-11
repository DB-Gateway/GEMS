<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\User;
use Database\Seeders\DealerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class InHouseWorkflowActivityTrackingTest extends TestCase
{
    use RefreshDatabase;

    private User $pmManager;
    private Dealer $dealer;
    private User $dealerUser;
    private PropertyRequest $request;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DealerSeeder::class);

        $this->dealer = Dealer::first();
        $this->dealerUser = User::factory()->create(['role' => 'dealer', 'dealer_id' => $this->dealer->id]);
        $this->pmManager = User::factory()->create(['role' => 'pm_manager', 'name' => 'PM Manager']);

        $this->request = PropertyRequest::create([
            'reference_no' => 'GPM-INHOUSE-TRACK-001',
            'dealer_id' => $this->dealer->id,
            'dealer_name' => $this->dealer->name,
            'submitted_by' => $this->dealerUser->id,
            'submitter_name' => $this->dealerUser->name,
            'designation' => 'Dealer Staff',
            'branch' => $this->dealer->city,
            'area' => $this->dealer->area,
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'In-house tracking test',
            'request_date' => today(),
            'due_date' => today()->addDays(7),
            'status' => 'on_going',
            'assignment_type' => 'in_house',
            'assignment_phase' => 'proceeded',
            'assignment_proceeded_at' => now(),
        ]);
    }

    public function test_inspection_schedule_redirects_to_step_inspection_and_displays_stage_alert(): void
    {
        $response = $this->actingAs($this->pmManager)->patch(route('requests.in-house.schedule', [$this->request, 'inspection']), [
            'in_house_personnel' => ['Technician One'],
            'schedule_start_date' => today()->toDateString(),
            'schedule_end_date' => today()->addDays(2)->toDateString(),
        ]);

        $response->assertRedirect(route('requests.show', [
            'propertyRequest' => $this->request,
            'highlight_stage' => 'step-inspection',
        ]) . '#step-inspection');

        $showResponse = $this->actingAs($this->pmManager)
            ->withSession(['status' => 'Inspection schedule saved. The in-house schedule report is ready to print or save as PDF.'])
            ->get(route('requests.show', ['propertyRequest' => $this->request, 'highlight_stage' => 'step-inspection']) . '#step-inspection');

        $showResponse->assertOk();
        $html = $showResponse->getContent();

        $alertSnippet = '<div class="alert alert-success workflow-stage-alert">Inspection schedule saved. The in-house schedule report is ready to print or save as PDF.</div>';
        $inspectionSnippet = '<section class="panel workflow-card in-house-step" id="step-inspection">';
        $workOrderSnippet = '<section class="panel workflow-card in-house-step" id="step-work-order">';

        $this->assertStringContainsString($alertSnippet, $html);
        $this->assertStringContainsString($inspectionSnippet, $html);

        $alertPos = strpos($html, $alertSnippet);
        $inspectionPos = strpos($html, $inspectionSnippet);
        $workOrderPos = strpos($html, $workOrderSnippet);

        $this->assertTrue($alertPos < $inspectionPos, 'Alert must be placed directly before the inspection step');
        $this->assertTrue($inspectionPos < $workOrderPos, 'Inspection step must be before work order step');

        // Alert should only appear once (global alert at the top suppressed)
        $this->assertSame(1, substr_count($html, 'Inspection schedule saved. The in-house schedule report is ready to print or save as PDF.'));
    }

    public function test_inspection_completion_redirects_to_step_inspection_and_displays_stage_alert(): void
    {
        $this->request->update([
            'in_house_inspection_start_date' => today(),
            'in_house_inspection_end_date' => today()->addDay(),
        ]);

        $file = UploadedFile::fake()->create('inspection.jpg', 100, 'image/jpeg');

        $response = $this->actingAs($this->pmManager)->post(route('requests.in-house.inspection-complete', $this->request), [
            'inspection_files' => [$file],
            'remarks' => 'Inspection finished',
        ]);

        $response->assertRedirect(route('requests.show', [
            'propertyRequest' => $this->request,
            'highlight_stage' => 'step-inspection',
        ]) . '#step-inspection');

        $showResponse = $this->actingAs($this->pmManager)
            ->withSession(['status' => 'Inspection marked as Completed. Work Order is now unlocked.'])
            ->get(route('requests.show', ['propertyRequest' => $this->request, 'highlight_stage' => 'step-inspection']) . '#step-inspection');

        $showResponse->assertOk();
        $html = $showResponse->getContent();

        $alertSnippet = '<div class="alert alert-success workflow-stage-alert">Inspection marked as Completed. Work Order is now unlocked.</div>';
        $inspectionSnippet = '<section class="panel workflow-card in-house-step" id="step-inspection">';

        $this->assertStringContainsString($alertSnippet, $html);
        $alertPos = strpos($html, $alertSnippet);
        $inspectionPos = strpos($html, $inspectionSnippet);

        $this->assertTrue($alertPos < $inspectionPos, 'Alert must be placed directly before the inspection step');
        $this->assertSame(1, substr_count($html, 'Inspection marked as Completed. Work Order is now unlocked.'));
    }

    public function test_work_order_completion_redirects_to_step_work_order_and_displays_stage_alert(): void
    {
        $this->request->update([
            'in_house_inspection_start_date' => today(),
            'in_house_inspection_end_date' => today()->addDay(),
            'in_house_inspection_completed_at' => now(),
            'in_house_work_order_start_date' => today(),
            'in_house_work_order_end_date' => today()->addDay(),
        ]);

        $file = UploadedFile::fake()->create('work_order.jpg', 100, 'image/jpeg');

        $response = $this->actingAs($this->pmManager)->post(route('requests.in-house.work-order-complete', $this->request), [
            'work_order_files' => [$file],
            'remarks' => 'Work order finished',
        ]);

        $response->assertRedirect(route('requests.show', [
            'propertyRequest' => $this->request,
            'highlight_stage' => 'step-work-order',
        ]) . '#step-work-order');

        $showResponse = $this->actingAs($this->pmManager)
            ->withSession(['status' => 'Work Order marked as Completed. Completion stage is now unlocked.'])
            ->get(route('requests.show', ['propertyRequest' => $this->request, 'highlight_stage' => 'step-work-order']) . '#step-work-order');

        $showResponse->assertOk();
        $html = $showResponse->getContent();

        $alertSnippet = '<div class="alert alert-success workflow-stage-alert">Work Order marked as Completed. Completion stage is now unlocked.</div>';
        $workOrderSnippet = '<section class="panel workflow-card in-house-step" id="step-work-order">';

        $this->assertStringContainsString($alertSnippet, $html);
        $alertPos = strpos($html, $alertSnippet);
        $workOrderPos = strpos($html, $workOrderSnippet);

        $this->assertTrue($alertPos < $workOrderPos, 'Alert must be placed directly before the work order step');
        $this->assertSame(1, substr_count($html, 'Work Order marked as Completed. Completion stage is now unlocked.'));
    }

    public function test_completion_redirects_to_step_completion_and_displays_stage_alert(): void
    {
        $this->request->update([
            'in_house_inspection_start_date' => today(),
            'in_house_inspection_end_date' => today()->addDay(),
            'in_house_inspection_completed_at' => now(),
            'in_house_work_order_start_date' => today(),
            'in_house_work_order_end_date' => today()->addDay(),
            'in_house_work_order_completed_at' => now(),
        ]);

        $file = UploadedFile::fake()->create('completion_report.pdf', 100, 'application/pdf');

        $response = $this->actingAs($this->pmManager)->post(route('requests.in-house.completion', $this->request), [
            'completion_files' => [$file],
        ]);

        $response->assertRedirect(route('requests.show', [
            'propertyRequest' => $this->request,
            'highlight_stage' => 'step-completion',
        ]) . '#step-completion');

        $showResponse = $this->actingAs($this->pmManager)
            ->withSession(['status' => 'Completion Report uploaded. In house request marked as Completed.'])
            ->get(route('requests.show', ['propertyRequest' => $this->request, 'highlight_stage' => 'step-completion']) . '#step-completion');

        $showResponse->assertOk();
        $html = $showResponse->getContent();

        $alertSnippet = '<div class="alert alert-success workflow-stage-alert">Completion Report uploaded. In house request marked as Completed.</div>';
        $completionSnippet = '<section class="panel workflow-card in-house-step" id="step-completion">';

        $this->assertStringContainsString($alertSnippet, $html);
        $alertPos = strpos($html, $alertSnippet);
        $completionPos = strpos($html, $completionSnippet);

        $this->assertTrue($alertPos < $completionPos, 'Alert must be placed directly before the completion step');
        $this->assertSame(1, substr_count($html, 'Completion Report uploaded. In house request marked as Completed.'));
    }

    public function test_json_requests_return_proper_redirect_url_with_fragment(): void
    {
        $this->request->update([
            'in_house_inspection_start_date' => today(),
            'in_house_inspection_end_date' => today()->addDay(),
        ]);

        $file = UploadedFile::fake()->create('inspection.jpg', 100, 'image/jpeg');

        $response = $this->actingAs($this->pmManager)->postJson(route('requests.in-house.inspection-complete', $this->request), [
            'inspection_files' => [$file],
        ]);

        $response->assertOk();
        $json = $response->json();
        $this->assertTrue($json['success']);
        $this->assertStringContainsString('highlight_stage=step-inspection', $json['redirect']);
        $this->assertStringContainsString('#step-inspection', $json['redirect']);
    }
}
