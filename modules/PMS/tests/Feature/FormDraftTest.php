<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class FormDraftTest extends TestCase
{
    use RefreshDatabase;

    public function test_successful_dealer_submission_acknowledges_only_its_draft(): void
    {
        config(['webpush.public_key' => null, 'webpush.private_key' => null]);
        $dealer = Dealer::create(['source_no' => 901, 'name' => 'Draft Branch', 'city' => 'Pasig', 'area' => 'Metro Manila', 'brand' => 'Gateway']);
        $user = User::factory()->create(['role' => 'dealer', 'dealer_id' => $dealer->id]);
        $id = (string) Str::uuid();
        $this->actingAs($user)->post(route('requests.store'), [
            'name' => 'Draft Submitter', 'designation' => 'Branch Manager',
            'request_type' => 'Airconditioning', 'priority' => 'regular',
            'description' => 'Showroom air conditioner needs inspection.',
            '_pms_draft_id' => $id,
        ])->assertSessionHasNoErrors()->assertRedirect()
            ->assertSessionHas('pms_completed_drafts', [$id]);

        $this->get(route('requests.create'))->assertOk()
            ->assertSee('formDraftConfig')->assertSee('js/form-drafts.js')->assertSee($id);

        // PM confirmation dialogs save via JSON rather than a redirect.
        $manager = User::factory()->create(['role' => 'pm_manager']);
        $managerDraft = (string) Str::uuid();
        $this->actingAs($manager)->patchJson(route('requests.assignment.update', PropertyRequest::first()), [
            'assignment_type' => 'in_house', 'priority' => 'regular', 'remarks' => 'Use the maintenance team.',
            '_pms_draft_id' => $managerDraft,
        ])->assertOk()->assertJsonPath('success', true)
            ->assertSessionHas('pms_completed_drafts', [$id, $managerDraft]);
    }

    public function test_invalid_submission_preserves_inputs_and_does_not_acknowledge_draft(): void
    {
        $dealer = Dealer::create(['source_no' => 902, 'name' => 'Draft Branch', 'city' => 'Pasig', 'area' => 'Metro Manila', 'brand' => 'Gateway']);
        $user = User::factory()->create(['role' => 'dealer', 'dealer_id' => $dealer->id]);
        $this->actingAs($user)->from(route('requests.create'))->post(route('requests.store'), [
            'name' => 'Remember My Name', 'designation' => 'Remember My Designation',
            '_pms_draft_id' => (string) Str::uuid(),
        ])->assertSessionHasErrors()->assertSessionMissing('pms_completed_drafts');
        $this->get(route('requests.create'))->assertOk()
            ->assertSee('value="Remember My Name"', false)
            ->assertSee('value="Remember My Designation"', false);
    }

    public function test_other_forms_acknowledge_success_but_keep_failed_drafts(): void
    {
        $user = User::factory()->create(['role' => 'pm_manager']);
        $id = (string) Str::uuid();
        $this->actingAs($user)->from(route('profile.edit'))->patch(route('profile.update'), [
            'name' => '', '_pms_draft_id' => $id,
        ])->assertSessionHasErrors('name')->assertSessionMissing('pms_completed_drafts');
        $this->get(route('profile.edit'))->assertOk();
        $this->patch(route('profile.update'), ['name' => 'Updated Manager', '_pms_draft_id' => $id])
            ->assertSessionHasNoErrors()->assertSessionHas('pms_completed_drafts', [$id]);
    }

    public function test_guest_redirect_does_not_mark_draft_as_saved(): void
    {
        $this->post(route('requests.store'), ['_pms_draft_id' => (string) Str::uuid()])
            ->assertRedirect(route('login'))->assertSessionMissing('pms_completed_drafts');
    }

    public function test_malformed_draft_metadata_does_not_break_normal_saving(): void
    {
        $user = User::factory()->create(['role' => 'pm_manager']);
        $this->actingAs($user)->patch(route('profile.update'), ['name' => 'Manager', '_pms_draft_id' => ['invalid']])
            ->assertSessionHasNoErrors()->assertSessionMissing('pms_completed_drafts');
    }
}
