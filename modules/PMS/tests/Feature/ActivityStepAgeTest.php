<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\User;
use Database\Seeders\DealerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ActivityStepAgeTest extends TestCase
{
    use RefreshDatabase;

    private User $dealer;
    private User $pmManager;
    private User $dialA;
    private User $admin;
    private Dealer $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DealerSeeder::class);

        $this->branch = Dealer::first();

        $this->dealer = User::factory()->create([
            'role' => 'dealer',
            'dealer_id' => $this->branch->id,
            'name' => 'Dealer Tester',
        ]);

        $this->pmManager = User::factory()->create([
            'role' => 'pm_manager',
            'name' => 'PM Leader',
        ]);

        $this->dialA = User::factory()->create([
            'role' => 'dial_a',
            'name' => 'Dial-A Tech',
        ]);

        $this->admin = User::factory()->create([
            'role' => 'admin',
            'name' => 'System Admin',
        ]);
    }

    public function test_calculate_activity_age_unit_thresholds(): void
    {
        $request = new PropertyRequest();
        $base = Carbon::parse('2026-09-20 10:00:00');

        // 1. Pending (not started)
        $pending = $request->calculateActivityAge(null, null, false, false);
        $this->assertSame(0, $pending['days']);
        $this->assertSame('Pending', $pending['label']);
        $this->assertSame('pending', $pending['level']);
        $this->assertSame('gray', $pending['color']);

        // 2. 0 days (same calendar day)
        Carbon::setTestNow($base->copy()->addHours(4));
        $day0 = $request->calculateActivityAge($base, null, true, false);
        $this->assertSame(0, $day0['days']);
        $this->assertSame('0 days', $day0['label']);
        $this->assertSame('normal', $day0['level']);
        $this->assertSame('green', $day0['color']);

        // 3. Exactly 1 day -> yellow warning
        Carbon::setTestNow($base->copy()->addDays(1));
        $day1 = $request->calculateActivityAge($base, null, true, false);
        $this->assertSame(1, $day1['days']);
        $this->assertSame('1 day', $day1['label']);
        $this->assertSame('warning', $day1['level']);
        $this->assertSame('yellow', $day1['color']);

        // 4. 2 days and above -> red danger
        Carbon::setTestNow($base->copy()->addDays(2));
        $day2 = $request->calculateActivityAge($base, null, true, false);
        $this->assertSame(2, $day2['days']);
        $this->assertSame('2 days', $day2['label']);
        $this->assertSame('danger', $day2['level']);
        $this->assertSame('red', $day2['color']);

        // 5. 5 days -> red danger
        Carbon::setTestNow($base->copy()->addDays(5));
        $day5 = $request->calculateActivityAge($base, null, true, false);
        $this->assertSame(5, $day5['days']);
        $this->assertSame('5 days', $day5['label']);
        $this->assertSame('danger', $day5['level']);

        // 6. Frozen age on completion:
        // Completed at 1 day, tested at 5 days later:
        $completedAt = $base->copy()->addDays(1);
        $frozen = $request->calculateActivityAge($base, $completedAt, true, true);
        $this->assertSame(1, $frozen['days']);
        $this->assertSame('1 day', $frozen['label']);
        $this->assertSame('warning', $frozen['level']);
        $this->assertTrue($frozen['is_completed']);

        Carbon::setTestNow(null);
    }

    public function test_in_house_activity_aging_and_completed_freezing(): void
    {
        $submittedAt = Carbon::parse('2026-09-20 08:00:00');
        Carbon::setTestNow($submittedAt);

        $request = PropertyRequest::create([
            'reference_no' => 'GPM-20260920-INHOUSE',
            'dealer_id' => $this->branch->id,
            'dealer_name' => $this->branch->name,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Principal',
            'branch' => $this->branch->city,
            'area' => $this->branch->area,
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Breaker tripping.',
            'request_date' => $submittedAt->toDateString(),
            'due_date' => $submittedAt->copy()->addDays(4)->toDateString(),
            'status' => 'pending',
            'assignment_type' => 'in_house',
            'assignment_phase' => 'proceeded',
            'created_at' => $submittedAt,
        ]);

        // At submission (day 0):
        $inspAge = $request->getActivityAge('inspection');
        $this->assertSame(0, $inspAge['days']);
        $this->assertSame('normal', $inspAge['level']);

        $woAge = $request->getActivityAge('work_order');
        $this->assertSame('pending', $woAge['level']);

        // Advance 1 day: Inspection is active and reaches 1 day (yellow)
        Carbon::setTestNow($submittedAt->copy()->addDays(1));
        $inspAge1 = $request->getActivityAge('inspection');
        $this->assertSame(1, $inspAge1['days']);
        $this->assertSame('warning', $inspAge1['level']);
        $this->assertSame('yellow', $inspAge1['color']);

        // PM completes inspection at day 1:
        $inspectionDoneAt = $submittedAt->copy()->addDays(1);
        $request->update([
            'in_house_inspection_completed_at' => $inspectionDoneAt,
            'status' => 'on_going',
        ]);
        $request->refresh();

        // Advance to 3 days after submission (2 days after inspection completion):
        Carbon::setTestNow($submittedAt->copy()->addDays(3));

        // Inspection age must be frozen at 1 day!
        $inspFrozen = $request->getActivityAge('inspection');
        $this->assertSame(1, $inspFrozen['days']);
        $this->assertTrue($inspFrozen['is_completed']);

        // Work order is now 3 days from request submission (danger/red):
        $woActive = $request->getActivityAge('work_order');
        $this->assertSame(3, $woActive['days']);
        $this->assertSame('danger', $woActive['level']);
        $this->assertSame('red', $woActive['color']);

        // Completion is still pending:
        $compPending = $request->getActivityAge('completion');
        $this->assertSame('pending', $compPending['level']);

        Carbon::setTestNow(null);
    }

    public function test_dial_a_activity_aging_and_ui_rendering(): void
    {
        $submittedAt = Carbon::parse('2026-09-20 09:00:00');
        Carbon::setTestNow($submittedAt);

        $request = PropertyRequest::create([
            'reference_no' => 'GPM-20260920-DIALA',
            'dealer_id' => $this->branch->id,
            'dealer_name' => $this->branch->name,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Principal',
            'branch' => $this->branch->city,
            'area' => $this->branch->area,
            'request_type' => 'General Repairs',
            'priority' => 'regular',
            'description' => 'Fix ceiling leak.',
            'request_date' => $submittedAt->toDateString(),
            'due_date' => $submittedAt->copy()->addDays(4)->toDateString(),
            'status' => 'pending',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
            'assigned_support_id' => $this->dialA->id,
            'created_at' => $submittedAt,
        ]);

        // Advance by 1 day:
        Carbon::setTestNow($submittedAt->copy()->addDays(1));

        $response = $this->actingAs($this->dealer)->get(route('requests.show', $request));
        $response->assertOk();

        // 1 day reached: shows yellow warning indicator
        $response->assertSee('activity-age-warning');
        $response->assertSee('indicator-yellow');
        $response->assertSee('1 day');

        // Advance by 2 days:
        Carbon::setTestNow($submittedAt->copy()->addDays(2));

        $response = $this->actingAs($this->dealer)->get(route('requests.show', $request));
        $response->assertOk();

        // 2 days reached: shows red danger indicator
        $response->assertSee('activity-age-danger');
        $response->assertSee('indicator-red');
        $response->assertSee('2 days');

        // Index page renders the age badge in compact mode
        $indexResponse = $this->actingAs($this->dealer)->get(route('requests.index'));
        $indexResponse->assertOk();
        $indexResponse->assertSee('activity-age-badge');
        $indexResponse->assertSee('indicator-red');

        Carbon::setTestNow(null);
    }

    public function test_requests_index_has_aging_column_beside_completion_datetime(): void
    {
        $submittedAt = Carbon::parse('2026-09-18 08:00:00');
        Carbon::setTestNow($submittedAt);

        $request = PropertyRequest::create([
            'reference_no' => 'GPM-20260918-AGINGCOL',
            'dealer_id' => $this->branch->id,
            'dealer_name' => $this->branch->name,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Principal',
            'branch' => $this->branch->city,
            'area' => $this->branch->area,
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Testing Aging column layout.',
            'request_date' => $submittedAt->toDateString(),
            'due_date' => $submittedAt->copy()->addDays(4)->toDateString(),
            'status' => 'pending',
            'assignment_type' => 'in_house',
            'created_at' => $submittedAt,
        ]);

        // Advance 2 days so Inspection reaches 2 days (red indicator)
        Carbon::setTestNow($submittedAt->copy()->addDays(2));

        foreach ([$this->dealer, $this->pmManager, $this->admin] as $user) {
            $response = $this->actingAs($user)->get(route('requests.index'));
            $response->assertOk();

            $content = $response->getContent();

            // Verify Aging header exists and is positioned between Activity Completion Date & Time and Activity Progress
            $datetimePos = strpos($content, 'Activity Completion Date &amp; Time');
            $agingPos = strpos($content, '<th>Aging</th>');
            $progressPos = strpos($content, 'Activity Progress');

            $this->assertNotFalse($datetimePos, "Activity Completion Date & Time not found for {$user->role}");
            $this->assertNotFalse($agingPos, "Aging header not found for {$user->role}");
            $this->assertNotFalse($progressPos, "Activity Progress header not found for {$user->role}");

            $this->assertTrue($datetimePos < $agingPos, "Aging column must follow Activity Completion Date & Time");
            $this->assertTrue($agingPos < $progressPos, "Aging column must precede Activity Progress");

            // Verify the row contains activity-aging-cell
            $response->assertSee('activity-aging-cell');
            $response->assertSee('activity-aging-val');

            // Inspection is 2 days old -> red indicator
            $response->assertSee('indicator-red');
            $response->assertSee('2 days');
        }

        Carbon::setTestNow(null);
    }

    public function test_show_page_and_activity_overview_body_hides_normal_age_badge_while_table_displays_it(): void
    {
        $submittedAt = Carbon::parse('2026-09-20 08:00:00');
        Carbon::setTestNow($submittedAt);

        $request = PropertyRequest::create([
            'reference_no' => 'GPM-20260920-NORMALTEST',
            'dealer_id' => $this->branch->id,
            'dealer_name' => $this->branch->name,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Principal',
            'branch' => $this->branch->city,
            'area' => $this->branch->area,
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Normal age test.',
            'request_date' => $submittedAt->toDateString(),
            'due_date' => $submittedAt->copy()->addDays(4)->toDateString(),
            'status' => 'pending',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
            'assigned_support_id' => $this->dialA->id,
            'created_at' => $submittedAt,
        ]);

        // On day 0 (age is normal / 0 days):
        // 1. PM Manager answering/viewing request:
        $pmResponse = $this->actingAs($this->pmManager)->get(route('requests.show', $request));
        $pmResponse->assertOk();
        $pmResponse->assertDontSee('activity-age-normal');

        // 2. Dial-A answering/viewing request:
        $dialAResponse = $this->actingAs($this->dialA)->get(route('requests.show', $request));
        $dialAResponse->assertOk();
        $dialAResponse->assertDontSee('activity-age-normal');

        // 3. Dealer viewing request:
        $dealerResponse = $this->actingAs($this->dealer)->get(route('requests.show', $request));
        $dealerResponse->assertOk();
        $dealerResponse->assertDontSee('activity-age-normal');

        // 4. In contrast, the table (requests.index) DOES display the normal badge:
        $indexResponse = $this->actingAs($this->pmManager)->get(route('requests.index'));
        $indexResponse->assertOk();
        $indexResponse->assertSee('activity-age-normal');
        $indexResponse->assertSee('0 days');

        Carbon::setTestNow(null);
    }

    public function test_completed_status_does_not_display_age_badge_on_show_page(): void
    {
        $submittedAt = Carbon::parse('2026-09-15 08:00:00');
        $completedAt = Carbon::parse('2026-09-18 16:00:00');
        Carbon::setTestNow($completedAt);

        // 1. Dial-A request that is completed
        $dialARequest = PropertyRequest::create([
            'reference_no' => 'GPM-20260915-COMPLETEDIALA',
            'dealer_id' => $this->branch->id,
            'dealer_name' => $this->branch->name,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Principal',
            'branch' => $this->branch->city,
            'area' => $this->branch->area,
            'request_type' => 'Aircon Servicing',
            'priority' => 'regular',
            'description' => 'Completed Dial-A test request.',
            'request_date' => $submittedAt->toDateString(),
            'due_date' => $submittedAt->copy()->addDays(5)->toDateString(),
            'status' => 'completed',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
            'assigned_support_id' => $this->dialA->id,
            'inspection_date' => $submittedAt->toDateString(),
            'inspection_completed_at' => $submittedAt->copy()->addDay(),
            'work_order_completed_at' => $submittedAt->copy()->addDays(2),
            'service_report_completed_at' => $completedAt,
            'completed_at' => $completedAt,
            'created_at' => $submittedAt,
        ]);

        // When viewing the completed request, PM Manager, Dial-A, and Dealer must NOT see activity-age-badge on show page
        foreach ([$this->pmManager, $this->dialA, $this->dealer] as $user) {
            $showResponse = $this->actingAs($user)->get(route('requests.show', $dialARequest));
            $showResponse->assertOk();
            $showResponse->assertDontSee('activity-age-badge');
            if ($user->isDialA() || $user->isDealer()) {
                $showResponse->assertSee('View Report (PDF)')
                    ->assertSee(route('requests.print', [
                        'search' => $dialARequest->reference_no,
                        'status' => 'completed',
                        'month' => $submittedAt->format('Y-m'),
                        'request_summary' => 1,
                    ]));
                $this->actingAs($user)->get(route('requests.print', [
                    'search' => $dialARequest->reference_no,
                    'status' => 'completed',
                    'month' => $submittedAt->format('Y-m'),
                    'request_summary' => 1,
                ]))->assertOk()->assertSee($dialARequest->reference_no);
            }
        }

        // Table (requests.index) must NOT display activity-aging-val or activity-age-badge when status is completed
        $indexResponse = $this->actingAs($this->pmManager)->get(route('requests.index'));
        $indexResponse->assertOk();
        $indexResponse->assertDontSee('activity-aging-val');
        $indexResponse->assertDontSee('activity-age-badge');

        // 2. In-house request that is completed
        $inHouseRequest = PropertyRequest::create([
            'reference_no' => 'GPM-20260915-COMPLETEINHOUSE',
            'dealer_id' => $this->branch->id,
            'dealer_name' => $this->branch->name,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Principal',
            'branch' => $this->branch->city,
            'area' => $this->branch->area,
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Completed In-house test request.',
            'request_date' => $submittedAt->toDateString(),
            'due_date' => $submittedAt->copy()->addDays(5)->toDateString(),
            'status' => 'completed',
            'assignment_type' => 'in_house',
            'in_house_inspection_completed_at' => $submittedAt->copy()->addDay(),
            'in_house_work_order_completed_at' => $submittedAt->copy()->addDays(2),
            'in_house_completed_at' => $completedAt,
            'completed_at' => $completedAt,
            'created_at' => $submittedAt,
        ]);

        foreach ([$this->pmManager, $this->dealer] as $user) {
            $inHouseShowResponse = $this->actingAs($user)->get(route('requests.show', $inHouseRequest));
            $inHouseShowResponse->assertOk();
            $inHouseShowResponse->assertDontSee('activity-age-badge');
            if ($user->isDealer()) {
                $inHouseShowResponse->assertSee('View Report (PDF)')
                    ->assertSee(route('requests.print', [
                        'search' => $inHouseRequest->reference_no,
                        'status' => 'completed',
                        'month' => $submittedAt->format('Y-m'),
                        'request_summary' => 1,
                    ]));
                $this->actingAs($user)->get(route('requests.print', [
                    'search' => $inHouseRequest->reference_no,
                    'status' => 'completed',
                    'month' => $submittedAt->format('Y-m'),
                    'request_summary' => 1,
                ]))->assertOk()->assertSee($inHouseRequest->reference_no);
            }
        }

        Carbon::setTestNow(null);
    }

    public function test_table_hides_aging_badge_on_completed_stages_and_only_shows_on_active_step(): void
    {
        $submittedAt = Carbon::parse('2026-09-20 08:00:00');
        $now = $submittedAt->copy()->addDays(2);
        Carbon::setTestNow($now);

        // Request has Inspection and Work Order completed, Service Report on-going:
        $request = PropertyRequest::create([
            'reference_no' => 'GPM-20260920-STAGECOMPL',
            'dealer_id' => $this->branch->id,
            'dealer_name' => $this->branch->name,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Principal',
            'branch' => $this->branch->city,
            'area' => $this->branch->area,
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Testing stage aging completion.',
            'request_date' => $submittedAt->toDateString(),
            'due_date' => $submittedAt->copy()->addDays(5)->toDateString(),
            'status' => 'on_going',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
            'assigned_support_id' => $this->dialA->id,
            'inspection_date' => $submittedAt->toDateString(),
            'inspection_completed_at' => $submittedAt->copy()->addDay(),
            'work_order_completed_at' => $now,
            'created_at' => $submittedAt,
        ]);

        foreach ([$this->pmManager, $this->dealer, $this->dialA] as $user) {
            $response = $this->actingAs($user)->get(route('requests.index'));
            $response->assertOk();

            $content = $response->getContent();

            // Extract the table row for this request
            $rowStart = strpos($content, $request->reference_no);
            $this->assertNotFalse($rowStart, "Request row not found for {$user->role}");
            $rowEnd = strpos($content, '</tr>', $rowStart);
            $rowHtml = substr($content, $rowStart, $rowEnd - $rowStart);

            // In the row's Aging column:
            // Service Report is on-going -> shows 0 days aging badge
            $this->assertStringContainsString('Service Report:', $rowHtml);
            $this->assertStringContainsString('activity-age-badge', $rowHtml);

            // Inspection and Work Order are completed -> their aging values show '—'
            // Count of activity-age-badge in the row must be exactly 1 (only Service Report)
            $badgeCount = substr_count($rowHtml, 'activity-age-badge');
            $this->assertSame(1, $badgeCount, "Only the active step should have an aging badge, completed steps must not.");
        }

        Carbon::setTestNow(null);
    }

    public function test_calendar_day_aging_september_23_to_24_shows_1_day_yellow_caution_and_2_days_red_danger(): void
    {
        // Submitted in the afternoon of September 23:
        $submittedAt = Carbon::parse('2026-09-23 14:30:00');
        Carbon::setTestNow($submittedAt);

        $request = PropertyRequest::create([
            'reference_no' => 'GPM-20260923-CALENDAR',
            'dealer_id' => $this->branch->id,
            'dealer_name' => $this->branch->name,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Principal',
            'branch' => $this->branch->city,
            'area' => $this->branch->area,
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Calendar day aging test.',
            'request_date' => $submittedAt->toDateString(),
            'due_date' => $submittedAt->copy()->addDays(5)->toDateString(),
            'status' => 'pending',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
            'assigned_support_id' => $this->dialA->id,
            'created_at' => $submittedAt,
        ]);

        // 1. Next morning: September 24 at 08:02:18 (only 17.5 hours passed, but next calendar day!)
        Carbon::setTestNow(Carbon::parse('2026-09-24 08:02:18'));

        $ageSept24 = $request->getActivityAge('inspection');
        $this->assertSame(1, $ageSept24['days']);
        $this->assertSame('1 day', $ageSept24['label']);
        $this->assertSame('warning', $ageSept24['level']);
        $this->assertSame('yellow', $ageSept24['color']);

        // Show page displays yellow color, 1 day, and caution icon
        $showResponse = $this->actingAs($this->dealer)->get(route('requests.show', $request));
        $showResponse->assertOk();
        $showResponse->assertSee('activity-age-warning');
        $showResponse->assertSee('indicator-yellow');
        $showResponse->assertSee('1 day');
        // Caution triangle icon path:
        $showResponse->assertSee('M8.257 3.099c.765-1.36');

        // Table (requests.index) also displays 1 day yellow badge:
        $indexResponse = $this->actingAs($this->dealer)->get(route('requests.index'));
        $indexResponse->assertOk();
        $indexResponse->assertSee('activity-age-warning');
        $indexResponse->assertSee('indicator-yellow');
        $indexResponse->assertSee('1 day');

        // 2. September 25: 2 days and above -> red danger and danger icon
        Carbon::setTestNow(Carbon::parse('2026-09-25 08:02:18'));

        $ageSept25 = $request->getActivityAge('inspection');
        $this->assertSame(2, $ageSept25['days']);
        $this->assertSame('2 days', $ageSept25['label']);
        $this->assertSame('danger', $ageSept25['level']);
        $this->assertSame('red', $ageSept25['color']);

        $showResponse2 = $this->actingAs($this->dealer)->get(route('requests.show', $request));
        $showResponse2->assertOk();
        $showResponse2->assertSee('activity-age-danger');
        $showResponse2->assertSee('indicator-red');
        $showResponse2->assertSee('2 days');
        // Danger circle icon path:
        $showResponse2->assertSee('M18 10a8 8 0 11-16 0');

        Carbon::setTestNow(null);
    }

    public function test_september_22_submission_to_september_24_shows_2_days_red_danger_on_service_report_step(): void
    {
        // Submitted on September 22, 2026 at 02:42 PM:
        $submittedAt = Carbon::parse('2026-09-22 14:42:00');
        Carbon::setTestNow($submittedAt);

        $request = PropertyRequest::create([
            'reference_no' => 'GPM-20260922-EXACTSCENARIO',
            'dealer_id' => $this->branch->id,
            'dealer_name' => $this->branch->name,
            'submitted_by' => $this->dealer->id,
            'submitter_name' => $this->dealer->name,
            'designation' => 'Principal',
            'branch' => $this->branch->city,
            'area' => $this->branch->area,
            'request_type' => 'Aircon Servicing',
            'priority' => 'regular',
            'description' => 'Exact user screenshot scenario.',
            'request_date' => $submittedAt->toDateString(),
            'due_date' => $submittedAt->copy()->addDays(5)->toDateString(),
            'status' => 'on_going',
            'assignment_type' => 'dial_a',
            'assignment_phase' => 'proceeded',
            'assigned_support_id' => $this->dialA->id,
            'inspection_date' => Carbon::parse('2026-09-23 18:02:00')->toDateString(),
            'inspection_completed_at' => Carbon::parse('2026-09-23 18:02:00'),
            'work_order_completed_at' => Carbon::parse('2026-09-23 18:14:00'),
            'created_at' => $submittedAt,
        ]);

        // Current time: September 24, 2026 morning (08:31:50)
        Carbon::setTestNow(Carbon::parse('2026-09-24 08:31:50'));

        $srAge = $request->getActivityAge('service_report');
        $this->assertSame(2, $srAge['days']);
        $this->assertSame('2 days', $srAge['label']);
        $this->assertSame('danger', $srAge['level']);
        $this->assertSame('red', $srAge['color']);

        // Check index table output:
        $indexResponse = $this->actingAs($this->dealer)->get(route('requests.index'));
        $indexResponse->assertOk();

        $content = $indexResponse->getContent();
        $rowStart = strpos($content, $request->reference_no);
        $rowEnd = strpos($content, '</tr>', $rowStart);
        $rowHtml = substr($content, $rowStart, $rowEnd - $rowStart);

        // Service Report shows 2 days red danger badge with danger icon:
        $this->assertStringContainsString('activity-age-danger', $rowHtml);
        $this->assertStringContainsString('indicator-red', $rowHtml);
        $this->assertStringContainsString('2 days', $rowHtml);
        $this->assertStringContainsString('M18 10a8 8 0 11-16 0', $rowHtml);

        // Completed steps show '—'
        $this->assertSame(1, substr_count($rowHtml, 'activity-age-badge'));

        // Check show page output:
        $showResponse = $this->actingAs($this->dealer)->get(route('requests.show', $request));
        $showResponse->assertOk();
        $showResponse->assertSee('activity-age-danger');
        $showResponse->assertSee('indicator-red');
        $showResponse->assertSee('2 days');
        $showResponse->assertSee('M18 10a8 8 0 11-16 0');

        Carbon::setTestNow(null);
    }
}
