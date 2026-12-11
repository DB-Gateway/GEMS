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

class ServiceReportTwoStepFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $dialA;
    private User $otherDialA;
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
        $this->otherDialA = User::factory()->create(['role' => 'dial_a', 'name' => 'Other Dial-A']);
        $this->manager = User::factory()->create(['role' => 'pm_manager', 'name' => 'PM Manager']);
        $this->dealer = Dealer::first();
        $this->dealerUser = User::factory()->create(['role' => 'dealer', 'dealer_id' => $this->dealer->id]);
    }

    private function createWorkOrderCompletedRequest(): PropertyRequest
    {
        return PropertyRequest::create([
            'reference_no' => 'GPM-20260917-0099',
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
            'description' => 'Test Service Report 2-step flow description.',
            'request_date' => today(),
            'due_date' => today()->addDays(7),
            'status' => 'on_going',
            'inspection_date' => today(),
            'inspection_completed_at' => now(),
            'work_order_start_date' => today(),
            'work_order_completed_at' => now(),
        ]);
    }

    public function test_dial_a_sees_service_report_completed_button_and_no_done_service_report(): void
    {
        $request = $this->createWorkOrderCompletedRequest();

        // 1. Dial-A visits the request page: sees Service Report Completed button, no Done Service Report
        $response = $this->actingAs($this->dialA)->get(route('requests.show', $request));
        $response->assertOk();
        $response->assertSee('Upload Service Report');
        $response->assertSee('Service Report Completed');
        $response->assertDontSee('Done Service Report');
        $response->assertSee('confirmCompleteServiceReport');

        // 2. Unauthorized users cannot upload/complete Service Report
        $file = UploadedFile::fake()->create('service-report.pdf', 500, 'application/pdf');
        $this->actingAs($this->dealerUser)
            ->post(route('requests.service-report.complete', $request), ['service_report_files' => [$file]])
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->post(route('requests.service-report.complete', $request), ['service_report_files' => [$file]])
            ->assertForbidden();

        // 3. Dial-A completes Service Report: uploads attachments and marks as Completed
        $response = $this->actingAs($this->dialA)
            ->post(route('requests.service-report.complete', $request), [
                'service_report_files' => [$file],
            ]);

        $response->assertRedirect(route('requests.show', $request).'#service-report');
        $response->assertSessionHas('status', 'Service Report completed and request marked as Completed.');

        $request->refresh();
        $this->assertSame(1, $request->serviceReportFiles()->count());
        $this->assertNotNull($request->service_report_completed_at);
        $this->assertNotNull($request->completed_at);
        $this->assertSame('completed', $request->status);
        $this->assertFalse($request->isAwaitingDialACompletion());
    }

    public function test_dial_a_completes_service_report_which_closes_request_and_clears_notification(): void
    {
        $request = $this->createWorkOrderCompletedRequest();

        $file = UploadedFile::fake()->create('service-photo.jpg', 300, 'image/jpeg');
        $completeResponse = $this->actingAs($this->dialA)
            ->post(route('requests.service-report.complete', $request), [
                'service_report_files' => [$file],
            ]);

        $completeResponse->assertRedirect();
        $completeResponse->assertSessionHas('status', 'Service Report completed and request marked as Completed.');

        $request->refresh();
        $this->assertSame('completed', $request->status);
        $this->assertNotNull($request->completed_at);
        $this->assertNotNull($request->service_report_completed_at);
        $this->assertFalse($request->isAwaitingDialACompletion());

        // Check show page: sees completed stage and no Done Service Report button
        $showResponse = $this->actingAs($this->dialA)->get(route('requests.show', $request));
        $showResponse->assertOk();
        $showResponse->assertSee('Service Report completed and request closed by Dial-A.');
        $showResponse->assertDontSee('Done Service Report');

        // Check dashboard: notification for this request is cleared
        $dashboardResponse = $this->actingAs($this->dialA)->get(route('dashboard'));
        $dashboardResponse->assertOk();
        $dashboardResponse->assertViewHas('awaitingCompletion', fn ($collection) => ! $collection->pluck('id')->contains($request->id));
    }
}
