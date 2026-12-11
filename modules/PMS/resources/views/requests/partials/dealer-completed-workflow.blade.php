@php
    $inspectionDone = (bool) $propertyRequest->inspection_completed_at || $propertyRequest->status === 'completed';
    $inspectionDateSet = (bool) $propertyRequest->inspection_date;
    $workOrderDone = (bool) $propertyRequest->work_order_completed_at || $propertyRequest->status === 'completed';
    $workOrderStarted = (bool) $propertyRequest->work_order_start_date;
    $serviceReportDone = (bool) $propertyRequest->service_report_completed_at || $propertyRequest->status === 'completed';
    $hasServiceReportFiles = $propertyRequest->serviceReportFiles->isNotEmpty();
    $isFullyCompleted = $propertyRequest->status === 'completed' && (bool) $propertyRequest->completed_at;

    $dialAName = $dialAName ?? $propertyRequest->assignedSupport?->name;
    $representativesList = $representativesList->unique(fn ($name) => strtolower(trim((string) $name)));
    $workOrderRepresentativesList = $workOrderRepresentativesList->unique(fn ($name) => strtolower(trim((string) $name)));
@endphp

{{-- Step 1: Inspection Details --}}
<span class="sr-only">Completed Request Record</span>
<section id="step-inspection" class="panel workflow-card workflow-stage-card {{ !$inspectionDone && !$inspectionDateSet ? 'stage-locked-card' : '' }}">
    <div class="workflow-stage-head">
        <span class="stage-number {{ $inspectionDone ? 'number-complete' : '' }}">{{ $inspectionDone ? '✓' : '1' }}</span>
        <div>
            <h2>Inspection Details</h2>
        </div>
        <span class="stage-status {{ $inspectionDone ? 'stage-complete' : ($inspectionDateSet ? 'stage-active' : 'stage-waiting') }}">
            {{ $inspectionDone ? 'Completed' : ($inspectionDateSet ? 'On-going' : 'Awaiting Dial-A') }}
        </span>
        @include('requests.partials.activity-age-badge', ['age' => $propertyRequest->getActivityAge('inspection'), 'hideNormal' => true, 'hideCompleted' => true])
    </div>
    <div class="workflow-stage-body">
        <div class="inspection-readonly-grid">
            <div class="workflow-readonly">
                <span>Start Date</span>
                <strong>{{ $propertyRequest->inspection_date?->format('M d, Y') ?? 'Not recorded' }}{{ $propertyRequest->inspection_start_time_label ? ' at '.$propertyRequest->inspection_start_time_label : '' }}</strong>
            </div>
            <div class="workflow-readonly">
                <span>Completion Date</span>
                <strong>
                    @if($propertyRequest->inspection_completed_at)
                        {{ $propertyRequest->inspection_completed_at->format('M d, Y h:i A') }}
                    @elseif($inspectionDone && $propertyRequest->inspection_end_date)
                        {{ $propertyRequest->inspection_end_date->format('M d, Y') }}{{ $propertyRequest->inspection_end_time_label ? ' at '.$propertyRequest->inspection_end_time_label : '' }}
                    @elseif($inspectionDateSet)
                        On-going
                    @else
                        Pending
                    @endif
                </strong>
            </div>
            <div class="workflow-readonly">
                <span>Assigned Dial-A</span>
                <strong>{{ $representativesList->implode(', ') ?: 'None recorded' }}</strong>
            </div>
        </div>
        @php
            $inspectionFiles = $propertyRequest->inspectionFiles->concat($propertyRequest->inHouseInspectionFiles)->unique('id');
        @endphp
        <div class="workflow-file-gallery compact-file-gallery">
            @include('requests.partials.files', ['files' => $inspectionFiles, 'gallery' => true, 'emptyMessage' => 'No inspection attachments yet.'])
        </div>
        @include('requests.partials.activity-remarks', ['remarks' => $propertyRequest->previous_inspection_remarks ?: $propertyRequest->in_house_inspection_remarks, 'remarksLabel' => 'Previous Remarks (PM Manager)'])
        @include('requests.partials.activity-remarks', ['remarks' => $propertyRequest->inspection_remarks])
    </div>
</section>

