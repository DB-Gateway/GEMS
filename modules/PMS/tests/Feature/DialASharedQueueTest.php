<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\RequestAttachment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Shuchkin\SimpleXLSX;
use Tests\TestCase;

class DialASharedQueueTest extends TestCase
{
    use RefreshDatabase;

    private Dealer $dealer;
    private User $submitter;
    private User $primary;
    private User $secondary;
    private User $legacySupport;
    private User $legacyLead;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 10, 14)->setTime(10, 0));
        config(['webpush.public_key' => null, 'webpush.private_key' => null]);
        Storage::fake('local');

        $this->dealer = Dealer::create([
            'source_no' => 1, 'name' => 'Shared Queue Dealer', 'city' => 'Pasig',
            'area' => 'Metro Manila', 'brand' => 'Test',
        ]);
        $this->submitter = User::factory()->create(['role' => 'dealer', 'dealer_id' => $this->dealer->id]);
        $this->primary = User::factory()->create(['role' => 'dial_a', 'username' => 'emmandiala']);
        $this->secondary = User::factory()->create(['role' => 'dial_a', 'username' => 'otherdiala']);
        $this->legacySupport = User::factory()->create(['role' => 'pm_support']);
        $this->legacyLead = User::factory()->create(['role' => 'dial_lead']);
    }

    public function test_all_dial_a_members_see_existing_primary_assigned_requests_across_queue_surfaces(): void
    {
        $request = $this->makeRequest([
            'reference_no' => 'SHARED-OLD-PENDING', 'request_date' => today()->subMonth(),
        ]);
        $awaitingCompletion = $this->makeRequest([
            'reference_no' => 'SHARED-AWAITING-COMPLETION', 'status' => 'on_going',
            'inspection_completed_at' => now()->subDays(3),
            'work_order_completed_at' => now()->subDays(2),
            'service_report_completed_at' => now()->subDay(),
        ]);
        $expectedIds = [$request->id, $awaitingCompletion->id];

        foreach ($this->members() as $member) {
            $this->actingAs($member)->get(route('dashboard'))->assertOk()
                ->assertViewHas('counts', fn ($counts) => $counts['total'] === 2)
                ->assertViewHas('recent', fn ($records) => $records->pluck('id')->sort()->values()->all() === $expectedIds)
                ->assertViewHas('awaitingCompletion', fn ($records) => $records->pluck('id')->all() === [$awaitingCompletion->id]);

            $this->get(route('requests.index', ['status' => 'all']))->assertOk()
                ->assertViewHas('requests', fn ($records) => $records->pluck('id')->sort()->values()->all() === $expectedIds);
            $this->get(route('requests.print', ['status' => 'all']))->assertOk()
                ->assertViewHas('records', fn ($records) => $records->pluck('id')->sort()->values()->all() === $expectedIds);
            $this->assertSame(
                ['SHARED-AWAITING-COMPLETION', 'SHARED-OLD-PENDING'],
                $this->exportedReferences()
            );

            $notification = $member->notifications()->where('property_request_id', $request->id)->sole();
            $this->get(route('notifications.open', $notification))->assertRedirect(route('requests.show', $request));
            $this->get(route('requests.show', $request))->assertOk()
                ->assertSee('id="inspection_request_form_files"', false);
            $this->assertNotNull($notification->fresh()->read_at);
        }

        $this->assertSame($this->primary->id, $request->fresh()->assigned_support_id);
    }

    public function test_secondary_member_can_update_schedule_and_status_without_replacing_the_existing_contact(): void
    {
        $request = $this->makeRequest();
        $this->actingAs($this->secondary)->patch(route('requests.schedule', $request), [
            'inspection_date' => today()->toDateString(),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->patch(route('requests.status', $request), [
            'status' => 'on_going', 'status_note' => 'Another Dial-A member is assisting.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $request->refresh();
        $this->assertSame(today()->toDateString(), $request->inspection_date->toDateString());
        $this->assertSame('on_going', $request->status);
        $this->assertSame($this->primary->id, $request->assigned_support_id);
    }

    public function test_dial_a_members_can_hand_off_the_full_workflow_for_a_request_assigned_to_another_member(): void
    {
        $request = $this->makeRequest();
        $this->actingAs($this->secondary)->patch(route('requests.inspection.date', $request), [
            'inspection_schedule_form' => '1',
            'inspection_date' => today()->toDateString(),
            'inspection_start_time' => '08:00',
            'inspection_representatives' => ['Shared Inspector'],
            'inspection_request_form_files' => [UploadedFile::fake()->create('inspection-form.pdf', 10, 'application/pdf')],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($this->legacySupport)->patch(route('requests.inspection.complete', $request), [
            'inspection_date' => today()->toDateString(),
            'inspection_end_date' => today()->toDateString(),
            'inspection_start_time' => '08:00', 'inspection_end_time' => '08:30',
            'inspection_representatives' => ['Shared Inspector'],
            'remarks' => 'Inspection completed by another team member.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull($request->fresh()->inspection_completed_at);

        $this->actingAs($this->legacyLead)->patch(route('requests.work-order.date', $request), [
            'work_order_schedule_form' => '1',
            'work_order_start_date' => today()->toDateString(),
            'work_order_start_time' => '09:00',
            'work_order_representatives' => ['Shared Technician'],
            'work_order_request_form_files' => [UploadedFile::fake()->create('work-order-form.pdf', 10, 'application/pdf')],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($this->secondary)->post(route('requests.work-order.complete', $request), [
            'work_order_start_date' => today()->toDateString(),
            'work_order_end_date' => today()->toDateString(),
            'work_order_end_time' => '09:30',
            'work_order_representatives' => ['Shared Technician'],
            'remarks' => 'Work completed by the shared Dial-A team.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull($request->fresh()->work_order_completed_at);

        $this->actingAs($this->legacySupport)->post(route('requests.service-report.complete', $request), [
            'service_report_files' => [UploadedFile::fake()->create('service-report.pdf', 10, 'application/pdf')],
            'remarks' => 'Shared team service report.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $request->refresh();
        $this->assertSame('completed', $request->status);
        $this->assertNotNull($request->completed_at);
        $this->assertSame($this->primary->id, $request->assigned_support_id);
        $this->assertSame($this->secondary->id, $request->inspectionFiles()->sole()->uploaded_by_id);
        $this->assertSame($this->legacyLead->id, $request->workOrderFiles()->sole()->uploaded_by_id);
        $this->assertSame($this->legacySupport->id, $request->serviceReportFiles()->sole()->uploaded_by_id);
    }

    public function test_secondary_member_can_access_shared_attachments_and_remove_legacy_uploads(): void
    {
        $request = $this->makeRequest();
        $attachment = $this->makeAttachment($request, 'inspection');

        $this->actingAs($this->secondary)->get(route('attachments.show', $attachment))->assertOk();
        $this->get(route('attachments.show', [$attachment, 'download' => 1]))->assertOk();
        $this->delete(route('attachments.destroy', $attachment))->assertForbidden();
        $this->assertModelExists($attachment);

        // The uploader restriction remains for newer files; legacy files have no uploader.
        $attachment->update(['uploaded_by_id' => null]);
        $this->delete(route('attachments.destroy', $attachment))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertModelMissing($attachment);
        Storage::assertMissing($attachment->path);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'photo_removed', 'subject_id' => $request->id, 'user_id' => $this->secondary->id,
        ]);
    }

    public function test_shared_queue_still_excludes_pm_review_staged_in_house_and_others_requests(): void
    {
        $visible = $this->makeRequest(['reference_no' => 'SHARED-VISIBLE']);
        $excluded = [
            $this->makeRequest(['reference_no' => 'HIDDEN-PM-REVIEW', 'assignment_type' => 'pending_review', 'assignment_phase' => 'unassigned']),
            $this->makeRequest(['reference_no' => 'HIDDEN-STAGED', 'assignment_phase' => 'assigned']),
            $this->makeRequest(['reference_no' => 'HIDDEN-IN-HOUSE', 'assignment_type' => 'in_house']),
            $this->makeRequest(['reference_no' => 'HIDDEN-OTHERS', 'assignment_type' => 'others', 'assignment_type_other' => 'Contractor']),
        ];

        foreach ($this->members() as $member) {
            $this->actingAs($member)->get(route('dashboard'))->assertOk()
                ->assertViewHas('counts', fn ($counts) => $counts['total'] === 1);
            $this->get(route('requests.index', ['status' => 'all']))->assertOk()
                ->assertViewHas('requests', fn ($records) => $records->pluck('id')->all() === [$visible->id]);
            $this->get(route('requests.print', ['status' => 'all']))->assertOk()
                ->assertViewHas('records', fn ($records) => $records->pluck('id')->all() === [$visible->id]);
            $this->assertSame(['SHARED-VISIBLE'], $this->exportedReferences());

            foreach ($excluded as $request) {
                $attachment = $this->makeAttachment($request, 'inspection');
                $this->get(route('requests.show', $request))->assertForbidden();
                $this->get(route('attachments.show', $attachment))->assertForbidden();
                $this->delete(route('attachments.destroy', $attachment))->assertForbidden();
                $this->patchJson(route('requests.schedule', $request), [
                    'inspection_date' => today()->toDateString(),
                ])->assertForbidden();
                $this->assertModelExists($attachment);
            }
        }
    }

    private function members(): array
    {
        return [$this->primary, $this->secondary, $this->legacySupport, $this->legacyLead];
    }

    private function makeRequest(array $attributes = []): PropertyRequest
    {
        return PropertyRequest::create(array_merge([
            'reference_no' => 'SHARED-'.Str::random(8), 'dealer_id' => $this->dealer->id,
            'dealer_name' => $this->dealer->name, 'submitted_by' => $this->submitter->id,
            'submitter_name' => $this->submitter->name, 'assigned_support_id' => $this->primary->id,
            'designation' => 'Dealer Staff', 'branch' => $this->dealer->city, 'area' => $this->dealer->area,
            'request_type' => 'Electrical Works', 'priority' => 'regular', 'description' => 'Shared Dial-A request.',
            'request_date' => today(), 'due_date' => today()->addDays(4), 'status' => 'pending',
            'assignment_type' => 'dial_a', 'assignment_phase' => 'proceeded',
        ], $attributes));
    }

    private function makeAttachment(PropertyRequest $request, string $category): RequestAttachment
    {
        $path = 'request-attachments/'.Str::uuid().'.png';
        Storage::put($path, 'shared attachment');

        return $request->attachments()->create([
            'category' => $category, 'path' => $path, 'original_name' => 'shared.png',
            'mime_type' => 'image/png', 'size' => 17, 'uploaded_by_id' => $this->primary->id,
        ]);
    }

    private function exportedReferences(): array
    {
        $response = $this->get(route('requests.export', ['status' => 'all']))->assertOk();
        $workbook = SimpleXLSX::parseData($response->getContent());
        $this->assertNotFalse($workbook, 'The shared queue export should be a valid workbook.');

        $references = array_column(array_slice($workbook->rows(), 1), 0);
        sort($references);

        return $references;
    }
}
