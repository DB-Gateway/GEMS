<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\User;
use Database\Seeders\DealerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DialARepresentativeFieldTest extends TestCase
{
    use RefreshDatabase;

    private User $dialA;
    private User $dealerUser;
    private Dealer $dealer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DealerSeeder::class);

        $this->dialA = User::factory()->create([
            'role' => 'dial_a',
            'name' => 'John Dial-A Representative',
            'password' => bcrypt('DialAPassword123!'),
        ]);

        $this->dealer = Dealer::first();
        $this->dealerUser = User::factory()->create([
            'role' => 'dealer',
            'dealer_id' => $this->dealer->id,
            'name' => 'Dealer Submitter',
            'password' => bcrypt('DealerPassword123!'),
        ]);
    }

    private function createAssignedDialARequest(): PropertyRequest
    {
        return PropertyRequest::create([
            'reference_no' => 'REQ-TEST-REP-01',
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
            'description' => 'Test request for representative field behavior.',
            'request_date' => today(),
            'due_date' => today()->addDays(7),
            'status' => 'pending',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
            'assignment_proceeded_at' => now(),
            'assigned_at' => now(),
            'acknowledged_at' => now(),
        ]);
    }

    public function test_inspection_representative_field_is_blank_by_default_and_has_required_attribute(): void
    {
        $request = $this->createAssignedDialARequest();

        $response = $this->actingAs($this->dialA)->get(route('requests.show', $request));

        $response->assertOk();
        $response->assertSee('name="inspection_representatives[]"', false);
        $response->assertSee('placeholder="Enter representative name"', false);
        // Ensure user's name is NOT preset in the inspection representative input
        $response->assertDontSee('value="John Dial-A Representative"', false);
        // Ensure the input rendered is blank and required
        $response->assertSee('value="" placeholder="Enter representative name" maxlength="255" required', false);
    }

    public function test_setting_inspection_fails_when_representative_is_empty(): void
    {
        $request = $this->createAssignedDialARequest();

        $response = $this->actingAs($this->dialA)->patch(route('requests.inspection.date', $request), [
            'inspection_date' => today()->format('Y-m-d'),
            'inspection_start_time' => '09:00',
            'inspection_representatives' => ['   '],
        ]);

        $response->assertSessionHasErrors(['inspection_representatives.0']);
        $request->refresh();
        $this->assertNull($request->inspection_date);
        $this->assertNull($request->representative_1);
    }

    public function test_setting_inspection_succeeds_with_valid_representative(): void
    {
        $request = $this->createAssignedDialARequest();

        $response = $this->actingAs($this->dialA)->patch(route('requests.inspection.date', $request), [
            'inspection_date' => today()->format('Y-m-d'),
            'inspection_start_time' => '09:00',
            'inspection_representatives' => ['Custom Field Inspector'],
        ]);

        $response->assertRedirect(route('requests.show', $request).'#inspection');
        $request->refresh();
        $this->assertSame('Custom Field Inspector', $request->representative_1);
        $this->assertNotNull($request->inspection_date);
    }

    public function test_work_order_representative_field_is_blank_by_default_and_has_required_attribute(): void
    {
        $request = $this->createAssignedDialARequest();
        $request->update([
            'inspection_date' => today()->subDay(),
            'inspection_start_time' => '08:00:00',
            'inspection_end_date' => today()->subDay(),
            'inspection_end_time' => '09:00:00',
            'representative_1' => 'Inspector Alpha',
            'inspection_completed_at' => Carbon::now()->subDay(),
            'status' => 'on_going',
        ]);

        $response = $this->actingAs($this->dialA)->get(route('requests.show', $request));

        $response->assertOk();
        $response->assertSee('name="work_order_representatives[]"', false);
        // Ensure user's name is NOT preset in the work order representative input
        $response->assertDontSee('value="John Dial-A Representative"', false);
        // Ensure the input rendered is blank and required
        $response->assertSee('value="" placeholder="Enter representative name" maxlength="255" required', false);
    }

    public function test_setting_work_order_fails_when_representative_is_empty(): void
    {
        $request = $this->createAssignedDialARequest();
        $request->update([
            'inspection_date' => today()->subDay(),
            'inspection_start_time' => '08:00:00',
            'inspection_end_date' => today()->subDay(),
            'inspection_end_time' => '09:00:00',
            'representative_1' => 'Inspector Alpha',
            'inspection_completed_at' => Carbon::now()->subDay(),
            'status' => 'on_going',
        ]);

        $response = $this->actingAs($this->dialA)->patch(route('requests.work-order.date', $request), [
            'work_order_start_date' => today()->format('Y-m-d'),
            'work_order_start_time' => '10:00',
            'work_order_representatives' => [''],
        ]);

        $response->assertSessionHasErrors(['work_order_representatives.0']);
        $request->refresh();
        $this->assertNull($request->work_order_start_date);
        $this->assertNull($request->work_order_representatives);
    }

    public function test_setting_work_order_succeeds_with_valid_representative(): void
    {
        $request = $this->createAssignedDialARequest();
        $request->update([
            'inspection_date' => today()->subDay(),
            'inspection_start_time' => '08:00:00',
            'inspection_end_date' => today()->subDay(),
            'inspection_end_time' => '09:00:00',
            'representative_1' => 'Inspector Alpha',
            'inspection_completed_at' => Carbon::now()->subDay(),
            'status' => 'on_going',
        ]);

        $response = $this->actingAs($this->dialA)->patch(route('requests.work-order.date', $request), [
            'work_order_start_date' => today()->format('Y-m-d'),
            'work_order_start_time' => '10:00',
            'work_order_representatives' => ['Custom Work Order Specialist'],
        ]);

        $response->assertRedirect(route('requests.show', $request).'#work-order');
        $request->refresh();
        $this->assertSame(['Custom Work Order Specialist'], $request->work_order_representatives);
        $this->assertNotNull($request->work_order_start_date);
    }
}
