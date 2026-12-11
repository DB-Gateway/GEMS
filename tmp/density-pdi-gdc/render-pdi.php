<?php
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ViewErrorBag;
use Carbon\Carbon;
require __DIR__.'/../../modules/GW-NVPDI/vendor/autoload.php';
$app = require __DIR__.'/../../modules/GW-NVPDI/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$app['url']->forceRootUrl('http://127.0.0.1:8004/modules/GW-NVPDI/public');
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
$user = (new App\Models\User)->forceFill(['id' => 999, 'name' => 'Preview User', 'system_role' => 'grm', 'branch' => 'Sample Branch']);
auth()->setUser($user);
$month = Carbon::parse('2026-11-01');
$dates = collect(range(0, 34))->map(function ($offset) use ($month) {
    $date = $month->copy()->startOfWeek(Carbon::SUNDAY)->addDays($offset);
    return ['date' => $date, 'date_string' => $date->toDateString(), 'is_today' => $date->isSameDay('2026-11-03'), 'in_month' => $date->month === 11, 'count' => 0, 'capacity' => 10, 'remaining' => 10, 'state' => 'empty', 'is_override' => false];
});
$data = [
    'errors' => new ViewErrorBag,
    'role' => 'grm', 'metrics' => [],
    'metricCards' => collect([
        ['For Revision', 'Requests returned for correction', 'blue'],
        ['Rejected', 'Requests rejected', 'red'],
        ['Pending GM', 'Awaiting GM approval', 'orange'],
        ['Pending BOM', 'Waiting for final schedule', 'cyan'],
        ['Scheduled', 'Active branch release schedules', 'green'],
        ['Damaged On Hold', 'Sent to GM for decision', 'orange'],
        ['Released Units', 'Security confirmed Unit Out', 'green'],
    ])->map(fn ($card) => ['label' => $card[0], 'hint' => $card[1], 'color' => $card[2], 'icon' => '✓', 'value' => 4, 'url' => '#'])->all(),
    'releaseCalendar' => ['month' => $month, 'weeks' => $dates->chunk(7), 'month_schedules' => collect(), 'previous_month' => '2026-10', 'next_month' => '2026-12'],
    'releaseSnapshot' => ['date' => Carbon::parse('2026-11-03'), 'active_count' => 0, 'total_capacity' => 10, 'standard_capacity' => 10, 'additional_units' => 0, 'override_reason' => null, 'branch' => 'Sample Branch'],
    'quickActions' => [], 'selectedDaySchedules' => collect(),
];
$html = Blade::render(<<<'BLADE'
@extends('layouts.app', ['title' => 'GRM Dashboard', 'subtitle' => 'My PDI requests and schedules'])
@section('content')
<div class="grm-dashboard-page">@include('dashboards.partials.role-dashboard-content')</div>
@endsection
BLADE, $data);
file_put_contents(__DIR__.'/pdi.html', $html);
echo "PDI GRM dashboard rendered with fixture records.\n";
$user->system_role = 'administrator';
$adminDays = $dates->map(fn ($day) => $day + ['ready' => 0, 'in_preparation' => 0]);
$adminData = [
    'errors' => new ViewErrorBag,
    'metrics' => array_fill_keys(['releases_today', 'pending_gm', 'pending_bom', 'ready', 'with_damage', 'in_preparation', 'active_branches'], 4),
    'branches' => collect(['Sample Branch']), 'selectedBranch' => null,
    'selectedPeriod' => 'today', 'periodLabel' => 'Today',
    'calendar' => ['month' => $month, 'weeks' => $adminDays->chunk(7), 'previous_month' => '2026-10', 'next_month' => '2026-12'],
    'branchSummaries' => collect([['branch' => 'Sample Branch', 'location' => 'Metro Manila', 'state' => 'normal', 'releases_today' => 4, 'pending_total' => 2, 'ready' => 2, 'with_damage' => 0, 'capacity_percentage' => 40]]),
    'mapBranchSummaries' => collect(),
    'pipeline' => collect(['grm', 'gm', 'bom', 'preparation', 'ready', 'released'])->map(fn ($key) => ['key' => $key, 'label' => ucfirst($key), 'count' => 4]),
    'recentTransactions' => collect(), 'recentlyReleased' => collect(),
    'pendingApprovals' => collect(), 'recentUsers' => collect([$user]),
    'analytics' => ['release_trend' => [], 'approval_turnaround' => [], 'top_branches' => []], 'alerts' => collect(),
];
file_put_contents(__DIR__.'/pdi-admin.html', view('dashboards.administrator-command-center', $adminData)->render());
echo "PDI administrator dashboard rendered with fixture records.\n";
