<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\User;
use Database\Seeders\DealerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DealerForAcknowledgementCardTest extends TestCase
{
    use RefreshDatabase;

    private User $dealer;
    private User $manager;
    private User $dialA;
    private Dealer $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DealerSeeder::class);
        $this->branch = Dealer::where('city', 'Pasig')->first() ?? Dealer::create([
            'source_no' => 999, 'name' => 'Dealer Branch', 'city' => 'Pasig', 'area' => 'Metro Manila', 'brand' => 'Mitsubishi',
        ]);
        $this->dealer = User::factory()->create(['role' => 'dealer', 'dealer_id' => $this->branch->id]);
        $this->manager = User::factory()->create(['role' => 'pm_manager']);
        $this->dialA = User::factory()->create(['role' => 'dial_a']);
    }

    public function test_for_acknowledgement_card_shows_substats_only_for_dealers(): void
    {
        // 1. Dealer user views requests index - must show 3 substats
        $dealerResponse = $this->actingAs($this->dealer)->get(route('requests.index'));
        $dealerResponse->assertOk();
        $dealerHtml = $dealerResponse->getContent();

        $this->assertStringContainsString('DIAL-A', $dealerHtml);
        $this->assertStringContainsString('IN-HOUSE', $dealerHtml);
        $this->assertStringContainsString('PM MANAGER', $dealerHtml);
        $this->assertStringContainsString('stat-stage-breakdown', $dealerHtml);

        foreach (['dial_a', 'in_house', 'pm_manager'] as $ackType) {
            $dealerResponse->assertSee('data-quick-ack-type="'.$ackType.'"', false);
        }

        foreach (['pm_manager', 'pm_admin', 'admin', 'dial_a', 'pm_support', 'dial_lead'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $response = $this->actingAs($user)->get(route('requests.index'));
            $response->assertOk();

            foreach (['dial_a', 'in_house', 'pm_manager'] as $ackType) {
                $response->assertDontSee('data-quick-ack-type="'.$ackType.'"', false);
            }
        }
    }

    public function test_in_house_acknowledgement_follows_current_schedule_after_undo_and_reassignment(): void
    {
        $propertyRequest = PropertyRequest::create([
            'reference_no' => 'REQ-INH-REASSIGN',
            'dealer_id' => $this->branch->id,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'In-house acknowledgement lifecycle',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        // Repeated assignments must count once, including before Proceed.
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->actingAs($this->manager)->patch(route('requests.assignment.update', $propertyRequest), [
                'assignment_type' => 'in_house',
                'priority' => 'regular',
                'remarks' => 'Assign to the in-house team',
            ])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertInHouseAcknowledgementCount($propertyRequest, 1);

            $this->actingAs($this->manager)->post(route('requests.assignment.proceed', $propertyRequest))
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertInHouseAcknowledgementCount($propertyRequest, 1);

            $this->actingAs($this->manager)->patch(route('requests.in-house.schedule', [$propertyRequest, 'inspection']), [
                'in_house_personnel' => ['Maintenance Team'],
                'schedule_start_date' => today()->toDateString(),
                'schedule_end_date' => today()->addDay()->toDateString(),
            ])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertInHouseAcknowledgementCount($propertyRequest, 0);

            $this->actingAs($this->manager)->patch(route('requests.in-house.workflow.undo', [$propertyRequest, 'inspection-schedule']))
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertTrue($propertyRequest->fresh()->has_been_interacted);
            $this->assertInHouseAcknowledgementCount($propertyRequest, 1);

            $this->actingAs($this->manager)->post(route('requests.assignment.undo', $propertyRequest), [
                'current_password' => 'password',
            ])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame('in_house', $propertyRequest->fresh()->previous_assignment_type);
            $this->assertInHouseAcknowledgementCount($propertyRequest, 0);
        }
    }

    public function test_reassignment_to_dial_a_requires_a_fresh_acknowledgement_in_cards_and_filters(): void
    {
        // Multiple changes in the same second must still have separate acknowledgements.
        $this->freezeTime();
        $propertyRequest = PropertyRequest::create([
            'reference_no' => 'REQ-DIAL-REASSIGN',
            'dealer_id' => $this->branch->id,
            'submitted_by' => $this->dealer->id,
            'assigned_support_id' => $this->dialA->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Acknowledgement after reassignment',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->actingAs($this->manager)->patch(route('requests.assignment.update', $propertyRequest), [
                'assignment_type' => 'in_house', 'priority' => 'regular', 'remarks' => 'Assess in-house first',
            ])->assertRedirect()->assertSessionHasNoErrors();
            $this->post(route('requests.assignment.proceed', $propertyRequest))->assertRedirect()->assertSessionHasNoErrors();
            $this->assertInHouseAcknowledgementCount($propertyRequest, 1);
            $oldNotifications = $propertyRequest->notifications()->pluck('id');

            $this->actingAs($this->manager)->post(route('requests.assignment.undo', $propertyRequest), [
                'current_password' => 'password',
            ])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertDialAAcknowledgementCount($propertyRequest, 0);
            $this->actingAs($this->manager)->patch(route('requests.assignment.update', $propertyRequest), [
                'assignment_type' => 'dial_a', 'priority' => 'regular', 'remarks' => 'Reassign to Dial-A',
            ])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertTrue($propertyRequest->fresh()->has_been_interacted);
            $this->assertDialAAcknowledgementCount($propertyRequest, 1);
            $this->actingAs($this->manager)->post(route('requests.assignment.proceed', $propertyRequest))
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertDialAAcknowledgementCount($propertyRequest, 1);

            // Reading earlier alerts or another role's current alerts cannot acknowledge Dial-A's assignment.
            $propertyRequest->notifications()->whereIn('id', $oldNotifications)->update(['read_at' => now()]);
            foreach ([$this->manager, $this->dealer] as $viewer) {
                $viewer->notifications()->where('property_request_id', $propertyRequest->id)->update(['read_at' => now()]);
            }
            $this->assertDialAAcknowledgementCount($propertyRequest, 1);

            $this->actingAs($this->dialA)->get(route('requests.show', $propertyRequest))->assertOk();
            $this->assertDialAAcknowledgementCount($propertyRequest, 0);
            foreach (['dashboard', 'requests.index'] as $routeName) {
                $this->actingAs($this->dealer)->get(route($routeName))->assertOk()
                    ->assertViewHas('counts', fn ($counts) => $counts['pending'] === 1);
            }
            $this->actingAs($this->manager)->post(route('requests.assignment.undo', $propertyRequest), [
                'current_password' => 'password',
            ])->assertRedirect()->assertSessionHasNoErrors();
        }
    }

    private function assertDialAAcknowledgementCount(PropertyRequest $propertyRequest, int $expected): void
    {
        foreach (['requests.index', 'dashboard'] as $routeName) {
            $response = $this->actingAs($this->dealer)->get(route($routeName))->assertOk();
            $response->assertViewHas('counts', function ($counts) use ($expected) {
                $this->assertSame($expected, $counts['ack_dial_a']);
                $this->assertSame($expected, $counts['not_acknowledged']);
                $this->assertSame(0, $counts['ack_in_house']);
                $this->assertSame(0, $counts['ack_pm_manager']);
                if ($expected) {
                    $this->assertSame(0, $counts['pending']);
                }

                return true;
            });
            $this->assertMatchesRegularExpression(
                '/DIAL-A<\/span>\s*<strong class="substat-val">'.$expected.'<\/strong>/',
                $response->getContent()
            );
        }
        foreach ([
            ['status' => 'not_acknowledged'],
            ['status' => 'not_acknowledged', 'ack_type' => 'dial_a'],
            ['stage' => 'for_acknowledgement', 'ack_type' => 'dial_a'],
            ['ack_type' => 'dial_a'],
        ] as $filters) {
            $this->actingAs($this->dealer)->get(route('requests.index', $filters))->assertOk()
                ->assertViewHas('requests', function ($requests) use ($propertyRequest, $expected) {
                    $this->assertSame($expected ? [$propertyRequest->id] : [], $requests->pluck('id')->all());

                    return true;
                });
        }
    }

    private function assertInHouseAcknowledgementCount(PropertyRequest $propertyRequest, int $expected): void
    {
        foreach (['requests.index', 'dashboard'] as $routeName) {
            $response = $this->actingAs($this->dealer)->get(route($routeName));
            $response->assertOk()->assertViewHas('counts', function ($counts) use ($expected) {
                $this->assertSame($expected, $counts['ack_in_house']);
                $this->assertSame($expected, $counts['not_acknowledged']);
                $this->assertSame(0, $counts['ack_pm_manager']);
                $this->assertSame(0, $counts['ack_dial_a']);

                return true;
            });
            $this->assertMatchesRegularExpression(
                '/IN-HOUSE<\/span>\s*<strong class="substat-val">'.$expected.'<\/strong>/',
                $response->getContent()
            );
        }

        foreach ([
            ['status' => 'not_acknowledged'],
            ['status' => 'not_acknowledged', 'ack_type' => 'in_house'],
            ['stage' => 'for_acknowledgement', 'ack_type' => 'in_house'],
            ['ack_type' => 'in_house'],
        ] as $filters) {
            $this->actingAs($this->dealer)->get(route('requests.index', $filters))
                ->assertOk()->assertViewHas('requests', function ($requests) use ($propertyRequest, $expected) {
                    $this->assertSame($expected ? [$propertyRequest->id] : [], $requests->pluck('id')->all());

                    return true;
                });
        }
    }

    public function test_for_acknowledgement_counts_categorize_correctly(): void
    {
        // Request 1: Not yet assigned by PM Manager -> PM MANAGER
        $pmReq = PropertyRequest::create([
            'reference_no' => 'REQ-PM-001',
            'dealer_id' => $this->branch->id,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Test',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        // Request 2: Assigned to Dial-A, not yet acknowledged -> DIAL-A
        $dialReq = PropertyRequest::create([
            'reference_no' => 'REQ-DIAL-001',
            'dealer_id' => $this->branch->id,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Test',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
        ]);

        // Request 3: Set to In-House, not yet scheduled for inspection -> IN-HOUSE
        $inHouseReq = PropertyRequest::create([
            'reference_no' => 'REQ-INH-001',
            'dealer_id' => $this->branch->id,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Test',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'in_house',
            'assignment_phase' => 'proceeded',
            'in_house_inspection_start_date' => null,
        ]);

        $response = $this->actingAs($this->dealer)->get(route('requests.index'));
        $response->assertOk();
        $response->assertViewHas('counts', function ($counts) {
            return $counts['ack_pm_manager'] === 1
                && $counts['ack_dial_a'] === 1
                && $counts['ack_in_house'] === 1
                && $counts['not_acknowledged'] === 3;
        });

        // Test filtering by ack_type=dial_a
        $respDial = $this->actingAs($this->dealer)->get(route('requests.index', ['status' => 'not_acknowledged', 'ack_type' => 'dial_a']));
        $respDial->assertOk();
        $respDial->assertSee('REQ-DIAL-001');
        $respDial->assertDontSee('REQ-PM-001');
        $respDial->assertDontSee('REQ-INH-001');

        // Test filtering by ack_type=in_house
        $respInh = $this->actingAs($this->dealer)->get(route('requests.index', ['status' => 'not_acknowledged', 'ack_type' => 'in_house']));
        $respInh->assertOk();
        $respInh->assertSee('REQ-INH-001');
        $respInh->assertDontSee('REQ-DIAL-001');
        $respInh->assertDontSee('REQ-PM-001');

        // Test filtering by ack_type=pm_manager
        $respPm = $this->actingAs($this->dealer)->get(route('requests.index', ['status' => 'not_acknowledged', 'ack_type' => 'pm_manager']));
        $respPm->assertOk();
        $respPm->assertSee('REQ-PM-001');
        $respPm->assertDontSee('REQ-DIAL-001');
        $respPm->assertDontSee('REQ-INH-001');

        // Test Dial-A acknowledging by opening the request
        // Create an unread notification for dialA
        $this->dialA->notifications()->create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'type' => 'request_alert',
            'property_request_id' => $dialReq->id,
            'data' => ['kind' => 'new_request', 'title' => 'New Request', 'message' => 'Test'],
            'read_at' => null,
        ]);
        $this->actingAs($this->dialA)->get(route('requests.show', $dialReq))->assertOk();
        $this->assertNotNull($this->dialA->notifications()->first()->fresh()->read_at);

        // After Dial-A opened it, ack_dial_a is now 0
        $responseAfter = $this->actingAs($this->dealer)->get(route('requests.index'));
        $responseAfter->assertViewHas('counts', fn ($counts) => $counts['ack_dial_a'] === 0 && $counts['not_acknowledged'] === 2);
    }

    public function test_pm_manager_can_filter_by_ack_type_and_see_all_dealers(): void
    {
        $otherBranch = Dealer::create([
            'source_no' => 998, 'name' => 'Other Branch', 'city' => 'Makati', 'area' => 'Metro Manila', 'brand' => 'Honda',
        ]);
        $otherDealer = User::factory()->create(['role' => 'dealer', 'dealer_id' => $otherBranch->id]);

        // Request 1: Dealer 1, PM Review
        PropertyRequest::create([
            'reference_no' => 'REQ-DEALER1-PM',
            'dealer_id' => $this->branch->id,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Test',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        // Request 2: Dealer 2, Dial-A
        PropertyRequest::create([
            'reference_no' => 'REQ-DEALER2-DIAL',
            'dealer_id' => $otherBranch->id,
            'submitted_by' => $otherDealer->id,
            'submitter_name' => $otherDealer->name,
            'designation' => 'Dealer',
            'branch' => 'Makati',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Test',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
        ]);

        // Request 3: Dealer 1, In-House
        PropertyRequest::create([
            'reference_no' => 'REQ-DEALER1-INH',
            'dealer_id' => $this->branch->id,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Test',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'in_house',
            'assignment_phase' => 'proceeded',
            'in_house_inspection_start_date' => null,
        ]);

        // PM Manager sees counts for all dealers
        $response = $this->actingAs($this->manager)->get(route('requests.index'));
        $response->assertOk();
        $response->assertViewHas('counts', function ($counts) {
            return $counts['ack_pm_manager'] === 1
                && $counts['ack_dial_a'] === 1
                && $counts['ack_in_house'] === 1
                && $counts['not_acknowledged'] === 3;
        });

        // PM Manager filters by ack_type=pm_manager -> sees only REQ-DEALER1-PM
        $respPm = $this->actingAs($this->manager)->get(route('requests.index', ['status' => 'not_acknowledged', 'ack_type' => 'pm_manager']));
        $respPm->assertOk();
        $respPm->assertSee('REQ-DEALER1-PM');
        $respPm->assertDontSee('REQ-DEALER2-DIAL');
        $respPm->assertDontSee('REQ-DEALER1-INH');

        // PM Manager filters by ack_type=dial_a -> sees REQ-DEALER2-DIAL from Dealer 2
        $respDial = $this->actingAs($this->manager)->get(route('requests.index', ['status' => 'not_acknowledged', 'ack_type' => 'dial_a']));
        $respDial->assertOk();
        $respDial->assertSee('REQ-DEALER2-DIAL');
        $respDial->assertDontSee('REQ-DEALER1-PM');
        $respDial->assertDontSee('REQ-DEALER1-INH');

        // PM Manager filters by ack_type=in_house -> sees REQ-DEALER1-INH
        $respInh = $this->actingAs($this->manager)->get(route('requests.index', ['status' => 'not_acknowledged', 'ack_type' => 'in_house']));
        $respInh->assertOk();
        $respInh->assertSee('REQ-DEALER1-INH');
        $respInh->assertDontSee('REQ-DEALER1-PM');
        $respInh->assertDontSee('REQ-DEALER2-DIAL');
    }
}
