<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\User;
use Database\Seeders\DealerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DialATimingBypassTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $dialA;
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
            'reference_no' => 'REQ-BYPASS-TEST-01',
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
            'description' => 'Dial-A timing bypass test request.',
            'request_date' => today(),
            'due_date' => today()->addDays(7),
            'status' => 'pending',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
            'assignment_proceeded_at' => now(),
        ]);
    }

    public function test_verify_it_admin_password_ajax(): void
    {
        $this->actingAs($this->dialA)
            ->postJson(route('requests.verify-it-admin-password'), [
                'password' => 'WrongPassword!',
            ])
            ->assertStatus(422)
            ->assertJson([
                'valid' => false,
                'message' => 'The IT Administrator password entered is incorrect.',
            ]);

        $this->actingAs($this->dialA)
            ->postJson(route('requests.verify-it-admin-password'), [
                'password' => 'AdminPassword123!',
            ])
            ->assertOk()
            ->assertJson([
                'valid' => true,
            ]);
    }

    public function test_dial_a_inspection_completion_blocked_same_time_without_password(): void
    {
        $request = $this->createDialARequest();
        $now = Carbon::parse('2026-09-23 10:00:00');
        Carbon::setTestNow($now);

        // Schedule inspection for now
        $this->actingAs($this->dialA)->patch(route('requests.inspection.date', $request), [
            'inspection_date' => $now->format('Y-m-d'),
            'inspection_start_time' => $now->format('H:i'),
            'inspection_representatives' => ['Rep One'],
        ])->assertSessionHasNoErrors();

        // Attempt to complete at the exact same minute without bypass password
        $this->actingAs($this->dialA)->patch(route('requests.inspection.complete', $request), [
            'inspection_date' => $now->format('Y-m-d'),
            'inspection_start_time' => $now->format('H:i'),
            'inspection_end_date' => $now->format('Y-m-d'),
            'inspection_end_time' => $now->format('H:i'),
            'inspection_representatives' => ['Rep One'],
            'inspection_files' => [UploadedFile::fake()->image('insp.png')],
        ])->assertSessionHasErrors([
            'inspection_end_time' => 'The inspection cannot be completed at the same time or before its saved start date and time. Please do the task first.',
        ]);

        $this->assertNull($request->fresh()->inspection_completed_at);
        Carbon::setTestNow();
    }

    public function test_dial_a_inspection_completion_fails_with_wrong_it_admin_password(): void
    {
        $request = $this->createDialARequest();
        $now = Carbon::parse('2026-09-23 10:00:00');
        Carbon::setTestNow($now);

        $this->actingAs($this->dialA)->patch(route('requests.inspection.date', $request), [
            'inspection_date' => $now->format('Y-m-d'),
            'inspection_start_time' => $now->format('H:i'),
            'inspection_representatives' => ['Rep One'],
        ]);

        $this->actingAs($this->dialA)->patch(route('requests.inspection.complete', $request), [
            'inspection_date' => $now->format('Y-m-d'),
            'inspection_start_time' => $now->format('H:i'),
            'inspection_end_date' => $now->format('Y-m-d'),
            'inspection_end_time' => $now->format('H:i'),
            'inspection_representatives' => ['Rep One'],
            'inspection_files' => [UploadedFile::fake()->image('insp.png')],
            'it_admin_password' => 'WrongAdminPassword',
        ])->assertSessionHasErrors([
            'it_admin_password' => 'The IT Administrator password entered is incorrect.',
        ]);

        $this->assertNull($request->fresh()->inspection_completed_at);
        Carbon::setTestNow();
    }

    public function test_dial_a_inspection_completion_succeeds_with_valid_it_admin_password(): void
    {
        $request = $this->createDialARequest();
        $now = Carbon::parse('2026-09-23 10:00:00');
        Carbon::setTestNow($now);

        $this->actingAs($this->dialA)->patch(route('requests.inspection.date', $request), [
            'inspection_date' => $now->format('Y-m-d'),
            'inspection_start_time' => $now->format('H:i'),
            'inspection_representatives' => ['Rep One'],
        ]);

        $this->actingAs($this->dialA)->patch(route('requests.inspection.complete', $request), [
            'inspection_date' => $now->format('Y-m-d'),
            'inspection_start_time' => $now->format('H:i'),
            'inspection_end_date' => $now->format('Y-m-d'),
            'inspection_end_time' => $now->format('H:i'),
            'inspection_representatives' => ['Rep One'],
            'inspection_files' => [UploadedFile::fake()->image('insp.png')],
            'it_admin_password' => 'AdminPassword123!',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertNotNull($request->fresh()->inspection_completed_at);
        Carbon::setTestNow();
    }

    public function test_dial_a_work_order_completion_blocked_same_time_without_password(): void
    {
        $request = $this->createDialARequest();
        $now = Carbon::parse('2026-09-23 10:00:00');
        Carbon::setTestNow($now);

        // First complete inspection
        $request->update([
            'inspection_date' => $now->subHour()->format('Y-m-d'),
            'inspection_end_date' => $now->subHour()->format('Y-m-d'),
            'inspection_start_time' => '09:00',
            'inspection_end_time' => '09:30',
            'inspection_completed_at' => $now->subHour(),
        ]);

        // Start work order
        $this->actingAs($this->dialA)->patch(route('requests.work-order.date', $request), [
            'work_order_start_date' => $now->format('Y-m-d'),
            'work_order_start_time' => $now->format('H:i:s'),
            'work_order_representatives' => ['Tech Alpha'],
        ])->assertSessionHasNoErrors();

        // Attempt to complete at the same time without bypass password
        $this->actingAs($this->dialA)->post(route('requests.work-order.complete', $request), [
            'work_order_start_date' => $now->format('Y-m-d'),
            'work_order_start_time' => $now->format('H:i:s'),
            'work_order_end_date' => $now->format('Y-m-d'),
            'work_order_end_time' => $now->format('H:i:s'),
            'work_order_representatives' => ['Tech Alpha'],
            'work_order_files' => [UploadedFile::fake()->image('wo.png')],
        ])->assertSessionHasErrors([
            'work_order_end_time' => 'The Work Order cannot be completed at the same time or before its saved start date and time. Please do the task first.',
        ]);

        $this->assertNull($request->fresh()->work_order_completed_at);
        Carbon::setTestNow();
    }

    public function test_dial_a_work_order_completion_fails_with_wrong_it_admin_password(): void
    {
        $request = $this->createDialARequest();
        $now = Carbon::parse('2026-09-23 10:00:00');
        Carbon::setTestNow($now);

        $request->update([
            'inspection_date' => $now->subHour()->format('Y-m-d'),
            'inspection_end_date' => $now->subHour()->format('Y-m-d'),
            'inspection_start_time' => '09:00',
            'inspection_end_time' => '09:30',
            'inspection_completed_at' => $now->subHour(),
            'work_order_start_date' => $now->format('Y-m-d'),
            'work_order_start_time' => $now->format('H:i:s'),
            'work_order_representatives' => ['Tech Alpha'],
        ]);

        $this->actingAs($this->dialA)->post(route('requests.work-order.complete', $request), [
            'work_order_start_date' => $now->format('Y-m-d'),
            'work_order_start_time' => $now->format('H:i:s'),
            'work_order_end_date' => $now->format('Y-m-d'),
            'work_order_end_time' => $now->format('H:i:s'),
            'work_order_representatives' => ['Tech Alpha'],
            'work_order_files' => [UploadedFile::fake()->image('wo.png')],
            'it_admin_password' => 'WrongAdminPassword',
        ])->assertSessionHasErrors([
            'it_admin_password' => 'The IT Administrator password entered is incorrect.',
        ]);

        $this->assertNull($request->fresh()->work_order_completed_at);
        Carbon::setTestNow();
    }

    public function test_dial_a_work_order_completion_succeeds_with_valid_it_admin_password(): void
    {
        $request = $this->createDialARequest();
        $now = Carbon::parse('2026-09-23 10:00:00');
        Carbon::setTestNow($now);

        $request->update([
            'inspection_date' => $now->subHour()->format('Y-m-d'),
            'inspection_end_date' => $now->subHour()->format('Y-m-d'),
            'inspection_start_time' => '09:00',
            'inspection_end_time' => '09:30',
            'inspection_completed_at' => $now->subHour(),
            'work_order_start_date' => $now->format('Y-m-d'),
            'work_order_start_time' => $now->format('H:i:s'),
            'work_order_representatives' => ['Tech Alpha'],
        ]);

        $this->actingAs($this->dialA)->post(route('requests.work-order.complete', $request), [
            'work_order_start_date' => $now->format('Y-m-d'),
            'work_order_start_time' => $now->format('H:i:s'),
            'work_order_end_date' => $now->format('Y-m-d'),
            'work_order_end_time' => $now->format('H:i:s'),
            'work_order_representatives' => ['Tech Alpha'],
            'work_order_files' => [UploadedFile::fake()->image('wo.png')],
            'it_admin_password' => 'AdminPassword123!',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertNotNull($request->fresh()->work_order_completed_at);
        Carbon::setTestNow();
    }

    public function test_dial_a_work_order_completion_bypassed_without_explicit_end_date_defaults_to_now(): void
    {
        $request = $this->createDialARequest();
        $now = Carbon::parse('2026-09-23 10:00:00');
        Carbon::setTestNow($now);

        $request->update([
            'inspection_date' => $now->subHour()->format('Y-m-d'),
            'inspection_end_date' => $now->subHour()->format('Y-m-d'),
            'inspection_start_time' => '09:00',
            'inspection_end_time' => '09:30',
            'inspection_completed_at' => $now->subHour(),
            'work_order_start_date' => $now->format('Y-m-d'),
            'work_order_start_time' => $now->format('H:i:s'),
            'work_order_representatives' => ['Tech Alpha'],
        ]);

        // Submit without work_order_end_date or work_order_end_time
        $this->actingAs($this->dialA)->post(route('requests.work-order.complete', $request), [
            'work_order_start_date' => $now->format('Y-m-d'),
            'work_order_representatives' => ['Tech Alpha'],
            'work_order_files' => [UploadedFile::fake()->image('wo.png')],
            'it_admin_password' => 'AdminPassword123!',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $fresh = $request->fresh();
        $this->assertNotNull($fresh->work_order_completed_at);
        $this->assertSame($now->format('Y-m-d'), $fresh->work_order_end_date?->format('Y-m-d'));
        Carbon::setTestNow();
    }

    public function test_dial_a_inspection_completion_bypassed_without_explicit_end_date_defaults_to_now(): void
    {
        $request = $this->createDialARequest();
        $now = Carbon::parse('2026-09-23 10:00:00');
        Carbon::setTestNow($now);

        $this->actingAs($this->dialA)->patch(route('requests.inspection.date', $request), [
            'inspection_date' => $now->format('Y-m-d'),
            'inspection_start_time' => $now->format('H:i'),
            'inspection_representatives' => ['Rep One'],
        ]);

        // Submit without inspection_end_date or inspection_end_time
        $this->actingAs($this->dialA)->patch(route('requests.inspection.complete', $request), [
            'inspection_date' => $now->format('Y-m-d'),
            'inspection_representatives' => ['Rep One'],
            'inspection_files' => [UploadedFile::fake()->image('insp.png')],
            'it_admin_password' => 'AdminPassword123!',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $fresh = $request->fresh();
        $this->assertNotNull($fresh->inspection_completed_at);
        $this->assertSame($now->format('Y-m-d'), $fresh->inspection_end_date?->format('Y-m-d'));
        Carbon::setTestNow();
    }

    public function test_timing_bypass_modal_rendered_on_show_page_for_dial_a(): void
    {
        $request = $this->createDialARequest();

        $this->actingAs($this->dialA)
            ->get(route('requests.show', $request))
            ->assertOk()
            ->assertSee('id="timingBypassModal"', false)
            ->assertSee('id="timingBypassPromptContinue"', false)
            ->assertSee('id="timingBypassPasswordConfirm"', false)
            ->assertSee('data-it-admin-password-field', false);
    }
}
