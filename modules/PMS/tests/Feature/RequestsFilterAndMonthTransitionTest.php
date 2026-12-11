<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RequestsFilterAndMonthTransitionTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $submitter;
    private Dealer $dealer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = User::factory()->create(['role' => 'pm_manager']);
        $this->submitter = User::factory()->create(['role' => 'dealer']);
        $this->dealer = Dealer::create([
            'source_no' => 999,
            'name' => 'Toyota Pasig',
            'city' => 'Pasig',
            'area' => 'Metro Manila',
            'brand' => 'Toyota',
        ]);
        $this->submitter->update(['dealer_id' => $this->dealer->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_filtering_table_filters_dashboard_stats_numbers(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-18 10:00:00'));

        $otherDealer = Dealer::create([
            'source_no' => 998,
            'name' => 'Honda Cebu',
            'city' => 'Cebu City',
            'area' => 'Visayas',
            'brand' => 'Honda',
        ]);

        // Request 1: Toyota Pasig, Urgent, September
        PropertyRequest::create([
            'reference_no' => 'REQ-TOYOTA-URGENT',
            'dealer_id' => $this->dealer->id,
            'submitted_by' => $this->submitter->id,
            'submitter_name' => $this->submitter->name,
            'designation' => 'Staff',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Aircon Repair',
            'priority' => 'urgent',
            'description' => 'Toyota Urgent',
            'request_date' => '2026-09-10',
            'due_date' => '2026-09-14',
            'status' => 'pending',
            'assignment_type' => 'in_house',
        ]);

        // Request 2: Honda Cebu, Regular, September
        PropertyRequest::create([
            'reference_no' => 'REQ-HONDA-REGULAR',
            'dealer_id' => $otherDealer->id,
            'submitted_by' => $this->submitter->id,
            'submitter_name' => $this->submitter->name,
            'designation' => 'Staff',
            'branch' => 'Cebu City',
            'area' => 'Visayas',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Honda Regular',
            'request_date' => '2026-09-12',
            'due_date' => '2026-09-16',
            'status' => 'pending',
            'assignment_type' => 'dial_a',
        ]);

        // Unfiltered for September: Total = 2
        $response = $this->actingAs($this->manager)->get(route('requests.index', ['month' => '2026-09']));
        $response->assertOk();
        $response->assertSee('REQ-TOYOTA-URGENT');
        $response->assertSee('REQ-HONDA-REGULAR');

        $counts = $response->viewData('counts');
        $this->assertEquals(2, $counts['total']);

        // Filter by Priority = urgent: Total in stats should be 1
        $responseUrgent = $this->actingAs($this->manager)->get(route('requests.index', [
            'month' => '2026-09',
            'priority' => 'urgent',
        ]));
        $responseUrgent->assertOk();
        $responseUrgent->assertSee('REQ-TOYOTA-URGENT');
        $responseUrgent->assertDontSee('REQ-HONDA-REGULAR');
        $urgentCounts = $responseUrgent->viewData('counts');
        $this->assertEquals(1, $urgentCounts['total']);

        // Filter by Area = Metro Manila: Total in stats should be 1
        $responseArea = $this->actingAs($this->manager)->get(route('requests.index', [
            'month' => '2026-09',
            'area' => 'Metro Manila',
        ]));
        $responseArea->assertOk();
        $responseArea->assertSee('REQ-TOYOTA-URGENT');
        $responseArea->assertDontSee('REQ-HONDA-REGULAR');
        $areaCounts = $responseArea->viewData('counts');
        $this->assertEquals(1, $areaCounts['total']);

        // Filter by Request Type / assign_type = dial_a: Total in stats should be 1 (Honda)
        $responseDialA = $this->actingAs($this->manager)->get(route('requests.index', [
            'month' => '2026-09',
            'assign_type' => 'dial_a',
        ]));
        $responseDialA->assertOk();
        $responseDialA->assertDontSee('REQ-TOYOTA-URGENT');
        $responseDialA->assertSee('REQ-HONDA-REGULAR');
        $dialACounts = $responseDialA->viewData('counts');
        $this->assertEquals(1, $dialACounts['total']);

        // Filter by Search = TOYOTA: Total in stats should be 1
        $responseSearch = $this->actingAs($this->manager)->get(route('requests.index', [
            'month' => '2026-09',
            'search' => 'TOYOTA',
        ]));
        $responseSearch->assertOk();
        $responseSearch->assertSee('REQ-TOYOTA-URGENT');
        $responseSearch->assertDontSee('REQ-HONDA-REGULAR');
        $searchCounts = $responseSearch->viewData('counts');
        $this->assertEquals(1, $searchCounts['total']);
    }

    public function test_month_transition_hides_completed_and_carries_over_uncompleted_with_yellow_notice(): void
    {
        // Transition to October 2026
        Carbon::setTestNow(Carbon::parse('2026-10-05 09:00:00'));

        // Request A: Created in September, COMPLETED in September
        $completedInSep = PropertyRequest::create([
            'reference_no' => 'REQ-SEP-COMPLETED',
            'dealer_id' => $this->dealer->id,
            'submitted_by' => $this->submitter->id,
            'submitter_name' => $this->submitter->name,
            'designation' => 'Staff',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Aircon Repair',
            'priority' => 'regular',
            'description' => 'Done in September',
            'request_date' => '2026-09-08',
            'due_date' => '2026-09-12',
            'status' => 'completed',
            'completed_at' => '2026-09-15 14:00:00',
        ]);

        // Request B: Created in September, NOT completed (on_going)
        $uncompletedFromSep = PropertyRequest::create([
            'reference_no' => 'REQ-SEP-UNCOMPLETED',
            'dealer_id' => $this->dealer->id,
            'submitted_by' => $this->submitter->id,
            'submitter_name' => $this->submitter->name,
            'designation' => 'Staff',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Aircon Repair',
            'priority' => 'regular',
            'description' => 'Still ongoing from September',
            'request_date' => '2026-09-20',
            'due_date' => '2026-09-24',
            'status' => 'on_going',
            'completed_at' => null,
        ]);

        // Request C: Created in October, uncompleted
        $octoberRequest = PropertyRequest::create([
            'reference_no' => 'REQ-OCT-NEW',
            'dealer_id' => $this->dealer->id,
            'submitted_by' => $this->submitter->id,
            'submitter_name' => $this->submitter->name,
            'designation' => 'Staff',
            'branch' => 'Pasig',
            'area' => 'Metro Manila',
            'request_type' => 'Carpentry & Woodworks',
            'priority' => 'regular',
            'description' => 'Brand new in October',
            'request_date' => '2026-10-02',
            'due_date' => '2026-10-06',
            'status' => 'pending',
            'completed_at' => null,
        ]);

        // When viewing October (either default or explicitly):
        $response = $this->actingAs($this->manager)->get(route('requests.index', ['month' => '2026-10']));
        $response->assertOk();

        // 1. Should NOT display completed requests of previous month
        $response->assertDontSee('REQ-SEP-COMPLETED');

        // 2. Should display uncompleted requests of previous month (exemption carried over)
        $response->assertSee('REQ-SEP-UNCOMPLETED');

        // 3. Should display requests of current month
        $response->assertSee('REQ-OCT-NEW');

        // 4. On the Aging column for REQ-SEP-UNCOMPLETED, it should have a yellow notice saying "From September"
        $response->assertSee('From September');
        $response->assertSee('month-transition-notice');
        $response->assertSee('#fef9c3', false); // yellow background
        $response->assertSee('#facc15', false); // yellow border
        $response->assertSee('#854d0e', false); // yellow text

        // 5. REQ-OCT-NEW is from October, so it should not say "From October"
        $response->assertDontSee('From October');

        // 6. Verify stats grid counts in October include the carried over request + new October request
        $counts = $response->viewData('counts');
        $this->assertEquals(2, $counts['total']); // REQ-SEP-UNCOMPLETED + REQ-OCT-NEW
        $this->assertEquals(0, $counts['completed']);

        // Now check September: both September requests are visible in September, but October request is not
        $responseSep = $this->actingAs($this->manager)->get(route('requests.index', ['month' => '2026-09']));
        $responseSep->assertOk();
        $responseSep->assertSee('REQ-SEP-COMPLETED');
        $responseSep->assertSee('REQ-SEP-UNCOMPLETED');
        $responseSep->assertDontSee('REQ-OCT-NEW');
        $responseSep->assertDontSee('From September'); // Not transitioned when viewing September
    }
}