{{-- Step 2: Work Order Details --}}
<section id="step-work-order" class="panel workflow-card workflow-stage-card {{ !$workOrderDone && !$workOrderStarted ? 'stage-locked-card' : '' }}">
    <div class="workflow-stage-head">
        <span class="stage-number {{ $workOrderDone ? 'number-complete' : '' }}">{{ $workOrderDone ? '✓' : '2' }}</span>
        <div>
            <h2>Work Order Details</h2>
        </div>
        <span class="stage-status {{ $workOrderDone ? 'stage-complete' : ($workOrderStarted ? 'stage-active' : ($inspectionDone ? 'stage-active' : 'stage-waiting')) }}">
            {{ $workOrderDone ? 'Completed' : ($workOrderStarted ? 'On-going' : ($inspectionDone ? 'Ready for Work Order' : 'Not Started')) }}
        </span>
        @include('requests.partials.activity-age-badge', ['age' => $propertyRequest->getActivityAge('work-order'), 'hideNormal' => true, 'hideCompleted' => true])
    </div>
    <div class="workflow-stage-body">
        <div class="inspection-readonly-grid">
            <div class="workflow-readonly">
                <span>Start Date</span>
                <strong>{{ $propertyRequest->work_order_start_date?->format('M d, Y') ?? 'Not recorded' }}{{ $propertyRequest->work_order_start_time_label ? ' at '.$propertyRequest->work_order_start_time_label : '' }}</strong>
            </div>
            <div class="workflow-readonly">
                <span>Completion Date</span>
                <strong>
                    @if($propertyRequest->work_order_completed_at)
                        {{ $propertyRequest->work_order_completed_at->format('M d, Y h:i A') }}
                    @elseif($workOrderDone && $propertyRequest->work_order_end_date)
                        {{ $propertyRequest->work_order_end_date->format('M d, Y') }}{{ $propertyRequest->work_order_end_time_label ? ' at '.$propertyRequest->work_order_end_time_label : '' }}
                    @elseif($workOrderStarted)
                        On-going
                    @else
                        Pending
                    @endif
                </strong>
            </div>
            <div class="workflow-readonly">
                <span>Representatives <span class="sr-only">Work Representative</span></span>
                <strong>{{ $workOrderRepresentativesList->implode(', ') ?: 'None recorded' }}</strong>
            </div>
        </div>
        <div class="workflow-file-gallery compact-file-gallery">
            @include('requests.partials.files', ['files' => $propertyRequest->workOrderFiles, 'gallery' => true, 'emptyMessage' => 'No Work Order attachments yet.'])
        </div>
        @include('requests.partials.activity-remarks', ['remarks' => $propertyRequest->work_order_remarks])
    </div>
</section>

{{-- Step 3: Service Report Details --}}
<section id="step-service-report" class="panel workflow-card workflow-stage-card {{ !$serviceReportDone && !$hasServiceReportFiles ? 'stage-locked-card' : '' }}">
    <div class="workflow-stage-head">
        <span class="stage-number {{ $serviceReportDone ? 'number-complete' : (($serviceReportDone || $hasServiceReportFiles) ? 'number-active' : '') }}">{{ $serviceReportDone ? '✓' : '3' }}</span>
        <div>
            <h2>Service Report Details</h2>
        </div>
        <span class="stage-status {{ $serviceReportDone ? 'stage-complete' : ($workOrderDone ? 'stage-active' : 'stage-waiting') }}">
            {{ $serviceReportDone ? 'Completed' : ($workOrderDone ? 'Ready for Service Report' : 'Not Started') }}
        </span>
        @include('requests.partials.activity-age-badge', ['age' => $propertyRequest->getActivityAge('service_report'), 'hideNormal' => true, 'hideCompleted' => true])
    </div>
    <div class="workflow-stage-body">
        <div class="inspection-readonly-grid">
            <div class="workflow-readonly">
                <span>Completion Date</span>
                <strong>
                    @if($propertyRequest->service_report_completed_at)
                        {{ $propertyRequest->service_report_completed_at->format('M d, Y h:i A') }}
                    @else
                        Pending
                    @endif
                </strong>
            </div>
        </div>
        <div class="workflow-file-gallery compact-file-gallery">
            @include('requests.partials.files', ['files' => $propertyRequest->serviceReportFiles, 'gallery' => true, 'emptyMessage' => 'No Service Report attachments yet.'])
        </div>
        @include('requests.partials.activity-remarks', ['remarks' => $propertyRequest->service_report_remarks])
    </div>
</section>

{{-- Step 4: Request Completion --}}
<section id="step-completion" class="panel workflow-card workflow-stage-card {{ !$isFullyCompleted ? 'stage-locked-card' : '' }}">
    <div class="workflow-stage-head">
        <span class="stage-number {{ $isFullyCompleted ? 'number-complete' : 'number-muted' }}">{{ $isFullyCompleted ? '✓' : '4' }}</span>
        <div>
            <h2>Request Completion</h2>
        </div>
        <span class="stage-status {{ $isFullyCompleted ? 'stage-complete' : 'stage-waiting' }}">
            {{ $isFullyCompleted ? 'Completed' : 'Pending' }}
        </span>
        @include('requests.partials.activity-age-badge', ['age' => $propertyRequest->getActivityAge('completion'), 'hideNormal' => true, 'hideCompleted' => true])
    </div>
    <div class="workflow-stage-body">
        <div class="inspection-readonly-grid">
            <div class="workflow-readonly">
                <span>Completion Date</span>
                <strong>{{ $propertyRequest->completed_at?->format('M d, Y h:i A') ?? 'Not completed yet' }}</strong>
            </div>
        </div>
        @if($isFullyCompleted)
            <div class="stage-success-message" style="margin-top: 12px;">
                The request was officially completed on {{ $propertyRequest->completed_at->format('M d, Y h:i A') }}.
            </div>
        @endif
    </div>
</section>
