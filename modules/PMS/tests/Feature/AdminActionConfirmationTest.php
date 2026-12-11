<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminActionConfirmationTest extends TestCase
{
    use RefreshDatabase;

    public function test_dealer_changes_require_the_signed_in_administrators_password_every_time(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'password' => 'OwnAdminPassword!']);
        User::factory()->create(['role' => 'admin', 'password' => 'OtherAdminPassword!']);
        $dealer = $this->dealer();
        $account = User::factory()->create(['role' => 'dealer', 'dealer_id' => $dealer->id]);
        $data = [...$dealer->only(['source_no', 'name', 'brand', 'area', 'city']), 'contact_1' => '09171234567'];

        $this->actingAs($admin)->get(route('dealers.edit', $dealer))
            ->assertOk()->assertSee('data-admin-confirm="edit-dealer"', false);

        foreach ([null, 'WrongPassword!', 'OtherAdminPassword!'] as $password) {
            $this->putJson(route('dealers.update', $dealer), [...$data, 'admin_password' => $password])
                ->assertUnprocessable()->assertJsonValidationErrors('admin_password');
            $this->assertNull($dealer->fresh()->contact_1);
        }

        $this->putJson(route('dealers.update', $dealer), [...$data, 'admin_password' => 'OwnAdminPassword!', '_pms_draft_id' => 'dealer-confirmation-12345'])
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('redirect', route('dealers.index'))
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'Dealer updated successfully.')
            ->assertSessionHas('pms_completed_drafts', fn ($drafts) => in_array('dealer-confirmation-12345', $drafts, true));
        $this->assertSame('09171234567', $dealer->fresh()->contact_1);
        $this->assertSame($dealer->id, $account->fresh()->dealer_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'dealer_updated', 'user_id' => $admin->id]);

        // A successful confirmation never authorizes a later change.
        $this->putJson(route('dealers.update', $dealer), [...$data, 'contact_1' => '09170000000'])
            ->assertUnprocessable()->assertJsonValidationErrors('admin_password');
        $this->assertSame('09171234567', $dealer->fresh()->contact_1);
    }

    public function test_administrator_profile_changes_use_one_current_password_confirmation(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Original Administrator', 'password' => 'OwnAdminPassword!']);
        $this->actingAs($admin)->get(route('profile.edit'))->assertOk()
            ->assertSee('data-admin-confirm="edit-profile"', false)
            ->assertSee('data-admin-confirm-password-field="current_password"', false)
            ->assertDontSee('id="current_password" name="current_password"', false);

        $this->patchJson(route('profile.update'), ['name' => 'Updated Administrator'])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->assertSame('Original Administrator', $admin->fresh()->name);

        $this->patchJson(route('profile.update'), [
            'name' => 'Updated Administrator', 'designation' => 'IT',
            'current_password' => 'OwnAdminPassword!', 'password' => 'ReplacementPassword!',
            'password_confirmation' => 'ReplacementPassword!',
        ])->assertOk()->assertJsonPath('success', true)->assertJsonPath('redirect', route('profile.edit'))
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'Profile updated successfully.');
        $this->assertSame('Updated Administrator', $admin->fresh()->name);
        $this->assertTrue(Hash::check('ReplacementPassword!', $admin->fresh()->password));
    }

    public function test_non_administrator_profile_changes_keep_their_existing_flow(): void
    {
        $manager = User::factory()->create(['role' => 'pm_manager']);
        $this->actingAs($manager)->get(route('profile.edit'))->assertOk()
            ->assertDontSee('data-admin-confirm="edit-profile"', false)
            ->assertSee('id="current_password" name="current_password"', false);
        $this->patch(route('profile.update'), ['name' => 'Updated Manager'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Updated Manager', $manager->fresh()->name);
    }

    public function test_initial_administrator_password_change_requires_the_existing_password(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'password' => 'GatewayAdmin@2026', 'must_change_password' => true]);
        $payload = ['password' => 'PrivateAdminPassword!', 'password_confirmation' => 'PrivateAdminPassword!'];
        $this->actingAs($admin)->get(route('password.change.edit'))->assertOk()
            ->assertSee('data-admin-confirm="change-own-password"', false);

        foreach ([null, 'WrongPassword!'] as $password) {
            $this->putJson(route('password.change.update'), [...$payload, 'admin_password' => $password])
                ->assertUnprocessable()->assertJsonValidationErrors('admin_password');
            $this->assertTrue($admin->fresh()->must_change_password);
            $this->assertTrue(Hash::check('GatewayAdmin@2026', $admin->fresh()->password));
        }

        $this->withSession(['url.intended' => route('admin.users')])
            ->putJson(route('password.change.update'), [...$payload, 'admin_password' => 'GatewayAdmin@2026'])
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('redirect', route('admin.users'))
            ->assertSessionHasNoErrors()->assertSessionMissing('url.intended')
            ->assertSessionHas('status', 'Your password has been changed successfully.');
        $this->assertFalse($admin->fresh()->must_change_password);
        $this->assertTrue(Hash::check('PrivateAdminPassword!', $admin->fresh()->password));
    }

    public function test_initial_non_administrator_password_change_does_not_require_admin_credentials(): void
    {
        $manager = User::factory()->create(['role' => 'pm_manager', 'password' => 'GatewayManager@2026', 'must_change_password' => true]);
        $this->actingAs($manager)->get(route('password.change.edit'))->assertOk()
            ->assertDontSee('data-admin-confirm="change-own-password"', false);
        $this->put(route('password.change.update'), ['password' => 'PrivateManagerPassword!', 'password_confirmation' => 'PrivateManagerPassword!'])
            ->assertRedirect(route('dashboard'))->assertSessionHasNoErrors();
        $this->assertFalse($manager->fresh()->must_change_password);
    }

    public function test_administrator_attachment_removal_requires_confirmation_before_deleting_the_file(): void
    {
        Storage::fake();
        $admin = User::factory()->create(['role' => 'admin', 'password' => 'OwnAdminPassword!']);
        $propertyRequest = $this->propertyRequest();
        $attachment = $propertyRequest->attachments()->create([
            'category' => 'inspection', 'path' => 'request-attachments/protected.pdf',
            'original_name' => 'protected.pdf', 'mime_type' => 'application/pdf', 'size' => 4,
        ]);
        Storage::put($attachment->path, 'test');
        $this->actingAs($admin)->get(route('requests.show', $propertyRequest))->assertOk()
            ->assertSee('data-admin-confirm-removal', false);

        foreach ([null, 'WrongPassword!'] as $password) {
            $this->deleteJson(route('attachments.destroy', $attachment), ['admin_password' => $password])
                ->assertUnprocessable()->assertJsonValidationErrors('admin_password');
            $this->assertModelExists($attachment);
            Storage::assertExists($attachment->path);
        }

        $this->deleteJson(route('attachments.destroy', $attachment), ['admin_password' => 'OwnAdminPassword!'])
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('redirect', route('requests.show', $propertyRequest))
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'Attachment removed successfully.');
        $this->assertModelMissing($attachment);
        Storage::assertMissing($attachment->path);
        $this->assertDatabaseHas('audit_logs', ['action' => 'attachment_removed', 'user_id' => $admin->id]);
    }

    public function test_staged_assignment_undo_requires_an_administrator_password_but_preserves_manager_flow(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'password' => 'OwnAdminPassword!']);
        $propertyRequest = $this->propertyRequest(['assignment_phase' => 'assigned']);
        $this->actingAs($admin)->get(route('requests.show', $propertyRequest))->assertOk()
            ->assertSee('data-pm-password-required="true" data-pm-action="Undo Assigned"', false);
        $this->postJson(route('requests.assignment.undo', $propertyRequest))
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->assertSame('assigned', $propertyRequest->fresh()->assignment_phase);
        $this->postJson(route('requests.assignment.undo', $propertyRequest), ['current_password' => 'OwnAdminPassword!'])
            ->assertOk()->assertJsonPath('success', true);
        $this->assertSame('unassigned', $propertyRequest->fresh()->assignment_phase);

        $manager = User::factory()->create(['role' => 'pm_manager']);
        $propertyRequest->refresh()->update(['assignment_phase' => 'assigned', 'assignment_type' => 'dial_a']);
        $this->actingAs($manager)->postJson(route('requests.assignment.undo', $propertyRequest))
            ->assertOk()->assertJsonPath('success', true);
        $this->assertSame('unassigned', $propertyRequest->fresh()->assignment_phase);
    }

    public function test_request_reset_uses_a_password_modal_and_keeps_server_side_confirmation(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'password' => 'OwnAdminPassword!']);
        $propertyRequest = $this->propertyRequest();
        $this->actingAs($admin)->get(route('admin.reset-requests.show'))->assertOk()
            ->assertSee('data-admin-confirm="reset-requests"', false)
            ->assertSee('data-admin-confirm-password-field="current_password"', false)
            ->assertDontSee('id="current_password" name="current_password"', false);
        $this->deleteJson(route('admin.reset-requests.destroy'), ['confirmation' => 'RESET REQUESTS'])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->assertModelExists($propertyRequest);
        $this->deleteJson(route('admin.reset-requests.destroy'), ['confirmation' => 'RESET REQUESTS', 'current_password' => 'OwnAdminPassword!'])
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('redirect', route('dashboard'));
        $this->assertModelMissing($propertyRequest);
        $this->get(route('dashboard'))->assertOk()->assertSee('Request reset complete: 1 requests');
    }

    private function dealer(): Dealer
    {
        return Dealer::create(['source_no' => 1, 'name' => 'Confirmation Dealer', 'area' => 'Metro Manila', 'brand' => 'Test', 'city' => 'Pasig']);
    }

    private function propertyRequest(array $overrides = []): PropertyRequest
    {
        $dealer = $this->dealer();
        $owner = User::factory()->create(['role' => 'dealer', 'dealer_id' => $dealer->id]);

        return PropertyRequest::create([
            'reference_no' => 'CONFIRM-001', 'dealer_id' => $dealer->id, 'submitted_by' => $owner->id,
            'submitter_name' => $owner->name, 'designation' => 'Dealer Representative', 'branch' => $dealer->name,
            'area' => $dealer->area, 'request_type' => 'Electrical Works', 'priority' => 'regular',
            'description' => 'Administrator confirmation test.', 'request_date' => today(),
            'due_date' => today()->addDays(7), 'status' => 'pending', ...$overrides,
        ]);
    }
}
