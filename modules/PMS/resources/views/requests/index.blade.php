@extends('layouts.app')
@section('sidebar-version', date('YmdHis', filemtime(resource_path('views/requests/index.blade.php'))) . ' index.blade.php')

@section('title', auth()->user()->isDealer() ? 'My Requests' : 'Requests')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/requests-print.css') }}?v={{ filemtime(public_path('css/requests-print.css')) }}">
@endpush

@section('content')
<?php
    $showsActivityProgress = true;
    $showRequestActions = auth()->user()->isManager();
?>

@include('partials.dashboard-stats')

<section class="panel" id="requests-panel">
    <div class="panel-heading requests-heading">
        <h2>{{ auth()->user()->isDealer() ? 'My Requests' : 'Requests' }}</h2>
        <div class="requests-actions">
            <a class="button button-light" id="export-requests" style="color: #172b42 !important;" href="{{ route('requests.export', array_merge(['month' => $selectedMonth], request()->except('page'))) }}" title="Download all requests matching the current filters">Export Excel</a>
            <a class="button button-primary" id="print-requests" style="color: #ffffff !important;" href="{{ route('requests.print', array_merge(['month' => $selectedMonth], request()->except('page', 'download'))) }}" target="_blank" rel="noopener" title="Preview and download requests matching the current filters as PDF">Print / Download PDF</a>
        </div>
    </div>

    @include('requests.partials.print-summary')

    @php
        $qfStage = request('stage', '');
        $qfStatus = request('status', '');
        $qfAckType = request('ack_type', '');
        $hasQuickFilter = (!empty($qfStage) && $qfStage !== 'all')
            || (!empty($qfStatus) && $qfStatus !== 'all' && $qfStatus !== '')
            || (!empty($qfAckType));
    @endphp

    @if($hasQuickFilter)
        <div class="rfg-quick-filter-banner" id="requests-quick-filter-banner" style="display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 10px 16px; margin-bottom: 12px; background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 8px; font-size: 13px; color: #1e40af;">
            <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                <span style="font-weight: 700; display: inline-flex; align-items: center; gap: 5px;">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"></polygon>
                    </svg>
                    Quick Filter Active:
                </span>
                <span style="display: inline-flex; align-items: center; gap: 4px; padding: 2px 10px; background: #dbeafe; border-radius: 999px; font-weight: 600;">
                    @if(!empty($qfStage) && $qfStage !== 'all')
                        <span>{{ in_array($qfStage, ['not_acknowledged', 'for_acknowledgement'], true) ? 'For Acknowledgement' : ucfirst(str_replace('_', ' ', $qfStage)) }}</span>
                        @if((!empty($qfStatus) && $qfStatus !== 'all') || !empty($qfAckType))
                            <span style="opacity:.5;">&rsaquo;</span>
                        @endif
                    @endif
                    @if(!empty($qfStatus) && $qfStatus !== 'all')
                        <span>
                            @if(in_array($qfStatus, ['not_acknowledged', 'for_acknowledgement']))
                                For Acknowledgement
                            @elseif($qfStatus === 'aging' || $qfStatus === 'overdue')
                                Aging Request
                            @elseif($qfStatus === 'on_going')
                                On-going
                            @else
                                {{ ucfirst(str_replace('_', ' ', $qfStatus)) }}
                            @endif
                        </span>
                        @if(!empty($qfAckType))
                            <span style="opacity:.5;">&rsaquo;</span>
                        @endif
                    @endif
                    @if(!empty($qfAckType))
                        <span>
                            @if($qfAckType === 'dial_a')
                                DIAL-A
                            @elseif($qfAckType === 'in_house')
                                IN-HOUSE
                            @elseif($qfAckType === 'pm_manager')
                                PM MANAGER
                            @else
                                {{ ucfirst(str_replace('_', ' ', $qfAckType)) }}
                            @endif
                        </span>
                    @endif
                </span>
                <span style="font-size: 12px; color: #3b82f6;">({{ number_format($requests->total()) }} {{ Str::plural('result', $requests->total()) }})</span>
            </div>
            <a href="{{ route('requests.index', request()->except(['page', 'stage', 'status', 'ack_type'])) }}" data-clear-quick-filter style="display: inline-flex; align-items: center; gap: 4px; padding: 4px 12px; background: #fff; border: 1px solid #93c5fd; border-radius: 6px; color: #2563eb; font-size: 12px; font-weight: 600; text-decoration: none; white-space: nowrap; transition: background .15s;" title="Clear this stage/status filter">
                <span>&times;</span> Clear Quick Filter
            </a>
        </div>
    @endif

    <form class="filter-bar" id="requests-filter-form" data-cascading-filter-form method="GET">
        <div class="filter-field filter-field-search {{ request()->filled('search') ? 'is-active' : '' }}" title="Search Ticket Number">
            <span class="filter-icon-box" aria-hidden="true">
                <svg class="filter-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="11" cy="11" r="8"></circle>
                    <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                </svg>
            </span>
            <label class="filter-label" for="request-filter-search">Search</label>
            <input name="search" id="request-filter-search" value="{{ request('search') }}" placeholder="Ticket Number" aria-label="Search Ticket number, Ticket Number">
        </div>

        <div class="filter-field filter-field-month {{ (request()->filled('month') && request('month') !== now()->format('Y-m')) ? 'is-active' : '' }}" title="Search Month">
            <span class="filter-icon-box" aria-hidden="true">
                <svg class="filter-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                    <line x1="16" y1="2" x2="16" y2="6"></line>
                    <line x1="8" y1="2" x2="8" y2="6"></line>
                    <line x1="3" y1="10" x2="21" y2="10"></line>
                </svg>
            </span>
            <label class="filter-label" for="request-filter-month">Search Month -</label>
            <input type="month" name="month" id="request-filter-month" value="{{ in_array('pm_review', [request('stage'), request('status')], true) && !request()->filled('month') ? '' : $selectedMonth }}" title="Search Month -" aria-label="Search Month -">
        </div>

        @unless(auth()->user()->isDealer())
            <div class="filter-field filter-field-area {{ (request()->filled('area') || request()->filled('branch')) ? 'is-active' : '' }}" title="Search Area">
                <span class="filter-icon-box" aria-hidden="true">
                    <svg class="filter-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path>
                        <circle cx="12" cy="10" r="3"></circle>
                    </svg>
                </span>
                <label class="filter-label" for="request-filter-area">Search</label>
                <select name="area" id="request-filter-area" data-cascading="combined-area" data-default-label="All Areas" title="Search Area" aria-label="Search Area">
                    <option value="">All Areas</option>
                    @foreach($areasWithCities as $areaOption => $cityList)
                        <optgroup label="{{ $areaOption }}">
                            <option value="{{ $areaOption }}" @selected(($selectedAreaRaw ?? '') === $areaOption || ($selectedArea === $areaOption && empty($selectedBranch)))>{{ $areaOption }} (All)</option>
                            @foreach($cityList as $cityOption)
                                <?php $combinedVal = $cityOption.' - '.$areaOption; ?>
                                <option value="{{ $combinedVal }}" @selected(($selectedAreaRaw ?? '') === $combinedVal || ($selectedBranch === $cityOption && $selectedArea === $areaOption))>{{ $combinedVal }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
            </div>

            <div class="filter-field filter-field-dealer {{ (request()->filled('brand') || request()->filled('dealer')) ? 'is-active' : '' }}" title="Search Dealer">
                <span class="filter-icon-box" aria-hidden="true">
                    <svg class="filter-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path>
                        <polyline points="9 22 9 12 15 12 15 22"></polyline>
                    </svg>
                </span>
                <label class="filter-label" for="request-filter-brand">Search</label>
                <select name="brand" id="request-filter-brand" data-cascading="brand" data-default-label="All Dealers" title="Search Dealer" aria-label="Search Dealer">
                    <option value="">All Dealers</option>
                    @foreach($brands as $brandOption)
                        <option value="{{ $brandOption }}" @selected($selectedBrand === $brandOption)>{{ $brandOption }}</option>
                    @endforeach
                </select>
            </div>
        @endunless

        {{-- Hidden stage/status inputs – populated by dashboard stat-card quick-filter JS --}}
        <input type="hidden" name="stage" id="request-filter-stage" value="{{ request('stage', '') }}">
        <input type="hidden" name="ack_type" id="request-filter-ack-type" value="{{ request('ack_type', '') }}">

        <div class="filter-field filter-field-status {{ (request()->filled('status') && request('status') !== 'all') ? 'is-active' : '' }}" title="Search Progress">
            <span class="filter-icon-box" aria-hidden="true">
                <svg class="filter-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10"></circle>
                    <polyline points="12 6 12 12 16 14"></polyline>
                </svg>
            </span>
            <label class="filter-label" for="request-filter-status">Search</label>
            <select name="status" id="request-filter-status" title="Search Progress" aria-label="Search Progress">
                <option value="">All Progress</option>
                <option value="on_going" @selected(request('status') === 'on_going' || request('status') === 'in_progress')>On-going</option>
                <option value="pending" @selected(request('status') === 'pending')>Pending</option>
                <option value="completed" @selected(request('status') === 'completed')>Completed</option>
            </select>
        </div>

        <div class="filter-field filter-field-priority {{ request()->filled('priority') ? 'is-active' : '' }}" title="Search Priority">
            <span class="filter-icon-box" aria-hidden="true">
                <svg class="filter-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"></path>
                    <line x1="4" y1="22" x2="4" y2="15"></line>
                </svg>
            </span>
            <label class="filter-label" for="request-filter-priority">Search</label>
            <select name="priority" id="request-filter-priority" title="Search Priority" aria-label="Search Priority">
                <option value="">All priorities</option>
                @foreach(['urgent', 'regular'] as $priority)<option value="{{ $priority }}" @selected(request('priority') === $priority)>{{ ucfirst($priority) }}</option>@endforeach
            </select>
        </div>

        @unless(auth()->user()->isDialA())
        <div class="filter-field filter-field-assign-type {{ (request()->filled('assign_type') && request('assign_type') !== 'all') ? 'is-active' : '' }}" title="Search Request Type">
            <span class="filter-icon-box" aria-hidden="true">
                <svg class="filter-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                    <circle cx="8.5" cy="7" r="4"></circle>
                    <polyline points="17 11 19 13 23 9"></polyline>
                </svg>
            </span>
            <label class="filter-label" for="request-filter-assign-type">Search</label>
            <select name="assign_type" id="request-filter-assign-type" title="Search Request Type" aria-label="Search Request Type">
                <option value="">All Request Types</option>
                <option value="in_house" @selected(in_array(request('assign_type', request('assignment_type')), ['in_house', 'in house', 'In house', 'In House'], true))>In house</option>
                <option value="dial_a" @selected(in_array(request('assign_type', request('assignment_type')), ['dial_a', 'dial a', 'Dial-A', 'Dial A'], true))>Dial-A</option>
                <option value="others" @selected(in_array(request('assign_type', request('assignment_type')), ['others', 'Others'], true))>Others</option>
            </select>
        </div>
        @endunless

        <?php
            $hasActiveFilters = request()->filled('search')
                || (request()->filled('month') && request('month') !== now()->format('Y-m'))
                || (!auth()->user()->isDealer() && (request()->filled('area') || request()->filled('branch') || request()->filled('brand') || request()->filled('dealer')))
                || (request()->filled('stage') && request('stage') !== 'all')
                || (request()->filled('status') && request('status') !== 'all')
                || (request()->filled('assign_type') && request('assign_type') !== 'all')
                || request()->filled('ack_type')
                || request()->filled('priority');
        ?>
        <button class="button button-primary" type="submit">Filter</button>
        <a class="button button-light {{ $hasActiveFilters ? 'has-active' : '' }}" href="{{ route('requests.index') }}">Reset</a>
    </form>

    <script id="requests-directory-data" data-cascading-matrix type="application/json">
    {!! json_encode($directoryMatrix) !!}
    </script>

    <div class="table-scroll">
        <table class="data-table requests-table">
            <thead>
                <tr>
                    <th>REQUEST NO.</th>
                    <th>BRANCH / AREA</th>
                    <th>REPAIR CATEGORY</th>
                    <th>PRIORITY</th>
                    <th>Request Submission Date &amp; Time</th>
                    <th>Activity Completion Date &amp; Time</th>
                    <th>Aging</th>
                    <th>Activity Progress</th>
                    @if($showRequestActions)
                        <th>ACTIONS</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse($requests as $item)
                    <tr>
                        <td><a class="reference" href="{{ route('requests.show', $item) }}">{{ $item->reference_no }}</a></td>
                        <td title="{{ $item->dealer?->name }}"><strong>{{ $item->display_branch }}</strong><small>{{ $item->display_dealer_name }} · {{ $item->area ?? $item->dealer?->area }}</small></td>
                        <td><span class="badge category-badge">{{ $item->request_type }}</span></td>
                        <td><span class="badge priority-{{ $item->priority }}">{{ $item->priority_label }}</span></td>
                        <td>
                            <div class="submitted-date-block">
                                <span class="date-val">{{ $item->created_at->format('M d, Y') }}</span>
                                <small class="time-val">{{ $item->created_at->format('h:i A') }}</small>
                            </div>
                        </td>
                        <td>
                            @php
                                $inspectionDoneAt = $item->effective_inspection_completed_at;
                                $workOrderDoneAt = $item->effective_work_order_completed_at;
                                $serviceReportDoneAt = $item->effective_service_report_completed_at;
                            @endphp
                            <div class="activity-completions-block">
                                <div class="activity-completion-item">
                                    <span class="activity-completion-label">Inspection:</span>
                                    @if($inspectionDoneAt)
                                        <div class="activity-completion-datetime">
                                            <span class="date-val">{{ $inspectionDoneAt->format('M d, Y') }}</span>
                                            <small class="time-val">{{ $inspectionDoneAt->format('h:i A') }}</small>
                                        </div>
                                    @else
                                        <small class="time-val date-pending">Not completed</small>
                                    @endif
                                </div>
                                <div class="activity-completion-item">
                                    <span class="activity-completion-label">Work Order:</span>
                                    @if($workOrderDoneAt)
                                        <div class="activity-completion-datetime">
                                            <span class="date-val">{{ $workOrderDoneAt->format('M d, Y') }}</span>
                                            <small class="time-val">{{ $workOrderDoneAt->format('h:i A') }}</small>
                                        </div>
                                    @else
                                        <small class="time-val date-pending">Not completed</small>
                                    @endif
                                </div>
                                <div class="activity-completion-item">
                                    <span class="activity-completion-label">Service Report:</span>
                                    @if($serviceReportDoneAt)
                                        <div class="activity-completion-datetime">
                                            <span class="date-val">{{ $serviceReportDoneAt->format('M d, Y') }}</span>
                                            <small class="time-val">{{ $serviceReportDoneAt->format('h:i A') }}</small>
                                        </div>
                                    @else
                                        <small class="time-val date-pending">Not completed</small>
                                    @endif
                                </div>
                                @if($item->completed_at)
                                    <div class="activity-completion-item activity-completed-total">
                                        <span class="activity-completion-label">Completed:</span>
                                        <div class="activity-completion-datetime">
                                            <span class="date-val">{{ $item->completed_at->format('M d, Y') }}</span>
                                            <small class="time-val">{{ $item->completed_at->format('h:i A') }}</small>
                                        </div>
                                    </div>
                                @endif
                            </div>
                        </td>
                        <td class="activity-aging-cell">
                            @php
                                $reqDate = $item->request_date ? \Illuminate\Support\Carbon::parse($item->request_date) : $item->created_at;
                                $viewMonthDate = !empty($selectedMonth) ? \Illuminate\Support\Carbon::createFromFormat('!Y-m', $selectedMonth) : now();
                                $isTransitioned = $reqDate && ($reqDate->format('Y-m') < $viewMonthDate->format('Y-m'));
                                $fromMonthName = $reqDate ? ($reqDate->format('Y') !== $viewMonthDate->format('Y') ? $reqDate->format('F Y') : $reqDate->format('F')) : null;
                            @endphp
                            @if($isTransitioned && $fromMonthName)
                                <div style="margin-bottom: 5px;">
                                    <span class="month-transition-notice" title="Request from {{ $fromMonthName }}" style="display: inline-flex; align-items: center; gap: 4px; padding: 2.5px 8px; font-size: 11px; font-weight: 700; line-height: 1.2; color: #854d0e; background: #fef9c3; border: 1px solid #facc15; border-radius: 999px; white-space: nowrap; box-shadow: 0 1px 2px rgba(234, 179, 8, 0.15);">
                                        <span class="month-transition-indicator" aria-hidden="true" style="width: 6px; height: 6px; border-radius: 50%; background: #eab308; flex-shrink: 0;"></span>
                                        <svg viewBox="0 0 20 20" fill="currentColor" width="11" height="11" aria-hidden="true" style="flex-shrink: 0;">
                                            <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/>
                                        </svg>
                                        <span>From {{ $fromMonthName }}</span>
                                    </span>
                                </div>
                            @endif
                            @if($item->status === 'completed' || $item->completed_at)
                                <small class="time-val date-pending">—</small>
                            @else
                                @php
                                    $inspectionAge = $item->getActivityAge('inspection');
                                    $workOrderAge = $item->getActivityAge('work-order');
                                    $serviceReportAge = $item->getActivityAge($item->isInHouse() ? 'completion' : 'service-report');
                                @endphp
                                <div class="activity-completions-block activity-aging-block">
                                    <div class="activity-completion-item">
                                        <span class="activity-completion-label">Inspection:</span>
                                        <div class="activity-aging-val">
                                            @if(!empty($inspectionAge['is_started']) && empty($inspectionAge['is_completed']))
                                                @include('requests.partials.activity-age-badge', ['age' => $inspectionAge, 'compact' => true, 'hideCompleted' => true])
                                            @else
                                                <small class="time-val date-pending">—</small>
                                            @endif
                                        </div>
                                    </div>
                                    <div class="activity-completion-item">
                                        <span class="activity-completion-label">Work Order:</span>
                                        <div class="activity-aging-val">
                                            @if(!empty($workOrderAge['is_started']) && empty($workOrderAge['is_completed']))
                                                @include('requests.partials.activity-age-badge', ['age' => $workOrderAge, 'compact' => true, 'hideCompleted' => true])
                                            @else
                                                <small class="time-val date-pending">—</small>
                                            @endif
                                        </div>
                                    </div>
                                    <div class="activity-completion-item">
                                        <span class="activity-completion-label">Service Report:</span>
                                        <div class="activity-aging-val">
                                            @if(!empty($serviceReportAge['is_started']) && empty($serviceReportAge['is_completed']))
                                                @include('requests.partials.activity-age-badge', ['age' => $serviceReportAge, 'compact' => true, 'hideCompleted' => true])
                                            @else
                                                <small class="time-val date-pending">—</small>
                                            @endif
                                        </div>
                                    </div>
                                </div>
                            @endif
                        </td>
                        <td class="activity-progress-cell">@include('requests.partials.activity-progress', ['requestItem' => $item, 'compact' => true])</td>
                        @if($showRequestActions)
                            <td>
                                @if($item->isAwaitingPmReview() || $item->assigned_at)
                                    <a class="table-action" href="{{ route('requests.show', $item) }}#request-assignment">{{ $item->isAwaitingPmReview() ? 'Assign' : ($item->isAssignmentStaged() ? 'Proceed' : 'View Assignment') }}</a>
                                 @elseif(auth()->user()->canEditRequestPriority())
                                <button type="button" class="table-action button-link" data-open-priority-modal
                                        data-reference="{{ $item->reference_no }}"
                                        data-priority="{{ $item->priority }}"
                                        data-remarks="{{ $item->priority_remarks ?? '' }}"
                                        data-url="{{ route('requests.priority', $item) }}"
                                        title="Edit Priority Status"
                                        style="background:none; border:none; padding:0; cursor:pointer; font-size:12px;">
                                    Edit Priority
                                </button>
                                @endif
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="{{ $showRequestActions ? 9 : 8 }}"><div class="empty-state">No matching requests found.</div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="pagination-wrap">{{ $requests->links() }}</div>
</section>

@if(auth()->user()->canEditRequestPriority())
    @include('requests.partials.edit-priority-modal')
@endif
@endsection
