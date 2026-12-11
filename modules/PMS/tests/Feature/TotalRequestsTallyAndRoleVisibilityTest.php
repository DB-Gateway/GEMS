<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\User;
use Database\Seeders\DealerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TotalRequestsTallyAndRoleVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private Dealer $branch1;
    private Dealer $branch2;
    private User $dealer1A;
    private User $dealer1B;
    private User $dealer2;
    private User $pmManager;
    private User $dialA1;
    private User $dialA2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DealerSeeder::class);

        $this->branch1 = Dealer::create([
            'source_no' => 901,
            'name' => 'Branch One Dealer',
            'city' => 'Pasig',
            'area' => 'Metro Manila',
            'brand' => 'Brand A',
        ]);

        $this->branch2 = Dealer::create([
            'source_no' => 902,
            'name' => 'Branch Two Dealer',
            'city' => 'Makati',
            'area' => 'Metro Manila',
            'brand' => 'Brand B',
        ]);

        $this->dealer1A = User::factory()->create(['role' => 'dealer', 'dealer_id' => $this->branch1->id, 'name' => 'Dealer 1A']);
        $this->dealer1B = User::factory()->create(['role' => 'dealer', 'dealer_id' => $this->branch1->id, 'name' => 'Dealer 1B']);
        $this->dealer2 = User::factory()->create(['role' => 'dealer', 'dealer_id' => $this->branch2->id, 'name' => 'Dealer 2']);
        $this->pmManager = User::factory()->create(['role' => 'pm_manager', 'name' => 'PM Manager']);
        $this->dialA1 = User::factory()->create(['role' => 'dial_a', 'name' => 'Dial-A Tech 1']);
        $this->dialA2 = User::factory()->create(['role' => 'dial_a', 'name' => 'Dial-A Tech 2']);
    }

    public function test_pm_manager_sees_all_requests_and_unacknowledged_counts_tally(): void
    {
        // Request 1: Branch 1, unacknowledged by PM manager (pending_review)
        $reqUnack = PropertyRequest::create([
            'reference_no' => 'REQ-TEST-UNACK',
            'dealer_id' => $this->branch1->id,
            'submitted_by' => $this->dealer1A->id,
            'submitter_name' => $this->dealer1A->name,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Unacknowledged request',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        // Request 2: Branch 1, assigned to Dial-A 1, proceeded, in progress
        $reqDialA = PropertyRequest::create([
            'reference_no' => 'REQ-TEST-DIALA',
            'dealer_id' => $this->branch1->id,
            'submitted_by' => $this->dealer1B->id,
            'submitter_name' => $this->dealer1B->name,
            'assigned_support_id' => $this->dialA1->id,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Aircon Repair',
            'priority' => 'urgent',
            'description' => 'Dial-A request',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'on_going',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
            'assignment_proceeded_at' => now(),
            'inspection_date' => today(),
            'inspection_completed_at' => now(),
        ]);

        // Request 3: Branch 2, completed
        $reqCompleted = PropertyRequest::create([
            'reference_no' => 'REQ-TEST-COMPLETED',
            'dealer_id' => $this->branch2->id,
            'submitted_by' => $this->dealer2->id,
            'submitter_name' => $this->dealer2->name,
            'assigned_support_id' => $this->dialA2->id,
            'designation' => 'Dealer',
            'branch' => 'Makati',
            'area' => 'Metro Manila',
            'request_type' => 'Civil Works',
            'priority' => 'regular',
            'description' => 'Completed request',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'completed',
            'completed_at' => now(),
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
            'inspection_completed_at' => now(),
            'work_order_completed_at' => now(),
            'service_report_completed_at' => now(),
        ]);

        // PM Manager sees all 3 requests
        $response = $this->actingAs($this->pmManager)->get(route('dashboard'));
        $response->assertOk();
        $response->assertViewHas('counts', function ($counts) {
            $total = $counts['total'];
            $this->assertSame(3, $total);
            $this->assertSame(1, $counts['not_acknowledged']);
            $this->assertSame(1, $counts['ack_pm_manager']);
            $this->assertSame(1, $counts['completed']);

            // Stages must tally to total
            $this->assertSame($total, $counts['inspection_pending'] + $counts['inspection_ongoing'] + $counts['inspection_completed']);
            $this->assertSame($total, $counts['work_order_pending'] + $counts['work_order_ongoing'] + $counts['work_order_completed']);
            $this->assertSame($total, $counts['service_report_pending'] + $counts['service_report_ongoing'] + $counts['service_report_completed']);

            return true;
        });

        // Clicking Total Requests (status=all) returns all 3 requests
        $indexResponse = $this->actingAs($this->pmManager)->get(route('requests.index', ['status' => 'all']));
        $indexResponse->assertOk();
        $indexResponse->assertSee('REQ-TEST-UNACK');
        $indexResponse->assertSee('REQ-TEST-DIALA');
        $indexResponse->assertSee('REQ-TEST-COMPLETED');
    }

    public function test_dealer_is_scoped_to_their_specific_branch_and_tallies_include_unacknowledged(): void
    {
        // Request 1: Branch 1, submitted by Dealer 1A, unacknowledged
        PropertyRequest::create([
            'reference_no' => 'REQ-BRANCH1-UNACK',
            'dealer_id' => $this->branch1->id,
            'submitted_by' => $this->dealer1A->id,
            'submitter_name' => $this->dealer1A->name,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Unacknowledged',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        // Request 2: Branch 1, submitted by Dealer 1B (another user at same branch)
        PropertyRequest::create([
            'reference_no' => 'REQ-BRANCH1-1B',
            'dealer_id' => $this->branch1->id,
            'submitted_by' => $this->dealer1B->id,
            'submitter_name' => $this->dealer1B->name,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Aircon Repair',
            'priority' => 'regular',
            'description' => 'Same branch request by 1B',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'in_house',
            'assignment_phase' => 'proceeded',
        ]);

        // Request 3: Branch 2, submitted by Dealer 2 (different branch)
        PropertyRequest::create([
            'reference_no' => 'REQ-BRANCH2-D2',
            'dealer_id' => $this->branch2->id,
            'submitted_by' => $this->dealer2->id,
            'submitter_name' => $this->dealer2->name,
            'designation' => 'Dealer',
            'branch' => 'Makati',
            'area' => 'Metro Manila',
            'request_type' => 'Civil Works',
            'priority' => 'regular',
            'description' => 'Branch 2 request',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'in_house',
            'assignment_phase' => 'proceeded',
        ]);

        // Dealer 1A checks dashboard: only sees Branch 1 (2 requests total), not Branch 2
        $response = $this->actingAs($this->dealer1A)->get(route('dashboard'));
        $response->assertOk();
        $response->assertViewHas('counts', function ($counts) {
            $total = $counts['total'];
            $this->assertSame(2, $total);
            $this->assertSame(1, $counts['ack_pm_manager']);
            $this->assertSame(1, $counts['ack_in_house']);
            $this->assertSame(2, $counts['not_acknowledged']);

            // Stages must tally to total for their branch
            $this->assertSame($total, $counts['inspection_pending'] + $counts['inspection_ongoing'] + $counts['inspection_completed']);
            $this->assertSame($total, $counts['work_order_pending'] + $counts['work_order_ongoing'] + $counts['work_order_completed']);
            $this->assertSame($total, $counts['service_report_pending'] + $counts['service_report_ongoing'] + $counts['service_report_completed']);

            return true;
        });

        // Dealer 1A checks requests index: sees requests from Branch 1 (even 1B's request), but not Branch 2
        $indexResponse = $this->actingAs($this->dealer1A)->get(route('requests.index', ['status' => 'all']));
        $indexResponse->assertOk();
        $indexResponse->assertSee('REQ-BRANCH1-UNACK');
        $indexResponse->assertSee('REQ-BRANCH1-1B');
        $indexResponse->assertDontSee('REQ-BRANCH2-D2');
    }

    public function test_dial_a_users_share_proceeded_requests_and_unassigned_pm_reviews_are_excluded(): void
    {
        // Request 1: Assigned to Dial-A Tech 1, proceeded
        PropertyRequest::create([
            'reference_no' => 'REQ-DIAL-TECH1',
            'dealer_id' => $this->branch1->id,
            'submitted_by' => $this->dealer1A->id,
            'submitter_name' => $this->dealer1A->name,
            'assigned_support_id' => $this->dialA1->id,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Assigned to Tech 1',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
        ]);

        // Request 2: Assigned to Dial-A Tech 2, proceeded
        PropertyRequest::create([
            'reference_no' => 'REQ-DIAL-TECH2',
            'dealer_id' => $this->branch1->id,
            'submitted_by' => $this->dealer1A->id,
            'submitter_name' => $this->dealer1A->name,
            'assigned_support_id' => $this->dialA2->id,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Aircon Repair',
            'priority' => 'regular',
            'description' => 'Assigned to Tech 2',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
        ]);

        // Request 3: Pending PM review (not yet assigned to Dial-A)
        PropertyRequest::create([
            'reference_no' => 'REQ-PENDING-PM',
            'dealer_id' => $this->branch1->id,
            'submitted_by' => $this->dealer1A->id,
            'submitter_name' => $this->dealer1A->name,
            'designation' => 'Dealer',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Civil Works',
            'priority' => 'regular',
            'description' => 'Awaiting PM review',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        foreach ([$this->dialA1, $this->dialA2] as $dialA) {
            // Both Dial-A users see the same team queue and stage totals.
            $response = $this->actingAs($dialA)->get(route('dashboard'));
            $response->assertOk()->assertSee('REQ-DIAL-TECH1')->assertSee('REQ-DIAL-TECH2')->assertDontSee('REQ-PENDING-PM');
            $response->assertViewHas('counts', function ($counts) {
                $total = $counts['total'];
                $this->assertSame(2, $total);

                // Stages must tally to total.
                $this->assertSame($total, $counts['inspection_pending'] + $counts['inspection_ongoing'] + $counts['inspection_completed']);
                $this->assertSame($total, $counts['work_order_pending'] + $counts['work_order_ongoing'] + $counts['work_order_completed']);
                $this->assertSame($total, $counts['service_report_pending'] + $counts['service_report_ongoing'] + $counts['service_report_completed']);

                return true;
            });

            $this->get(route('requests.index', ['status' => 'all']))
                ->assertOk()->assertSee('REQ-DIAL-TECH1')->assertSee('REQ-DIAL-TECH2')->assertDontSee('REQ-PENDING-PM');
        }
    }
}
