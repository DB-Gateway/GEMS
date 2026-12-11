<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\RequestAttachment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AttachmentPreviewTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private PropertyRequest $propertyRequest;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        $dealer = Dealer::create(['source_no' => 1, 'name' => 'Preview Dealer', 'area' => 'Metro Manila', 'brand' => 'Test']);
        $this->owner = User::factory()->create(['role' => 'dealer', 'dealer_id' => $dealer->id]);
        $this->propertyRequest = PropertyRequest::create([
            'reference_no' => 'PREVIEW-001', 'dealer_id' => $dealer->id,
            'submitted_by' => $this->owner->id, 'submitter_name' => $this->owner->name,
            'designation' => 'Dealer Representative', 'branch' => $dealer->name,
            'area' => $dealer->area, 'request_type' => 'Electrical Works',
            'priority' => 'regular', 'description' => 'Preview test',
            'request_date' => today(), 'due_date' => today()->addDays(7), 'status' => 'pending',
        ]);
    }

    private function attachment(string $name, string $mime): RequestAttachment
    {
        $path = 'request-attachments/'.$name;
        Storage::put($path, 'test file contents');

        return $this->propertyRequest->attachments()->create([
            'category' => 'request', 'path' => $path, 'original_name' => $name,
            'mime_type' => $mime, 'size' => 18,
        ]);
    }

    public function test_submitted_request_photos_cannot_be_removed_by_any_role(): void
    {
        $photo = $this->attachment('submitted.png', 'image/png');
        $photo->update(['uploaded_by_id' => $this->owner->id]);
        $users = [$this->owner];
        foreach (['admin', 'pm_manager', 'pm_admin', 'dial_a'] as $role) {
            $users[] = User::factory()->create(['role' => $role]);
        }
        foreach ($users as $user) {
            $this->actingAs($user)->get(route('requests.show', $this->propertyRequest))
                ->assertOk()->assertDontSee('data-attachment-remove-url=', false);
            $this->delete(route('attachments.destroy', $photo))->assertForbidden();
            Storage::assertExists($photo->path);
            $this->assertModelExists($photo);
        }
        $this->assertDatabaseMissing('audit_logs', ['action' => 'photo_removed']);
    }

    public function test_dial_a_can_remove_legacy_workflow_photo_and_removal_is_audited(): void
    {
        $attachment = $this->attachment('remove.png', 'image/png');
        $attachment->update(['category' => 'inspection']);
        $dialA = User::factory()->create(['role' => 'dial_a']);
        $this->propertyRequest->update(['inspection_date' => today(), 'inspection_completed_at' => now()]);
        $url = route('requests.show', $this->propertyRequest);
        $this->actingAs($dialA)->get($url)->assertSee('data-attachment-remove-url=', false);
        $this->from($url)->delete(route('attachments.destroy', $attachment))
            ->assertRedirect($url)->assertSessionHas('status', 'Photo removed successfully.');
        Storage::assertMissing($attachment->path);
        $this->assertModelMissing($attachment);
        $this->assertDatabaseHas('audit_logs', ['action' => 'photo_removed', 'subject_id' => $this->propertyRequest->id]);
        $this->get(route('attachments.show', $attachment))->assertNotFound();
        $this->delete(route('attachments.destroy', $attachment))->assertNotFound();
    }

    public function test_administrator_can_remove_photos_in_every_workflow_category(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        foreach (['inspection', 'work_order', 'service_report', 'in_house_inspection', 'in_house_work_order', 'in_house_completion'] as $category) {
            $attachment = $this->attachment($category.'.png', 'image/png');
            $attachment->update(['category' => $category]);
            $this->actingAs($admin)->delete(route('attachments.destroy', $attachment), ['admin_password' => 'password'])->assertRedirect();
            Storage::assertMissing($attachment->path);
            $this->assertModelMissing($attachment);
        }
    }

    public function test_completed_request_photos_cannot_be_removed_by_any_role(): void
    {
        $photo = $this->attachment('completed.png', 'image/png');
        $photo->update(['category' => 'inspection', 'uploaded_by_id' => $this->owner->id]);
        $users = [$this->owner];
        foreach (['admin', 'pm_manager', 'pm_admin', 'dial_a'] as $role) {
            $users[] = User::factory()->create(['role' => $role]);
        }

        // Both completion indicators independently protect historical records.
        foreach ([['status' => 'completed', 'completed_at' => null], ['status' => 'pending', 'completed_at' => now()]] as $state) {
            $this->propertyRequest->update($state);
            foreach ($users as $user) {
                $this->actingAs($user)->get(route('requests.show', $this->propertyRequest))
                    ->assertOk()->assertDontSee('data-attachment-remove-url=', false);
                $this->delete(route('attachments.destroy', $photo))->assertForbidden();
                Storage::assertExists($photo->path);
                $this->assertModelExists($photo);
            }
        }
        $this->assertDatabaseMissing('audit_logs', ['action' => 'photo_removed']);
    }

    public function test_dealers_cannot_remove_other_users_photos_or_documents(): void
    {
        $other = User::factory()->create(['role' => 'dealer', 'dealer_id' => $this->owner->dealer_id]);
        $photo = $this->attachment('private.png', 'image/png');
        $photo->update(['category' => 'inspection']);
        $this->actingAs($other)->delete(route('attachments.destroy', $photo))->assertForbidden();
        $other->update(['dealer_id' => null]);
        $photo->update(['uploaded_by_id' => $other->id]);
        $this->delete(route('attachments.destroy', $photo))->assertForbidden();
        $this->actingAs($this->owner)->delete(route('attachments.destroy', $photo))->assertForbidden();
        Storage::assertExists($photo->path);
        $this->assertModelExists($photo);
        $document = $this->attachment('keep.pdf', 'application/pdf');
        $this->delete(route('attachments.destroy', $document))->assertForbidden();
        Storage::assertExists($document->path);
    }

    public function test_dial_a_team_can_remove_legacy_photos_but_known_uploaders_and_request_access_remain_protected(): void
    {
        $dialA = User::factory()->create(['role' => 'dial_a']);
        $this->propertyRequest->update(['assigned_support_id' => $dialA->id]);
        $photo = $this->attachment('inspection.png', 'image/png');
        $photo->update(['category' => 'inspection']);
        $other = User::factory()->create(['role' => 'dial_a']);
        $this->actingAs($other)->delete(route('attachments.destroy', $photo))->assertRedirect();
        Storage::assertMissing($photo->path);
        $this->assertModelMissing($photo);
        $photo = $this->attachment('tracked.png', 'image/png');
        $photo->update(['category' => 'inspection', 'uploaded_by_id' => $dialA->id]);
        $this->delete(route('attachments.destroy', $photo))->assertForbidden();
        Storage::assertExists($photo->path);
        $this->assertModelExists($photo);
        $this->actingAs($dialA)->delete(route('attachments.destroy', $photo))->assertRedirect();
        $photo = $this->attachment('internal.png', 'image/png');
        $photo->update(['category' => 'in_house_completion', 'uploaded_by_id' => $dialA->id]);
        $this->propertyRequest->update(['assignment_type' => 'in_house']);
        $this->delete(route('attachments.destroy', $photo))->assertForbidden();
        Storage::assertExists($photo->path);
    }

    public function test_missing_file_can_be_removed_but_storage_failure_keeps_record(): void
    {
        $photo = $this->attachment('already-missing.png', 'image/png');
        $photo->update(['category' => 'inspection']);
        Storage::delete($photo->path);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->delete(route('attachments.destroy', $photo), ['admin_password' => 'password'])->assertRedirect();
        $this->assertModelMissing($photo);

        $photo = $this->attachment('retry.png', 'image/png');
        $photo->update(['category' => 'inspection']);
        Storage::shouldReceive('exists')->with($photo->path)->andReturn(true);
        Storage::shouldReceive('delete')->with($photo->path)->andReturn(false);
        $this->delete(route('attachments.destroy', $photo), ['admin_password' => 'password'])->assertSessionHasErrors('photo');
        $this->assertModelExists($photo);
    }

    public function test_images_and_pdfs_are_inline_and_can_be_explicitly_downloaded(): void
    {
        foreach (['photo.png' => 'image/png', 'report.pdf' => 'application/pdf', 'résumé.pdf' => 'application/octet-stream'] as $name => $mime) {
            $attachment = $this->attachment($name, $mime);
            $response = $this->actingAs($this->owner)->get(route('attachments.show', $attachment));
            $response->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
            $response->assertHeader('Content-Type', $attachment->isPdf() ? 'application/pdf' : $mime);
            $this->assertStringStartsWith('inline;', $response->headers->get('Content-Disposition'));
            $download = $this->get(route('attachments.show', ['attachment' => $attachment, 'download' => 1]));
            $download->assertOk();
            $this->assertStringStartsWith('attachment;', $download->headers->get('Content-Disposition'));
        }
    }

    public function test_office_files_remain_downloads_and_support_availability_checks(): void
    {
        $attachment = $this->attachment('report.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $response = $this->actingAs($this->owner)->get(route('attachments.show', $attachment));
        $response->assertOk();
        $this->assertStringStartsWith('attachment;', $response->headers->get('Content-Disposition'));
        $this->head(route('attachments.show', $attachment))->assertOk();
    }

    public function test_missing_attachments_return_404(): void
    {
        $attachment = $this->attachment('missing.png', 'image/png');
        Storage::delete($attachment->path);
        $this->actingAs($this->owner)->get(route('attachments.show', $attachment))->assertNotFound();
    }

    public function test_other_dealers_cannot_preview_or_download_attachments(): void
    {
        $attachment = $this->attachment('private.pdf', 'application/pdf');
        $other = User::factory()->create(['role' => 'dealer', 'dealer_id' => null]);
        $this->actingAs($other)->get(route('attachments.show', $attachment))->assertForbidden();
        $this->get(route('attachments.show', ['attachment' => $attachment, 'download' => 1]))->assertForbidden();
    }

    public function test_request_files_render_modal_triggers_with_image_error_hooks(): void
    {
        $attachment = $this->attachment('photo.png', 'image/png');
        $this->actingAs($this->owner)->get(route('requests.show', $this->propertyRequest))
            ->assertOk()->assertSee('id="attachmentPreviewDialog"', false)
            ->assertSee('data-attachment-open', false)->assertSee('data-attachment-image', false)
            ->assertSee('data-attachment-kind="image"', false);

        $html = view('requests.partials.files', ['files' => collect([$attachment]), 'gallery' => true])->render();
        $this->assertStringNotContainsString('target="_blank"', $html);
    }

    public function test_administrator_and_authorized_users_can_remove_non_photo_attachments(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->propertyRequest->update(['inspection_date' => today(), 'inspection_completed_at' => now()]);
        $pdf = $this->attachment('test-report.pdf', 'application/pdf');
        $pdf->update(['category' => 'inspection']);

        $url = route('requests.show', $this->propertyRequest);
        $this->actingAs($admin)->get($url)
            ->assertOk()
            ->assertSee('data-attachment-remove-url=', false)
            ->assertSee('attachment-remove-btn', false);

        $this->actingAs($admin)->from($url)->delete(route('attachments.destroy', $pdf), ['admin_password' => 'password'])
            ->assertRedirect($url)
            ->assertSessionHas('status', 'Attachment removed successfully.');

        Storage::assertMissing($pdf->path);
        $this->assertModelMissing($pdf);
        $this->assertDatabaseHas('audit_logs', ['action' => 'attachment_removed', 'subject_id' => $this->propertyRequest->id]);

        // Verify X button markup on tiles
        $doc = $this->attachment('test-notes.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $doc->update(['category' => 'work_order']);
        $html = view('requests.partials.files', ['files' => collect([$doc]), 'gallery' => true])->render();
        $this->assertStringContainsString('class="attachment-remove-btn"', $html);
        $this->assertStringNotContainsString('Remove photo', $html);
    }

    public function test_submit_request_accumulated_file_size_exceeding_10mb_is_rejected(): void
    {
        $payload = [
            'name' => 'Dealer Rep',
            'designation' => 'Manager',
            'dealer_id' => $this->owner->dealer_id,
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Electrical issue in the main office area.',
            'attachments' => [
                UploadedFile::fake()->create('doc1.pdf', 6 * 1024, 'application/pdf'), // 6 MB
                UploadedFile::fake()->create('doc2.pdf', 5 * 1024, 'application/pdf'), // 5 MB (total 11 MB > 10 MB)
            ],
        ];

        $response = $this->actingAs($this->owner)->post(route('requests.store'), $payload);
        $response->assertSessionHasErrors('attachments');
    }

    public function test_submit_request_accumulated_file_size_within_10mb_is_accepted(): void
    {
        $payload = [
            'name' => 'Dealer Rep',
            'designation' => 'Manager',
            'dealer_id' => $this->owner->dealer_id,
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Electrical issue in the main office area.',
            'attachments' => [
                UploadedFile::fake()->create('doc1.pdf', 4 * 1024, 'application/pdf'), // 4 MB
                UploadedFile::fake()->create('doc2.pdf', 4 * 1024, 'application/pdf'), // 4 MB (total 8 MB <= 10 MB)
            ],
        ];

        $response = $this->actingAs($this->owner)->post(route('requests.store'), $payload);
        $response->assertRedirect();
        $this->assertDatabaseHas('request_attachments', [
            'original_name' => 'doc1.pdf',
        ]);
        $this->assertDatabaseHas('request_attachments', [
            'original_name' => 'doc2.pdf',
        ]);
    }

    public function test_workflow_upload_accumulated_file_size_exceeding_10mb_is_rejected(): void
    {
        $dialA = User::factory()->create(['role' => 'dial_a']);
        $this->propertyRequest->update([
            'assigned_support_id' => $dialA->id,
            'inspection_date' => today(),
            'inspection_start_time' => '08:00:00',
        ]);

        $response = $this->actingAs($dialA)->patch(route('requests.inspection.complete', $this->propertyRequest), [
            'inspection_date' => today()->toDateString(),
            'inspection_start_time' => '08:00:00',
            'inspection_end_date' => today()->toDateString(),
            'inspection_end_time' => '17:00:00',
            'inspection_representatives' => ['Rep 1'],
            'remarks' => 'Inspection completed test',
            'inspection_files' => [
                UploadedFile::fake()->create('insp1.pdf', 6 * 1024, 'application/pdf'),
                UploadedFile::fake()->create('insp2.pdf', 5 * 1024, 'application/pdf'),
            ],
        ]);

        $response->assertSessionHasErrors('inspection_files');
    }
}
