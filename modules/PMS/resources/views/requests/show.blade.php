@extends('layouts.app')
@section('sidebar-version', date('YmdHis', filemtime(resource_path('views/requests/show.blade.php'))) . ' show.blade.php')

@section('title', $propertyRequest->reference_no)

@section('content')
@php
    $viewer = auth()->user();
    $showPreviousAssessments = $propertyRequest->shouldShowPreviousAssessments();
    $previousActivities = $showPreviousAssessments
        ? $propertyRequest->previousActivityAssessments()
            ->reject(fn ($activity) => ($activity['internal'] ?? false) && !$viewer->isManager() && !$viewer->isAdmin())
        : collect();
    $previousAssessmentFileIds = $previousActivities
        ->flatMap(fn ($activity) => $activity['files']->pluck('id'))
        ->concat($showPreviousAssessments ? $propertyRequest->previousPmAttachments()->pluck('id') : collect())
        ->unique();
    $previousAssessmentRemarks = $previousActivities->pluck('remarks')->filter();
    $inspectionDone = (bool) $propertyRequest->inspection_completed_at || $propertyRequest->status === 'completed';
    $workOrderDone = (bool) $propertyRequest->work_order_completed_at || $propertyRequest->status === 'completed';
    $serviceReportDone = (bool) $propertyRequest->service_report_completed_at || $propertyRequest->status === 'completed';
    $isFullyCompleted = $propertyRequest->status === 'completed';
    $hasServiceReportFiles = $propertyRequest->serviceReportFiles->isNotEmpty();
    $representativesList = collect([$propertyRequest->representative_1, $propertyRequest->representative_2, $propertyRequest->representative_3])->filter()->unique(fn ($name) => strtolower(trim((string) $name)));
    $inspectionRepresentativeInputs = collect(old('inspection_representatives', $representativesList->all()))->filter(fn ($value) => trim((string) $value) !== '')->values();
    $workOrderRepresentativesList = collect($propertyRequest->work_order_representatives ?? [])->filter()->unique(fn ($name) => strtolower(trim((string) $name)));
    $workOrderRepresentativeInputs = collect(old('work_order_representatives', $workOrderRepresentativesList->all()))->filter(fn ($value) => trim((string) $value) !== '')->values();
    $dialAName = $propertyRequest->assignedSupport?->name;
    $inspectionTimingOpen = $errors->hasAny(['inspection_date', 'inspection_start_time', 'inspection_end_time', 'inspection_representatives', 'inspection_file', 'inspection_files']);
    $inspectionDateSet = (bool) $propertyRequest->inspection_date;
    $inspectionStartTimeSet = (bool) $propertyRequest->inspection_start_time;
    $workOrderStarted = (bool) $propertyRequest->work_order_start_date;

    $inspectionStageStatus = $inspectionDone
        ? 'Completed'
        : ($inspectionDateSet ? 'On-going' : ($propertyRequest->isAssignmentStaged() ? 'Assigned to Dial-A - Awaiting Proceed' : ($propertyRequest->hasProceeded() ? 'Assigned to Dial-A - Ready for Inspection' : 'Awaiting Assignment')));
    $workOrderStageStatus = $workOrderDone
        ? 'Completed'
        : ($workOrderStarted ? 'On-going' : ($inspectionDone ? ($propertyRequest->hasProceeded() ? 'Assigned to Dial-A - Ready for Work Order' : 'Awaiting Dial-A Assignment') : 'Awaiting Inspection'));
    $serviceReportStageStatus = $serviceReportDone
        ? 'Completed'
        : (($propertyRequest->service_report_date || $hasServiceReportFiles) ? 'On-going' : ($workOrderDone ? ($propertyRequest->hasProceeded() ? 'Assigned to Dial-A - Ready for Service Report' : 'Awaiting Dial-A Assignment') : 'Awaiting Work Order'));

    $serviceReportActive = (bool) $propertyRequest->service_report_completed_at;
    $workOrderCompleted = (bool) $propertyRequest->work_order_completed_at;
    $workOrderScheduled = (bool) $propertyRequest->work_order_start_date;
    $inspectionCompleted = (bool) $propertyRequest->inspection_completed_at;
    $inspectionScheduled = (bool) $propertyRequest->inspection_date;

    $canUndoCompletion = $isFullyCompleted;
    $canUndoServiceReport = $serviceReportActive && ! $isFullyCompleted;
    $canUndoWorkOrder = $workOrderCompleted && ! $serviceReportActive && ! $isFullyCompleted;
    $canUndoWorkOrderSchedule = $workOrderScheduled && ! $workOrderCompleted && ! $serviceReportActive && ! $isFullyCompleted;
    $canUndoInspection = $inspectionCompleted && ! $workOrderCompleted && ! $workOrderScheduled && ! $serviceReportActive && ! $isFullyCompleted;
    $canUndoInspectionSchedule = $inspectionScheduled && ! $inspectionCompleted && ! $workOrderCompleted && ! $workOrderScheduled && ! $serviceReportActive && ! $isFullyCompleted;

    if ($inspectionDateSet && $inspectionRepresentativeInputs->isEmpty()) {
        $inspectionRepresentativeInputs = collect([$viewer->name]);
    }

    if ($workOrderStarted && $workOrderRepresentativeInputs->isEmpty()) {
        $workOrderRepresentativeInputs = collect([$viewer->name]);
    }
@endphp

<div class="page-heading heading-with-action request-detail-heading">
    <div>
        <p class="eyebrow">REQUEST DETAILS</p>
        <h1>{{ $propertyRequest->reference_no }}</h1>
    </div>
</div>

<div class="request-workflow-stack">
    <section class="panel workflow-card">
        <div class="workflow-card-head"><span class="workflow-title-icon">▣</span><h2>Request Information</h2></div>
        <div class="request-information-grid">
            <div class="request-information-column">
                <div class="request-information-row"><span>Request Number</span><strong>{{ $propertyRequest->reference_no }}</strong></div>
                <div class="request-information-row"><span>Request Type</span><strong>{{ $propertyRequest->request_type }}</strong></div>
                <div class="request-information-row"><span>Dealer</span><strong>{{ $propertyRequest->display_dealer_name }}</strong></div>
                <div class="request-information-row"><span>Branch</span><strong>{{ $propertyRequest->display_branch }}</strong></div>
                <div class="request-information-row">
                    <span>Priority</span>
                    <strong>
                        <span class="badge priority-{{ $propertyRequest->priority }}">{{ $propertyRequest->priority_label }}</span>
                        @if($viewer->canEditRequestPriority() && !$propertyRequest->assigned_at && !$propertyRequest->isAwaitingPmReview())
                            <button type="button" class="button button-light button-xs" data-open-priority-modal
                                    data-reference="{{ $propertyRequest->reference_no }}"
                                    data-priority="{{ $propertyRequest->priority }}"
                                    data-remarks="{{ $propertyRequest->priority_remarks ?? '' }}"
                                    data-url="{{ route('requests.priority', $propertyRequest) }}"
                                    style="margin-left: 8px; font-size: 11px; padding: 2px 8px; min-height: 24px; vertical-align: middle;"
                                    title="Edit Priority Status">
                                Edit
                            </button>
                        @endif
                    </strong>
                </div>
                @if($propertyRequest->priority_remarks)
                    <div class="request-information-row">
                        <span>Priority Remarks</span>
                        <strong style="font-weight: normal; color: #334155;">{{ $propertyRequest->priority_remarks }}</strong>
                    </div>
                @endif
                @if($propertyRequest->pm_reviewer_label || $propertyRequest->pm_reviewed_at)
                    <div class="request-information-row">
                        <span>Reviewed by</span>
                        <strong>{{ $propertyRequest->pm_reviewer_label ?: 'PM Manager' }}@if($propertyRequest->pm_reviewed_at) <small style="font-weight: normal; color: #64748b;">({{ $propertyRequest->pm_reviewed_at->format('M d, Y h:i A') }})</small>@endif</strong>
                    </div>
                @endif
            </div>
            <div class="request-information-column">
                <div class="request-information-row"><span>Submitted By</span><strong>{{ $propertyRequest->submitter_name }}</strong></div>
                <div class="request-information-row"><span>Designation</span><strong>{{ $propertyRequest->designation }}</strong></div>
                <div class="request-information-row"><span>Submitted Date</span><strong>{{ $propertyRequest->created_at->format('M d, Y h:i A') }}</strong></div>
                <div class="request-information-row"><span>Area</span><strong>{{ $propertyRequest->area }}</strong></div>
                <div class="request-information-row"><span>Status</span><strong><span class="badge status-{{ $propertyRequest->status }}">{{ $propertyRequest->status_label }}</span></strong></div>
                <div class="request-information-row"><span>Completion Date &amp; Time</span><strong>{{ $propertyRequest->completed_at?->format('M d, Y h:i A') ?? 'Not completed' }}</strong></div>
            </div>
        </div>
    </section>

    <section class="panel workflow-card">
        <div class="workflow-card-head"><span class="workflow-title-icon">≡</span><h2>Details of Request</h2></div>
        <div class="request-description-box">{{ $propertyRequest->description }}</div>
    </section>

    <section class="panel workflow-card">
        <div class="workflow-card-head"><span class="workflow-title-icon">↗</span><h2>Attached Files &amp; Documents</h2><span class="workflow-count">{{ $propertyRequest->requestFiles->count() }}</span></div>
        <div class="workflow-file-gallery">
            @include('requests.partials.files', ['files' => $propertyRequest->requestFiles, 'gallery' => true, 'allowRemove' => !$viewer->isDialA(), 'emptyMessage' => 'No files attached to this request.'])
        </div>
    </section>

    @include('requests.partials.previous-pm-details', ['propertyRequest' => $propertyRequest])

    @if((!$viewer->isDialA() && !$viewer->isDealer()) || $propertyRequest->isInHouse())
        @include('requests.partials.assignment-panel')
    @endif

    <section class="panel workflow-card activity-overview-card">
        <div class="workflow-card-head"><span class="workflow-title-icon">◷</span><h2>Activity Progress</h2><span class="workflow-help-inline">Workbook workflow</span></div>
        <div class="activity-overview-body">
            @include('requests.partials.activity-progress', ['requestItem' => $propertyRequest])
        </div>
    </section>

    

    @if($propertyRequest->isAwaitingPmReview())
        {{-- Workflow controls remain unavailable until PM review is complete. --}}
    @elseif($propertyRequest->isInHouse())
        @if($viewer->isManager() && $isFullyCompleted)
            <div><a class="button button-primary" style="color: #ffffff !important;" href="{{ route('reports.print', ['search' => $propertyRequest->reference_no]) }}" target="_blank" rel="noopener">View Report (PDF)</a></div>
        @endif
    @elseif($viewer->isManager())
        <p class="workflow-help" style="margin-bottom: 16px;">PM Manager Workflow Controls</p>
            <section class="panel workflow-card" id="step-inspection">
                <div class="workflow-card-head"><span class="workflow-title-icon">✓</span><h2>Inspection Details</h2>@include('requests.partials.activity-age-badge', ['age' => $propertyRequest->getActivityAge('inspection'), 'hideNormal' => true, 'hideCompleted' => true])</div>
                <div class="workflow-card-body">
                    <div class="inspection-readonly-grid">
                        <div class="workflow-readonly"><span>Status</span><strong>{{ $inspectionStageStatus }}</strong></div>
                        @if($dialAName)
                            <div class="workflow-readonly"><span>Assigned Dial-A</span><strong>{{ $dialAName }}</strong></div>
                        @endif
                        <div class="workflow-readonly"><span>Start Date</span><strong>{{ $propertyRequest->inspection_date?->format('F d, Y') ?? '—' }}{{ $propertyRequest->inspection_start_time_label ? ' at ' . $propertyRequest->inspection_start_time_label : '' }}</strong></div>
                        <div class="workflow-readonly"><span>End Date</span><strong>{{ $propertyRequest->inspection_end_date?->format('F d, Y') ?? $propertyRequest->inspection_date?->format('F d, Y') ?? ($inspectionDone ? 'Not recorded' : ($inspectionDateSet ? 'On-going' : 'Not started')) }}{{ $propertyRequest->inspection_end_time_label ? ' at ' . $propertyRequest->inspection_end_time_label : '' }}</strong></div>
                        <div class="workflow-readonly"><span>Representatives</span><strong>{{ $representativesList->implode(', ') ?: '—' }}</strong></div>
                    </div>
                    <div class="workflow-file-gallery compact-file-gallery">
                        @include('requests.partials.files', ['files' => $propertyRequest->inspectionFiles, 'gallery' => true, 'allowRemove' => !$viewer->isDialA(), 'emptyMessage' => 'No Inspection attachments have been uploaded yet.'])
                    </div>
                    @include('requests.partials.activity-remarks', ['remarks' => $propertyRequest->inspection_remarks])
                    @if($canUndoInspection)
                        @include('requests.partials.undo-workflow-step', [
                            'stage' => 'inspection',
                            'label' => 'Inspection',
                            'cascadeMessage' => 'This will reopen the Inspection stage.',
                        ])
                    @elseif($canUndoInspectionSchedule)
                        @include('requests.partials.undo-workflow-step', [
                            'stage' => 'inspection-schedule',
                            'label' => 'Inspection Schedule',
                            'cascadeMessage' => 'This will reset the inspection date and representatives back to pending.',
                        ])
                    @endif
                </div>
            </section>
            <section class="panel workflow-card" id="step-work-order">
                <div class="workflow-card-head"><span class="workflow-title-icon">▤</span><h2>Work Order &amp; Service Report</h2>@include('requests.partials.activity-age-badge', ['age' => $propertyRequest->getActivityAge('work-order'), 'hideNormal' => true, 'hideCompleted' => true])</div>
                <p class="workflow-help" style="margin-bottom: 12px;">Only Dial-A is responsible for uploading Work Order and Service Report attachments.</p>
                <div class="manager-document-group"><strong>Work Order Attachments</strong>
                    <div class="workflow-detail-summary">
                        <div><span>Status</span><strong>{{ $workOrderStageStatus }}</strong></div>
                        @if($dialAName)
                            <div><span>Assigned Dial-A</span><strong>{{ $dialAName }}</strong></div>
                        @endif
                            <div><span>Start Date</span><strong>{{ $propertyRequest->work_order_start_date?->format('F d, Y') ?? 'Not recorded' }}{{ $propertyRequest->work_order_start_time_label ? ' at ' . $propertyRequest->work_order_start_time_label : '' }}</strong></div>
                            <div><span>End Date</span><strong>{{ $propertyRequest->work_order_end_date?->format('F d, Y') ?? ($workOrderDone ? 'Not recorded' : ($workOrderStarted ? 'On-going' : 'Not started')) }}{{ $propertyRequest->work_order_end_time_label ? ' at ' . $propertyRequest->work_order_end_time_label : '' }}</strong></div>
                            <div><span>Representatives</span><strong>{{ $workOrderRepresentativesList->implode(', ') ?: 'None recorded' }}</strong></div>
                        </div>
                    <div class="workflow-file-gallery compact-file-gallery">
                        @include('requests.partials.files', ['files' => $propertyRequest->workOrderFiles, 'gallery' => true, 'allowRemove' => !$viewer->isDialA(), 'emptyMessage' => 'No Work Order attachments have been uploaded yet.'])
                    </div>
                    @include('requests.partials.activity-remarks', ['remarks' => $propertyRequest->work_order_remarks])
                    @if($viewer->isPmManager())
                        @if($canUndoWorkOrder)
                            @include('requests.partials.undo-workflow-step', [
                                'stage' => 'work-order',
                                'label' => 'Work Order',
                                'cascadeMessage' => 'This will reopen the Work Order stage.',
                            ])
                        @elseif($canUndoWorkOrderSchedule)
                            @include('requests.partials.undo-workflow-step', [
                                'stage' => 'work-order-schedule',
                                'label' => 'Work Order Schedule',
                                'cascadeMessage' => 'This will reset the work order start date and representatives.',
                            ])
                        @endif
                    @endif
                </div>
                <div class="manager-document-group" id="step-service-report"><strong>Service Report</strong>
                    <div class="workflow-detail-summary">
                        <div><span>Status</span><strong>{{ $serviceReportStageStatus }}</strong></div>
                        @if($propertyRequest->service_report_date)
                            <div><span>Started</span><strong>{{ $propertyRequest->service_report_date->format('F d, Y') }}</strong></div>
                        @endif
                        @if($dialAName)
                            <div><span>Assigned Dial-A</span><strong>{{ $dialAName }}</strong></div>
                        @endif
                    </div>
                    <div class="workflow-file-gallery compact-file-gallery">
                        @include('requests.partials.files', ['files' => $propertyRequest->serviceReportFiles, 'gallery' => true, 'allowRemove' => !$viewer->isDialA(), 'emptyMessage' => 'No Service Report attachments have been uploaded yet.'])
                    </div>
                    @include('requests.partials.activity-remarks', ['remarks' => $propertyRequest->service_report_remarks])
                    @if($viewer->isPmManager() && $canUndoServiceReport)
                        @include('requests.partials.undo-workflow-step', [
                            'stage' => 'service-report',
                            'label' => 'Service Report',
                            'cascadeMessage' => 'This will reopen the Service Report stage.',
                        ])
                    @endif
                </div>
            </section>
        @if($isFullyCompleted && $viewer->isPmManager())
            <section class="panel workflow-card" id="step-completion">
                <div class="workflow-card-head"><span class="workflow-title-icon">&#10003;</span><h2>Request Completion</h2></div>
                <div class="workflow-card-body">
                    <div class="stage-success-message" style="margin-bottom: 0;">The request was officially completed on {{ $propertyRequest->completed_at?->format('M d, Y h:i A') ?? 'the recorded completion date' }}.</div>
                    @include('requests.partials.undo-workflow-step', [
                        'stage' => 'completion',
                        'label' => 'Completion',
                        'cascadeMessage' => 'This will reopen the final confirmation step.',
                    ])
                </div>
            </section>
        @endif

        @if($propertyRequest->status === 'completed')
            <div style="margin-top: 16px;" id="step-completion-download">
                <a class="button button-primary" style="color: #ffffff !important;" href="{{ route('reports.print', ['search' => $propertyRequest->reference_no]) }}" target="_blank" rel="noopener">View Report (PDF)</a>
            </div>
        @endif
    @elseif($viewer->isDialA() || $viewer->isDialLead() || $viewer->isHandyman())
        @php
            $statusMsg = (string) session('status', '');
            $noticeStage = match (true) {
                str_starts_with($statusMsg, 'Inspection marked as completed') => 'work-order',
                str_starts_with($statusMsg, 'Inspection') => 'inspection',
                str_starts_with($statusMsg, 'Work Order') => 'work-order',
                str_starts_with($statusMsg, 'Service Report') => 'service-report',
                str_contains($statusMsg, 'marked as Completed') => 'completed',
                !$inspectionDone => 'inspection',
                !$workOrderDone => 'work-order',
                !$serviceReportDone => 'service-report',
                default => 'completed',
            };
        @endphp

        {{-- Stage 1: Inspection (Dial-A) --}}
        @if(session('status') && $noticeStage === 'inspection')
            <div class="alert alert-success workflow-stage-alert">{{ session('status') }}</div>
        @endif
        <section id="inspection" class="panel workflow-stage-card">
            <div class="workflow-stage-head">
                <span class="stage-number {{ $inspectionDone ? 'number-complete' : '' }}">{{ $inspectionDone ? '✓' : '1' }}</span>
                <div>
                    <h2>Inspection</h2>
                </div>
                <span class="stage-status {{ $inspectionDone ? 'stage-complete' : ($inspectionDateSet ? 'stage-active' : ($viewer->isDialA() ? 'stage-active' : 'stage-waiting')) }}" data-inspection-stage-status>{{ $inspectionDone ? 'Completed' : ($inspectionDateSet ? 'On-going' : ($viewer->isDialA() ? 'Ready for Inspection' : 'Awaiting Dial-A')) }}</span>
                @include('requests.partials.activity-age-badge', ['age' => $propertyRequest->getActivityAge('inspection'), 'hideNormal' => true, 'hideCompleted' => true])
            </div>
            <div class="workflow-stage-body">
                <div class="workflow-file-gallery compact-file-gallery">
                    @include('requests.partials.files', ['files' => $propertyRequest->inspectionFiles, 'gallery' => true, 'allowRemove' => !$viewer->isDialA(), 'emptyMessage' => 'No Inspection attachments have been uploaded yet.'])
                </div>
                @if($inspectionDone)
                    <div class="inspection-summary-grid">
                        <div><span>Start Date</span><strong>{{ $propertyRequest->inspection_date?->format('F d, Y') ?? 'Not recorded' }}{{ $propertyRequest->inspection_start_time_label ? ' at ' . $propertyRequest->inspection_start_time_label : '' }}</strong></div>
                        <div><span>End Date</span><strong>{{ $propertyRequest->inspection_end_date?->format('F d, Y') ?? $propertyRequest->inspection_date?->format('F d, Y') ?? ($inspectionDone ? 'Not recorded' : ($inspectionDateSet ? 'On-going' : 'Not started')) }}{{ $propertyRequest->inspection_end_time_label ? ' at ' . $propertyRequest->inspection_end_time_label : '' }}</strong></div>
                        <div><span>Representatives</span><strong>{{ $representativesList->implode(', ') ?: 'None recorded' }}</strong></div>
                    </div>
                    @include('requests.partials.activity-remarks', ['remarks' => $propertyRequest->inspection_remarks])
                @elseif($viewer->isDialA())
                    @if(!$inspectionDateSet)
                        <form class="inspection-conduct-form" method="POST" action="{{ route('requests.inspection.date', $propertyRequest) }}" data-stage-start-form="inspection" enctype="multipart/form-data">
                            @csrf @method('PATCH')
                            <input type="hidden" name="inspection_schedule_form" value="1">
                            <div class="workflow-upload-form stage-timing-details" style="margin-bottom: 16px;">
                                <div class="form-field inspection-upload-field" style="grid-column: 1 / -1;">
                                    <label for="inspection_request_form_files">Upload Inspection Request @if($propertyRequest->inspectionFiles->isEmpty())<em>*</em>@endif</label>
                                    <div class="file-drop">
                                        <input id="inspection_request_form_files" name="inspection_request_form_files[]" type="file" accept=".jpg,.jpeg,.png,.webp,image/*,.pdf,application/pdf,.doc,.docx,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,.xls,.xlsx,.csv,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" multiple @required($propertyRequest->inspectionFiles->isEmpty()) data-file-input data-max-files="5" data-max-total-mb="10" data-request-form-file>
                                        @if($propertyRequest->inspectionFiles->isNotEmpty())<small>Retained attachments will be used. Uploading additional files is optional.</small>@endif
                                    </div>
                                    <small>Supported formats: Images (JPG, PNG, WEBP), PDF, Word (.doc, .docx), Excel (.xls, .xlsx, .csv). Up to 5 files, max 10 MB total.</small>
                                </div>
                            </div>
                            @include('requests.partials.stage-timing-progress', [
                                'stage' => 'inspection',
                                'ariaLabel' => 'Set inspection start date',
                                'propertyRequest' => $propertyRequest,
                            ])
                            <div class="inspection-form-grid stage-timing-details">
                                @include('requests.partials.representative-fields', [
                                    'label' => 'Inspection Representatives',
                                    'inputName' => 'inspection_representatives',
                                    'inputId' => 'inspection_representative',
                                    'values' => $inspectionRepresentativeInputs,
                                    'max' => 3,
                                ])
                            </div>
                            <div class="workflow-form-footer">
                                <button class="button button-primary" type="submit" data-set-schedule-button @disabled($propertyRequest->inspectionFiles->isEmpty())>Confirm Inspection Schedule </button>
                            </div>
                        </form>
                    @else
                        <div class="inspection-template-box">
                            <div>
                                <strong>Inspection Request Template</strong>
                                <p>Download the official Inspection Request Template, or upload inspection photos, documents, or your completed workbook below.</p>
                            </div>
                            <a class="button button-light" href="{{ route('requests.inspection.template') }}">Download Template</a>
                        </div>

                        <form id="inspection-complete-form" class="inspection-conduct-form" method="POST" action="{{ route('requests.inspection.complete', $propertyRequest) }}" enctype="multipart/form-data">
                            @csrf @method('PATCH')
                            @include('requests.partials.stage-timing-progress', [
                                'stage' => 'inspection',
                                'ariaLabel' => 'Inspection timing progress',
                                'propertyRequest' => $propertyRequest,
                                'dateLocked' => true,
                            ])
                            @foreach($inspectionRepresentativeInputs as $representative)
                                <input type="hidden" name="inspection_representatives[]" value="{{ $representative }}">
                            @endforeach
                            <input type="hidden" name="it_admin_password" value="" data-it-admin-password-field>
                            <div class="workflow-upload-form stage-timing-details">
                                <div class="form-field inspection-upload-field">
                                    <label for="inspection_files">Upload File{!! $propertyRequest->inspectionFiles->isEmpty() ? '<em>*</em>' : '' !!}</label>
                                    <div class="file-drop">
                                        <input id="inspection_files" name="inspection_files[]" type="file" accept=".jpg,.jpeg,.png,.webp,image/*,.pdf,application/pdf,.doc,.docx,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,.xls,.xlsx,.csv,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" multiple @required($propertyRequest->inspectionFiles->isEmpty()) data-file-input data-max-files="5" data-max-total-mb="10">
                                        @if($propertyRequest->inspectionFiles->isNotEmpty())<small>Retained attachments will be used. Uploading additional files is optional.</small>@endif
                                    </div>
                                    <small>Supported formats: Images (JPG, PNG, WEBP), PDF, Word (.doc, .docx), Excel (.xls, .xlsx, .csv). Up to 5 files, max 10 MB total.</small>
                                </div>
                                <div class="form-field">
                                    <label for="inspection_remarks">Remarks<em>*</em></label>
                                    <textarea id="inspection_remarks" name="remarks" rows="3" maxlength="1000" required placeholder="Enter remarks for the inspection completion...">{{ old('remarks', $propertyRequest->inspection_remarks) }}</textarea>
                                </div>
                            </div>
                            <div class="workflow-form-footer">
                                <button class="button button-primary" type="submit" data-timing-submit>Inspection Completed</button>
                            </div>
                        </form>
                    @endif
                @else
                    @if($inspectionDateSet)
                        <div class="locked-stage-message" style="color: #155bc0; background: #e5efff;">Inspection was started on {{ $propertyRequest->inspection_date?->format('F d, Y') }}. On-going by Dial-A.</div>
                    @else
                        <div class="locked-stage-message">🔒 The inspection must be conducted and completed by Dial-A before Work Orders can begin.</div>
                    @endif
                @endif
            </div>
        </section>

        {{-- Stage 2: Work Order (Dial-A) --}}
        @if(session('status') && $noticeStage === 'work-order' && !$workOrderDone)
            <div class="alert alert-success workflow-stage-alert">{{ session('status') }}</div>
        @endif
        @if($workOrderDone)
            <div class="stage-success-message workflow-stage-banner">Work Order completed by Dial-A. The Service Report section is now available.</div>
        @endif
        <section id="work-order" class="panel workflow-stage-card {{ !$inspectionDone ? 'stage-locked-card' : '' }}">
            <div class="workflow-stage-head">
                <span class="stage-number {{ $workOrderDone ? 'number-complete' : '' }}">{{ $workOrderDone ? '✓' : '2' }}</span>
                <div>
                    <h2>Work Order</h2>
                </div>
                <span class="stage-status {{ $workOrderDone ? 'stage-complete' : ($workOrderStarted ? 'stage-active' : ($inspectionDone && $viewer->isDialA() ? 'stage-active' : 'stage-waiting')) }}" data-work-order-stage-status>{{ $workOrderDone ? 'Completed' : ($workOrderStarted ? 'On-going' : ($inspectionDone ? ($viewer->isDialA() ? 'Ready for Work Order' : 'Awaiting Dial-A') : 'Not Started')) }}</span>
                @include('requests.partials.activity-age-badge', ['age' => $propertyRequest->getActivityAge('work-order'), 'hideNormal' => true, 'hideCompleted' => true])
            </div>
            <div class="workflow-stage-body">
                <div class="workflow-file-gallery compact-file-gallery">
                    @include('requests.partials.files', ['files' => $propertyRequest->workOrderFiles, 'gallery' => true, 'allowRemove' => !$viewer->isDialA(), 'emptyMessage' => 'No Work Order attachments have been uploaded yet.'])
                </div>
                @if($workOrderDone)
                    <div class="inspection-summary-grid">
                        <div><span>Start Date</span><strong>{{ $propertyRequest->work_order_start_date?->format('F d, Y') ?? 'Not recorded' }}{{ $propertyRequest->work_order_start_time_label ? ' at ' . $propertyRequest->work_order_start_time_label : '' }}</strong></div>
                        <div><span>End Date</span><strong>{{ $propertyRequest->work_order_end_date?->format('F d, Y') ?? 'Not recorded' }}{{ $propertyRequest->work_order_end_time_label ? ' at ' . $propertyRequest->work_order_end_time_label : '' }}</strong></div>
                        <div><span>Representatives</span><strong>{{ $workOrderRepresentativesList->implode(', ') ?: 'None recorded' }}</strong></div>
                    </div>
                    @include('requests.partials.activity-remarks', ['remarks' => $propertyRequest->work_order_remarks])
                @elseif($inspectionDone)
                    @if($viewer->isDialA())
                        @if(!$workOrderStarted)
                            <form class="workflow-details-form" method="POST" action="{{ route('requests.work-order.date', $propertyRequest) }}" data-stage-start-form="work_order" enctype="multipart/form-data">
                                @csrf @method('PATCH')
                                <input type="hidden" name="work_order_schedule_form" value="1">
                                <div class="workflow-upload-form stage-timing-details" style="margin-bottom: 16px;">
                                    <div class="form-field inspection-upload-field" style="grid-column: 1 / -1;">
                                        <label for="work_order_request_form_files">Upload Work Order Permit @if($propertyRequest->workOrderFiles->isEmpty())<em>*</em>@endif</label>
                                        <div class="file-drop">
                                            <input id="work_order_request_form_files" name="work_order_request_form_files[]" type="file" accept=".jpg,.jpeg,.png,.webp,image/*,.pdf,application/pdf,.doc,.docx,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,.xls,.xlsx,.csv,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" multiple @required($propertyRequest->workOrderFiles->isEmpty()) data-file-input data-max-files="5" data-max-total-mb="10" data-request-form-file>
                                        @if($propertyRequest->workOrderFiles->isNotEmpty())<small>Retained attachments will be used. Uploading additional files is optional.</small>@endif
                                        </div>
                                        <small>Supported formats: Images (JPG, PNG, WEBP), PDF, Word (.doc, .docx), Excel (.xls, .xlsx, .csv). Up to 5 files, max 10 MB total.</small>
                                    </div>
                                </div>
                                @include('requests.partials.stage-timing-progress', [
                                    'stage' => 'work_order',
                                    'ariaLabel' => 'Set Work Order start date',
                                    'propertyRequest' => $propertyRequest,
                                ])
                                <div class="workflow-details-grid stage-timing-details">
                                    @include('requests.partials.representative-fields', [
                                        'label' => 'Work Order Representatives',
                                        'inputName' => 'work_order_representatives',
                                        'inputId' => 'work_order_representative',
                                        'values' => $workOrderRepresentativeInputs,
                                        'max' => 10,
                                    ])
                                </div>
                                <div class="workflow-form-footer">
                                    <button class="button button-primary" type="submit" data-set-schedule-button @disabled($propertyRequest->workOrderFiles->isEmpty())>Confirm Work Schedule</button>
                                </div>
                            </form>
                        @else
                            <form class="workflow-details-form" method="POST" action="{{ route('requests.work-order.complete', $propertyRequest) }}" enctype="multipart/form-data" data-work-order-completion-form>
                                @csrf
                                @include('requests.partials.stage-timing-progress', [
                                    'stage' => 'work_order',
                                    'ariaLabel' => 'Work Order date progress',
                                    'propertyRequest' => $propertyRequest,
                                    'dateLocked' => true,
                                ])
                                @foreach($workOrderRepresentativeInputs as $representative)
                                    <input type="hidden" name="work_order_representatives[]" value="{{ $representative }}">
                                @endforeach
                                <input type="hidden" name="it_admin_password" value="" data-it-admin-password-field>
                                <div class="workflow-upload-form stage-timing-details">
                                    <div class="form-field inspection-upload-field">
                                        <label for="work_order_files">Upload File{!! $propertyRequest->workOrderFiles->isEmpty() ? '<em>*</em>' : '' !!}</label>
                                        <div class="file-drop">
                                            <input id="work_order_files" name="work_order_files[]" type="file" accept=".jpg,.jpeg,.png,.webp,image/*,.pdf,application/pdf,.doc,.docx,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,.xls,.xlsx,.csv,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" multiple @required($propertyRequest->workOrderFiles->isEmpty()) data-file-input data-max-files="5" data-max-total-mb="10">
                                        @if($propertyRequest->workOrderFiles->isNotEmpty())<small>Retained attachments will be used. Uploading additional files is optional.</small>@endif
                                        </div>
                                        <small>Supported formats: Images (JPG, PNG, WEBP), PDF, Word (.doc, .docx), Excel (.xls, .xlsx, .csv). Up to 5 files, max 10 MB total.</small>
                                    </div>
                                    <div class="form-field">
                                        <label for="work_order_remarks">Remarks<em>*</em></label>
                                        <textarea id="work_order_remarks" name="remarks" rows="3" maxlength="1000" required placeholder="Enter remarks for the work order completion...">{{ old('remarks', $propertyRequest->work_order_remarks) }}</textarea>
                                    </div>
                                </div>
                                <div class="workflow-form-footer">
                                    <button class="button button-primary" type="submit" data-timing-submit>Work Completed</button>
                                </div>
                            </form>
                        @endif
                    @else
                        <div class="locked-stage-message">Complete the inspection to unlock this stage.</div>
                    @endif
                @else
                    <div class="locked-stage-message">Complete the inspection to unlock this stage.</div>
                @endif
            </div>
        </section>

        {{-- Stage 3: Service Report (Dial-A) --}}
        @if(session('status') && $noticeStage === 'service-report' && !$serviceReportDone)
            <div class="alert alert-success workflow-stage-alert">{{ session('status') }}</div>
        @endif
        @if($isFullyCompleted)
            <div class="stage-success-message workflow-stage-banner">Service Report completed and request closed by Dial-A.</div>
        @elseif($hasServiceReportFiles && !$viewer->isDialA())
            <div class="stage-success-message workflow-stage-banner">Service Report attachments have been uploaded. Awaiting Dial-A to complete the Service Report.</div>
        @endif
        <section id="service-report" class="panel workflow-stage-card {{ !$workOrderDone ? 'stage-locked-card' : '' }}">
            <div class="workflow-stage-head">
                <span class="stage-number {{ $isFullyCompleted ? 'number-complete' : (($serviceReportDone || $hasServiceReportFiles) ? 'number-active' : '') }}">{{ $isFullyCompleted ? '✓' : '3' }}</span>
                <div>
                    <h2>Service Report</h2>  
                </div>
                <span class="stage-status {{ $isFullyCompleted ? 'stage-complete' : (($workOrderDone && ($propertyRequest->status === 'on_going' || $propertyRequest->status === 'in_progress' || !empty($propertyRequest->service_report_date) || $hasServiceReportFiles)) ? 'stage-active' : ($workOrderDone ? ($viewer->isDialA() ? 'stage-active' : 'stage-waiting') : 'stage-waiting')) }}">{{ $isFullyCompleted ? 'Completed' : (($workOrderDone && ($propertyRequest->status === 'on_going' || $propertyRequest->status === 'in_progress' || !empty($propertyRequest->service_report_date) || $hasServiceReportFiles)) ? 'On-going' : ($workOrderDone ? ($viewer->isDialA() ? 'Ready for Service Report' : 'Awaiting Dial-A') : 'Not Started')) }}</span>
                @include('requests.partials.activity-age-badge', ['age' => $propertyRequest->getActivityAge('service_report'), 'hideNormal' => true, 'hideCompleted' => true])
            </div>
            <div class="workflow-stage-body">
                <div class="workflow-file-gallery compact-file-gallery">
                    @include('requests.partials.files', ['files' => $propertyRequest->serviceReportFiles, 'gallery' => true, 'allowRemove' => !$viewer->isDialA(), 'emptyMessage' => 'No Service Report attachments have been uploaded yet.'])
                </div>
                @if($isFullyCompleted)
                    <div class="inspection-summary-grid">
                        <div><span>Completion Date</span><strong>{{ ($propertyRequest->service_report_completed_at ?? $propertyRequest->completed_at)?->format('F d, Y \a\t h:i A') ?? 'Completed' }}</strong></div>
                        <div><span>Attachments</span><strong>{{ $propertyRequest->serviceReportFiles->count() }} file(s)</strong></div>
                    </div>
                    @include('requests.partials.activity-remarks', ['remarks' => $propertyRequest->service_report_remarks])
                @elseif($workOrderDone)
                    @if($viewer->isDialA())
                        @if($hasServiceReportFiles)
                            @include('requests.partials.activity-remarks', ['remarks' => $propertyRequest->service_report_remarks])


                            <form class="inspection-conduct-form" method="POST" action="{{ route('requests.service-report.complete', $propertyRequest) }}" onsubmit="return confirmCompleteServiceReport(event);">
                                @csrf
                                @if(!$propertyRequest->service_report_remarks)
                                    <div class="workflow-upload-form stage-timing-details" style="margin-bottom: 14px;">
                                        <div class="form-field">
                                            <label for="finish_service_report_remarks">Remarks (optional)</label>
                                            <textarea id="finish_service_report_remarks" name="remarks" rows="2" maxlength="1000" placeholder="Optional remarks before completing the service report...">{{ old('remarks') }}</textarea>
                                        </div>
                                    </div>
                                @endif
                                <div class="workflow-form-footer">
                                    <button class="button button-primary" type="submit">Service Report Completed</button>
                                </div>
                            </form>
                        @else
                            <form class="inspection-conduct-form" method="POST" action="{{ route('requests.service-report.complete', $propertyRequest) }}" enctype="multipart/form-data" onsubmit="return confirmCompleteServiceReport(event);">
                                @csrf
                                <div class="workflow-upload-form stage-timing-details">
                                    <div class="form-field inspection-upload-field">
                                        <label for="service_report_files">Upload Service Report<em>*</em></label>
                                        <div class="file-drop">
                                            <input id="service_report_files" name="service_report_files[]" type="file" accept=".jpg,.jpeg,.png,.webp,image/*,.pdf,application/pdf,.doc,.docx,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,.xls,.xlsx,.csv,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" multiple required data-file-input data-max-files="5" data-max-total-mb="10">
                                        </div>
                                        <small>Supported formats: Images (JPG, PNG, WEBP), PDF, Word (.doc, .docx), Excel (.xls, .xlsx, .csv). Up to 5 files, max 10 MB total.</small>
                                    </div>
                                    <div class="form-field">
                                        <label for="service_report_remarks">Remarks (optional)</label>
                                        <textarea id="service_report_remarks" name="remarks" rows="3" maxlength="1000" placeholder="Optional remarks for the service report...">{{ old('remarks', $propertyRequest->service_report_remarks) }}</textarea>
                                    </div>
                                </div>
                                <div class="workflow-form-footer">
                                    <button class="button button-primary" type="submit">Service Report Completed</button>
                                </div>
                            </form>
                        @endif
                    @else
                        @if($hasServiceReportFiles)
                            @include('requests.partials.activity-remarks', ['remarks' => $propertyRequest->service_report_remarks])
                        @else
                            <div class="locked-stage-message">Complete the work order to unlock this stage.</div>
                        @endif
                    @endif
                @else
                    <div class="locked-stage-message">Complete the work order to unlock this stage.</div>
                @endif
            </div>
        </section>

        {{-- Stage 4: Request Completed --}}
        @if(session('status') && $noticeStage === 'completed')
            <div class="alert alert-success workflow-stage-alert">{{ session('status') }}</div>
        @endif
        @if($isFullyCompleted)
            <div class="stage-success-message workflow-stage-banner">The request was officially completed on {{ $propertyRequest->completed_at?->format('M d, Y h:i A') ?? 'the recorded completion date' }}.</div>
        @endif
        <section id="request-completed" class="panel workflow-stage-card {{ !$isFullyCompleted ? 'stage-locked-card' : '' }}">
            <div class="workflow-stage-head">
                <span class="stage-number {{ $isFullyCompleted ? 'number-complete' : 'number-muted' }}">{{ $isFullyCompleted ? '✓' : '4' }}</span>
                <div>
                    <h2>Request Completed</h2>
                </div>
                <span class="stage-status {{ $isFullyCompleted ? 'stage-complete' : 'stage-waiting' }}">{{ $isFullyCompleted ? 'Completed' : 'Not Started' }}</span>
            </div>
            @if($isFullyCompleted)
                <div class="workflow-stage-body">
                    <div class="inspection-summary-grid">
                        <div><span>Completion Date</span><strong>{{ $propertyRequest->completed_at?->format('F d, Y \a\t h:i A') ?? 'Completed' }}</strong></div>
                        <div><span>Assigned Dial-A</span><strong>{{ $propertyRequest->assignedSupport?->name ?? 'Dial-A' }}</strong></div>
                        <div><span>Status</span><strong><span class="badge status-completed">Completed</span></strong></div>
                    </div>
                </div>
            @endif
        </section>

    @elseif($viewer->isDealer())
        @include('requests.partials.dealer-completed-workflow', [
            'propertyRequest' => $propertyRequest,
            'representativesList' => $representativesList,
            'workOrderRepresentativesList' => $workOrderRepresentativesList,
            'dialAName' => $dialAName,
        ])
    @elseif($viewer->isAdmin())
        <p class="workflow-help" style="margin-bottom: 16px;">Administrator workflow controls</p>
        @if($inspectionDone)
            <section class="panel workflow-card">
                <div class="workflow-card-head"><span class="workflow-title-icon">✓</span><h2>Inspection Details</h2></div>
                <div class="workflow-card-body">
                    <div class="inspection-readonly-grid">
                        <div class="workflow-readonly"><span>Start Date</span><strong>{{ $propertyRequest->inspection_date?->format('F d, Y') ?? '—' }}{{ $propertyRequest->inspection_start_time_label ? ' at ' . $propertyRequest->inspection_start_time_label : '' }}</strong></div>
                        <div class="workflow-readonly"><span>End Date</span><strong>{{ $propertyRequest->inspection_end_date?->format('F d, Y') ?? $propertyRequest->inspection_date?->format('F d, Y') ?? ($inspectionDone ? 'Not recorded' : ($inspectionDateSet ? 'On-going' : 'Not started')) }}{{ $propertyRequest->inspection_end_time_label ? ' at ' . $propertyRequest->inspection_end_time_label : '' }}</strong></div>
                        <div class="workflow-readonly"><span>Representatives</span><strong>{{ $representativesList->implode(', ') ?: '—' }}</strong></div>
                    </div>
                    <div class="workflow-file-gallery compact-file-gallery">
                        @include('requests.partials.files', ['files' => $propertyRequest->inspectionFiles, 'gallery' => true, 'allowRemove' => !$viewer->isDialA(), 'emptyMessage' => 'No completed Inspection Request Template is available.'])
                    </div>
                    @include('requests.partials.activity-remarks', ['remarks' => $propertyRequest->inspection_remarks])
                    @include('requests.partials.undo-workflow-step', [
                        'stage' => 'inspection',
                        'label' => 'Inspection',
                        'cascadeMessage' => 'This will also reopen Work Order, Service Report, and Request Completion.',
                    ])
                </div>
            </section>
        @elseif($inspectionDateSet)
            <section class="panel workflow-card">
                <div class="workflow-card-head"><span class="workflow-title-icon">✓</span><h2>Inspection Details</h2></div>
                <div class="workflow-card-body">
                    <div class="inspection-readonly-grid">
                        <div class="workflow-readonly"><span>Start Date</span><strong>{{ $propertyRequest->inspection_date?->format('F d, Y') ?? '—' }}{{ $propertyRequest->inspection_start_time_label ? ' at ' . $propertyRequest->inspection_start_time_label : '' }}</strong></div>
                        <div class="workflow-readonly"><span>Representatives</span><strong>{{ $representativesList->implode(', ') ?: '—' }}</strong></div>
                        <div class="workflow-readonly"><span>Status</span><strong>Scheduled / Awaiting Dial-A Inspection</strong></div>
                    </div>
                    @include('requests.partials.undo-workflow-step', [
                        'stage' => 'inspection-schedule',
                        'label' => 'Inspection Schedule',
                        'cascadeMessage' => 'This will reset the inspection date and representatives back to pending.',
                    ])
                </div>
            </section>
        @endif
        @if($workOrderStarted || $workOrderDone || $serviceReportDone || $propertyRequest->workOrderFiles->isNotEmpty() || $propertyRequest->serviceReportFiles->isNotEmpty())
            <section class="panel workflow-card">
                <div class="workflow-card-head"><span class="workflow-title-icon">▤</span><h2>Work Order &amp; Service Report</h2></div>
                <div class="manager-document-group"><strong>Work Order Attachments</strong>
                    @if($workOrderDone)
                        <div class="workflow-detail-summary">
                            <div><span>Start Date</span><strong>{{ $propertyRequest->work_order_start_date?->format('F d, Y') ?? 'Not recorded' }}{{ $propertyRequest->work_order_start_time_label ? ' at ' . $propertyRequest->work_order_start_time_label : '' }}</strong></div>
                            <div><span>End Date</span><strong>{{ $propertyRequest->work_order_end_date?->format('F d, Y') ?? 'Not recorded' }}{{ $propertyRequest->work_order_end_time_label ? ' at ' . $propertyRequest->work_order_end_time_label : '' }}</strong></div>
                            <div><span>Representatives</span><strong>{{ $workOrderRepresentativesList->implode(', ') ?: 'None recorded' }}</strong></div>
                        </div>
                        <div class="workflow-file-gallery compact-file-gallery">
                            @include('requests.partials.files', ['files' => $propertyRequest->workOrderFiles, 'gallery' => true, 'allowRemove' => !$viewer->isDialA(), 'emptyMessage' => 'No Work Order attachments.'])
                        </div>
                        @include('requests.partials.activity-remarks', ['remarks' => $propertyRequest->work_order_remarks])
                        @include('requests.partials.undo-workflow-step', [
                            'stage' => 'work-order',
                            'label' => 'Work Order',
                            'cascadeMessage' => 'This will also reopen Service Report and Request Completion.',
                        ])
                    @elseif($workOrderStarted)
                        <div class="workflow-detail-summary">
                            <div><span>Start Date</span><strong>{{ $propertyRequest->work_order_start_date?->format('F d, Y') }}{{ $propertyRequest->work_order_start_time_label ? ' at ' . $propertyRequest->work_order_start_time_label : '' }}</strong></div>
                            <div><span>Representatives</span><strong>{{ $workOrderRepresentativesList->implode(', ') ?: 'None recorded' }}</strong></div>
                            <div><span>Status</span><strong>Scheduled / Awaiting Work Order Completion</strong></div>
                        </div>
                        @include('requests.partials.undo-workflow-step', [
                            'stage' => 'work-order-schedule',
                            'label' => 'Work Order Schedule',
                            'cascadeMessage' => 'This will reset the work order start date and representatives.',
                        ])
                    @endif
                </div>
                <div class="manager-document-group"><strong>Service Report Attachments</strong>
                    <div class="workflow-file-gallery compact-file-gallery">
                        @include('requests.partials.files', ['files' => $propertyRequest->serviceReportFiles, 'gallery' => true, 'allowRemove' => !$viewer->isDialA(), 'emptyMessage' => 'No Service Report attachments.'])
                    </div>
                    @include('requests.partials.activity-remarks', ['remarks' => $propertyRequest->service_report_remarks])
                    @if($serviceReportDone || $hasServiceReportFiles)
                        @include('requests.partials.undo-workflow-step', [
                            'stage' => 'service-report',
                            'label' => 'Service Report',
                            'cascadeMessage' => 'This will also reopen Request Completion.',
                        ])
                    @endif
                </div>
            </section>
        @endif
        @if($isFullyCompleted)
            <section class="panel workflow-card">
                <div class="workflow-card-head"><span class="workflow-title-icon">&#10003;</span><h2>Request Completion</h2></div>
                <div class="workflow-card-body">
                    <div class="stage-success-message" style="margin-bottom: 0;">The request was officially completed on {{ $propertyRequest->completed_at?->format('M d, Y h:i A') ?? 'the recorded completion date' }}.</div>
                    @include('requests.partials.undo-workflow-step', [
                        'stage' => 'completion',
                        'label' => 'Completion',
                        'cascadeMessage' => 'This will reopen the final confirmation step.',
                    ])
                </div>
            </section>
        @endif
    @endif

    @if($isFullyCompleted && ($viewer->isDialA() || $viewer->isDealer()))
        <div style="margin-top: 16px;">
            <a class="button button-primary" style="color: #ffffff !important;" href="{{ route('requests.print', ['search' => $propertyRequest->reference_no, 'status' => 'completed', 'month' => ($propertyRequest->request_date ?? $propertyRequest->created_at)->format('Y-m'), 'request_summary' => 1]) }}" target="_blank" rel="noopener">View Report (PDF)</a>
        </div>
    @endif
    @if($viewer->isAdmin())
        @include('requests.partials.delete-request')
    @endif
    @if($viewer->isAdmin() || $viewer->isPmManager())
        @include('requests.partials.admin-password-modal')
    @endif
    @if($viewer->isDialA() || $viewer->isAdmin())
        @include('requests.partials.timing-bypass-modal')
    @endif
</div>

@if($viewer->canEditRequestPriority())
    @include('requests.partials.edit-priority-modal')
@endif

@if($viewer->isDealer() && request('priority_notification'))
    @php
        $priorityNotice = $viewer->notifications()->find(request('priority_notification'));
    @endphp
    @if($priorityNotice && ($priorityNotice->data['kind'] ?? null) === 'priority_changed')
        @push('scripts')
        <script>
        document.addEventListener('DOMContentLoaded', function () {
            if (typeof window.openDealerPriorityNoticeModal === 'function') {
                window.openDealerPriorityNoticeModal({
                    referenceNo: @json($priorityNotice->data['reference_no'] ?? $propertyRequest->reference_no),
                    oldPriority: @json($priorityNotice->data['old_priority'] ?? 'regular'),
                    newPriority: @json($priorityNotice->data['new_priority'] ?? $propertyRequest->priority),
                    remarks: @json($priorityNotice->data['remarks'] ?? $propertyRequest->priority_remarks ?? ''),
                    url: @json(route('requests.show', $propertyRequest))
                });
            }
        });
        </script>
        @endpush
    @endif
@endif

@push('scripts')
<script>
function confirmCompleteServiceReport(e) {
    var confirmed = confirm("Are you sure you want to complete the Service Report and finish request {{ $propertyRequest->reference_no }}?\n\nConfirming will officially mark the request as Completed.");
    if (!confirmed) {
        e.preventDefault();
        return false;
    }
    return true;
}

function confirmFinishRequest(e) {
    return confirmCompleteServiceReport(e);
}

function updateMainStatusBadgeToOngoing() {
    var mainBadge = document.querySelector('.request-information-row .badge[class*="status-"]');
    if (mainBadge && !mainBadge.classList.contains('status-completed')) {
        mainBadge.className = 'badge status-on_going';
        mainBadge.textContent = 'On-going';
    }
}

document.querySelectorAll('[data-stage-start-form]').forEach(function (form) {
    var reqFileInput = form.querySelector('[data-request-form-file]');
    var setScheduleBtn = form.querySelector('[data-set-schedule-button]');

    if (reqFileInput && setScheduleBtn) {
        var updateBtnState = function () {
            var hasFile = !reqFileInput.required || (reqFileInput.files && reqFileInput.files.length > 0);
            setScheduleBtn.disabled = !hasFile;
            if (!hasFile) {
                setScheduleBtn.title = 'Upload Inspection/Work Order Request Form to set schedule';
            } else {
                setScheduleBtn.removeAttribute('title');
            }
        };
        reqFileInput.addEventListener('change', updateBtnState);
        updateBtnState();
    }

    form.addEventListener('submit', function (event) {
        if (reqFileInput && reqFileInput.required && (!reqFileInput.files || reqFileInput.files.length === 0)) {
            event.preventDefault();
            reqFileInput.focus();
            if (typeof reqFileInput.reportValidity === 'function') {
                reqFileInput.reportValidity();
            }
            return false;
        }

        var repInputs = form.querySelectorAll('[data-representative-row] input');
        var hasValidRep = false;
        repInputs.forEach(function (inp) {
            inp.value = inp.value.trim();
            if (inp.value.length > 0) {
                hasValidRep = true;
            }
        });
        if (repInputs.length > 0 && !hasValidRep) {
            event.preventDefault();
            repInputs[0].focus();
            if (typeof repInputs[0].reportValidity === 'function') {
                repInputs[0].reportValidity();
            }
            return false;
        }

        var deviceNow = new Date();
        var pad = function (value) { return String(value).padStart(2, '0'); };
        var minuteTime = pad(deviceNow.getHours()) + ':' + pad(deviceNow.getMinutes());
        var stage = form.getAttribute('data-stage-start-form');
        var timeInput = form.querySelector(stage === 'inspection'
            ? '[name="inspection_start_time"]'
            : '[name="work_order_start_time"]');

        if (timeInput) {
            timeInput.value = stage === 'inspection'
                ? minuteTime
                : minuteTime + ':' + pad(deviceNow.getSeconds());
        }
    });
});

// Timing bypass modal for Dial-A early completion
var timingBypassModal = document.getElementById('timingBypassModal');
var pendingTimingForm = null;

function applyCurrentTimestampsToForm(form) {
    if (!form) return;
    var pad = function (v) { return String(v).padStart(2, '0'); };
    var now = new Date();
    var currentDate = now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' + pad(now.getDate());
    var currentTimeShort = pad(now.getHours()) + ':' + pad(now.getMinutes());
    var currentTimeLong = currentTimeShort + ':' + pad(now.getSeconds());

    function ensureInput(name, value) {
        var input = form.querySelector('[name="' + name + '"]');
        if (!input) {
            input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            form.appendChild(input);
        }
        input.value = value;
    }

    if (form.matches('#inspection-complete-form') || form.querySelector('[name="inspection_date"]')) {
        ensureInput('inspection_end_date', currentDate);
        ensureInput('inspection_end_time', currentTimeShort);
    }

    if (form.matches('[data-work-order-completion-form]') || form.querySelector('[name="work_order_start_date"]')) {
        ensureInput('work_order_end_date', currentDate);
        ensureInput('work_order_end_time', currentTimeLong);
    }
}

function openTimingBypassModal(form, title, message) {
    if (!timingBypassModal) {
        if (confirm(message + '\n\nDo you want to continue with IT Administrator authorization?')) {
            var pwd = prompt("Please enter the password of the IT Administrator's account:");
            if (pwd) {
                var hiddenField = form.querySelector('[data-it-admin-password-field], [name="it_admin_password"]');
                if (!hiddenField) {
                    hiddenField = document.createElement('input');
                    hiddenField.type = 'hidden';
                    hiddenField.name = 'it_admin_password';
                    form.appendChild(hiddenField);
                }
                hiddenField.value = pwd;
                form.dataset.timingBypassed = 'true';
                applyCurrentTimestampsToForm(form);
                form.submit();
            }
        }
        return;
    }

    pendingTimingForm = form;
    var titleEl = document.getElementById('timingBypassTitle');
    var msgEl = document.getElementById('timingBypassMessage');
    var promptStep = document.getElementById('timingBypassStepPrompt');
    var passwordStep = document.getElementById('timingBypassStepPassword');
    var passwordInput = document.getElementById('timingBypassPasswordInput');
    var errorEl = document.getElementById('timingBypassError');

    if (titleEl) titleEl.textContent = title || 'Notice';
    if (msgEl) msgEl.textContent = message;
    if (promptStep) promptStep.style.display = 'block';
    if (passwordStep) passwordStep.style.display = 'none';
    if (passwordInput) passwordInput.value = '';
    if (errorEl) {
        errorEl.textContent = '';
        errorEl.style.display = 'none';
    }

    timingBypassModal.style.display = 'flex';
    var continueBtn = document.getElementById('timingBypassPromptContinue');
    if (continueBtn) continueBtn.focus();
}

function closeTimingBypassModal() {
    if (timingBypassModal) timingBypassModal.style.display = 'none';
    pendingTimingForm = null;
    var passwordInput = document.getElementById('timingBypassPasswordInput');
    if (passwordInput) passwordInput.value = '';
    var errorEl = document.getElementById('timingBypassError');
    if (errorEl) {
        errorEl.textContent = '';
        errorEl.style.display = 'none';
    }
    var pConfirm = document.getElementById('timingBypassPasswordConfirm');
    var pCancel = document.getElementById('timingBypassPasswordCancel');
    if (pConfirm) {
        pConfirm.disabled = false;
        pConfirm.classList.remove('is-submitting');
        pConfirm.textContent = 'Confirm';
    }
    if (pCancel) {
        pCancel.disabled = false;
        pCancel.style.pointerEvents = '';
        pCancel.style.opacity = '';
    }
}

(function () {
    var promptContinueBtn = document.getElementById('timingBypassPromptContinue');
    var promptCancelBtn = document.getElementById('timingBypassPromptCancel');
    var passwordCancelBtn = document.getElementById('timingBypassPasswordCancel');
    var passwordConfirmBtn = document.getElementById('timingBypassPasswordConfirm');
    var passwordInput = document.getElementById('timingBypassPasswordInput');
    var errorEl = document.getElementById('timingBypassError');

    if (promptCancelBtn) promptCancelBtn.addEventListener('click', closeTimingBypassModal);
    if (passwordCancelBtn) passwordCancelBtn.addEventListener('click', closeTimingBypassModal);

    if (promptContinueBtn) {
        promptContinueBtn.addEventListener('click', function () {
            var promptStep = document.getElementById('timingBypassStepPrompt');
            var passwordStep = document.getElementById('timingBypassStepPassword');
            if (promptStep) promptStep.style.display = 'none';
            if (passwordStep) passwordStep.style.display = 'block';
            if (errorEl) {
                errorEl.textContent = '';
                errorEl.style.display = 'none';
            }
            if (passwordInput) {
                passwordInput.value = '';
                passwordInput.focus();
            }
        });
    }

    function verifyAndSubmit() {
        if (!pendingTimingForm) return;
        var pwd = passwordInput ? passwordInput.value.trim() : '';
        if (!pwd) {
            if (passwordInput) passwordInput.focus();
            return;
        }

        if (passwordConfirmBtn) {
            passwordConfirmBtn.disabled = true;
            passwordConfirmBtn.classList.add('is-submitting');
            passwordConfirmBtn.innerHTML = '<span class="btn-spinner" aria-hidden="true"></span><span>Verifying…</span>';
        }
        if (passwordCancelBtn) {
            passwordCancelBtn.disabled = true;
            passwordCancelBtn.style.pointerEvents = 'none';
            passwordCancelBtn.style.opacity = '0.6';
        }
        if (errorEl) {
            errorEl.textContent = '';
            errorEl.style.display = 'none';
        }

        var csrfMeta = document.querySelector('meta[name="csrf-token"]');
        var token = csrfMeta ? csrfMeta.getAttribute('content') : '{{ csrf_token() }}';

        fetch('{{ route("requests.verify-it-admin-password") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': token,
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify({ password: pwd })
        }).then(function (res) {
            return res.json().then(function (data) {
                if (!res.ok || !data.valid) {
                    throw new Error(data.message || 'The IT Administrator password entered is incorrect.');
                }
                return data;
            });
        }).then(function () {
            var hiddenField = pendingTimingForm.querySelector('[data-it-admin-password-field], [name="it_admin_password"]');
            if (!hiddenField) {
                hiddenField = document.createElement('input');
                hiddenField.type = 'hidden';
                hiddenField.name = 'it_admin_password';
                pendingTimingForm.appendChild(hiddenField);
            }
            hiddenField.value = pwd;
            pendingTimingForm.dataset.timingBypassed = 'true';
            applyCurrentTimestampsToForm(pendingTimingForm);
            closeTimingBypassModal();
            pendingTimingForm.submit();
        }).catch(function (err) {
            if (errorEl) {
                errorEl.textContent = err.message || 'The IT Administrator password entered is incorrect.';
                errorEl.style.display = 'block';
            }
            if (passwordInput) {
                passwordInput.value = '';
                passwordInput.focus();
            }
        }).finally(function () {
            if (passwordConfirmBtn) {
                passwordConfirmBtn.disabled = false;
                passwordConfirmBtn.classList.remove('is-submitting');
                passwordConfirmBtn.textContent = 'Confirm';
            }
            if (passwordCancelBtn) {
                passwordCancelBtn.disabled = false;
                passwordCancelBtn.style.pointerEvents = '';
                passwordCancelBtn.style.opacity = '';
            }
        });
    }

    if (passwordConfirmBtn) passwordConfirmBtn.addEventListener('click', verifyAndSubmit);
    if (passwordInput) {
        passwordInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                verifyAndSubmit();
            }
        });
    }

    if (timingBypassModal) {
        timingBypassModal.addEventListener('click', function (e) {
            if (e.target === timingBypassModal) closeTimingBypassModal();
        });
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && timingBypassModal && timingBypassModal.style.display !== 'none') {
            closeTimingBypassModal();
        }
    });
})();

document.querySelectorAll('#inspection-complete-form').forEach(function (form) {
    function applyInspectionDeviceTime() {
        var deviceNow = new Date();
        var pad = function (value) { return String(value).padStart(2, '0'); };
        var deviceDate = deviceNow.getFullYear() + '-' + pad(deviceNow.getMonth() + 1) + '-' + pad(deviceNow.getDate());
        var deviceTime = pad(deviceNow.getHours()) + ':' + pad(deviceNow.getMinutes());
        var endDateInput = form.querySelector('[name="inspection_end_date"]');
        var endTimeInput = form.querySelector('[name="inspection_end_time"]');
        var startDateInput = form.querySelector('[name="inspection_date"]');

        if (!endDateInput) {
            endDateInput = document.createElement('input');
            endDateInput.type = 'hidden';
            endDateInput.name = 'inspection_end_date';
            form.appendChild(endDateInput);
        }
        endDateInput.value = deviceDate;

        if (!endTimeInput) {
            endTimeInput = document.createElement('input');
            endTimeInput.type = 'hidden';
            endTimeInput.name = 'inspection_end_time';
            form.appendChild(endTimeInput);
        }
        endTimeInput.value = deviceTime;

        return deviceNow;
    }

    applyInspectionDeviceTime();

    var doneBtn = form.querySelector('[data-timing-submit], button[type="submit"]');
    if (doneBtn) {
        doneBtn.addEventListener('click', applyInspectionDeviceTime);
    }
    form.addEventListener('submit', function (event) {
        if (form.dataset.timingBypassed === 'true') {
            return;
        }

        var deviceNow = applyInspectionDeviceTime();
        var startDateInput = form.querySelector('[name="inspection_date"]');
        var startTimeInput = form.querySelector('[name="inspection_start_time"]');

        if (startDateInput && startTimeInput && startDateInput.value && startTimeInput.value) {
            var startAt = new Date(startDateInput.value + 'T' + startTimeInput.value + ':00');
            if (!Number.isNaN(startAt.getTime()) && deviceNow.getTime() < startAt.getTime() + 60000) {
                event.preventDefault();
                openTimingBypassModal(
                    form,
                    'Inspection Notice',
                    'The inspection cannot be completed at the same time or before its saved start date and time. Please do the task first.'
                );
            }
        }
    });
});

document.querySelectorAll('[data-work-order-completion-form]').forEach(function (form) {
    function fetchAndApplyDeviceTime() {
        var deviceNow = new Date();
        var pad = function (value) { return String(value).padStart(2, '0'); };
        var deviceDate = deviceNow.getFullYear() + '-' + pad(deviceNow.getMonth() + 1) + '-' + pad(deviceNow.getDate());
        var deviceTime = pad(deviceNow.getHours()) + ':' + pad(deviceNow.getMinutes()) + ':' + pad(deviceNow.getSeconds());
        var endDateInput = form.querySelector('[name="work_order_end_date"]');
        var endTimeInput = form.querySelector('[name="work_order_end_time"]');
        var startDateInput = form.querySelector('[name="work_order_start_date"]');

        if (!endDateInput) {
            endDateInput = document.createElement('input');
            endDateInput.type = 'hidden';
            endDateInput.name = 'work_order_end_date';
            form.appendChild(endDateInput);
        }
        endDateInput.value = deviceDate;

        if (!endTimeInput) {
            endTimeInput = document.createElement('input');
            endTimeInput.type = 'hidden';
            endTimeInput.name = 'work_order_end_time';
            form.appendChild(endTimeInput);
        }
        endTimeInput.value = deviceTime;

        var endHint = form.querySelector('[data-work-order-end-hint]');
        if (endHint) {
            endHint.textContent = 'Device time recorded: ' + deviceDate + ' at ' + deviceTime;
        }

        return deviceNow;
    }

    // Initialize with current device timestamp
    fetchAndApplyDeviceTime();

    // Fetch exact device time immediately when clicking work order submit button
    var doneBtn = form.querySelector('[data-timing-submit], button[type="submit"]');
    if (doneBtn) {
        doneBtn.addEventListener('click', function () {
            fetchAndApplyDeviceTime();
        });
    }

    // Also ensure device timestamp is refreshed upon form submission
    form.addEventListener('submit', function (event) {
        if (form.dataset.timingBypassed === 'true') {
            return;
        }

        var deviceNow = fetchAndApplyDeviceTime();
        var startDateInput = form.querySelector('[name="work_order_start_date"]');
        var startTimeInput = form.querySelector('[name="work_order_start_time"]');

        if (startDateInput && startTimeInput && startDateInput.value && startTimeInput.value) {
            var normalizedStartTime = startTimeInput.value.length === 5
                ? startTimeInput.value + ':00'
                : startTimeInput.value;
            var startAt = new Date(startDateInput.value + 'T' + normalizedStartTime);
            if (!Number.isNaN(startAt.getTime()) && deviceNow.getTime() < startAt.getTime() + 60000) {
                event.preventDefault();
                openTimingBypassModal(
                    form,
                    'Work Order Notice',
                    'The Work Order cannot be completed at the same time or before its saved start date and time. Please do the task first.'
                );
            }
        }
    });
});

var srFilesInput = document.getElementById('service_report_files');
if (srFilesInput) {
    srFilesInput.addEventListener('change', function () {
        if (srFilesInput.files && srFilesInput.files.length > 0) {
            var csrfMeta = document.querySelector('meta[name="csrf-token"]');
            var token = csrfMeta ? csrfMeta.getAttribute('content') : '{{ csrf_token() }}';
            fetch('{{ route("requests.service-report.start", $propertyRequest) }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': token,
                    'Accept': 'application/json',
                },
                body: JSON.stringify({})
            }).then(function (res) {
                return res.json();
            }).then(function (data) {
                var srCard = document.getElementById('service-report');
                if (srCard) {
                    var srBadge = srCard.querySelector('.workflow-stage-head .stage-status');
                    if (srBadge && !srBadge.classList.contains('stage-complete')) {
                        srBadge.textContent = 'On-going';
                        srBadge.classList.add('stage-active');
                        srBadge.classList.remove('stage-waiting');
                    }
                }
                updateMainStatusBadgeToOngoing();
            }).catch(function () {});
        }
    });
}

// Admin password modal for undo & delete actions
(function () {
    var overlay = document.getElementById('adminPasswordOverlay');
    if (!overlay) return;

    var titleEl = document.getElementById('adminPasswordTitle');
    var descEl = document.getElementById('adminPasswordDescription');
    var passwordInput = document.getElementById('adminPasswordInput');
    var confirmBtn = document.getElementById('adminPasswordConfirm');
    var cancelBtn = document.getElementById('adminPasswordCancel');
    var pendingForm = null;

    function openModal(form) {
        pendingForm = form;
        titleEl.textContent = form.dataset.actionTitle || 'Confirm Action';
        descEl.textContent = form.dataset.actionDescription || '{{ ($viewer ?? auth()->user())?->isAdmin() ? 'Enter your administrator password to proceed.' : 'Enter your password to proceed.' }}';
        passwordInput.value = '';
        overlay.style.display = 'flex';
        passwordInput.focus();
    }

    function closeModal() {
        overlay.style.display = 'none';
        pendingForm = null;
        passwordInput.value = '';
        confirmBtn.disabled = false;
        confirmBtn.classList.remove('is-submitting');
        confirmBtn.textContent = 'Confirm';
        cancelBtn.disabled = false;
        cancelBtn.style.pointerEvents = '';
        cancelBtn.style.opacity = '';
    }

    function submitWithPassword() {
        if (!pendingForm || !passwordInput.value.trim()) {
            passwordInput.focus();
            return;
        }
        var hiddenField = pendingForm.querySelector('[data-admin-password-field]');
        if (hiddenField) {
            hiddenField.value = passwordInput.value;
        }
        confirmBtn.disabled = true;
        confirmBtn.classList.add('is-submitting');
        confirmBtn.innerHTML = '<span class="btn-spinner" aria-hidden="true"></span><span>Verifying…</span>';
        cancelBtn.disabled = true;
        cancelBtn.style.pointerEvents = 'none';
        cancelBtn.style.opacity = '0.6';
        pendingForm.submit();
    }

    document.querySelectorAll('[data-admin-password-form]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            var hiddenField = form.querySelector('[data-admin-password-field]');
            if (hiddenField && !hiddenField.value) {
                event.preventDefault();
                openModal(form);
            }
        });
    });

    cancelBtn.addEventListener('click', closeModal);
    overlay.addEventListener('click', function (event) {
        if (event.target === overlay) closeModal();
    });
    confirmBtn.addEventListener('click', submitWithPassword);
    passwordInput.addEventListener('keydown', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            submitWithPassword();
        }
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && overlay.style.display !== 'none') {
            closeModal();
        }
    });

    @if($errors->has('current_password'))
        var errorForm = document.querySelector('[data-admin-password-form]');
        if (errorForm) openModal(errorForm);
    @endif

    @if($errors->has('it_admin_password'))
        var timingErrorForm = document.querySelector('#inspection-complete-form') || document.querySelector('[data-work-order-completion-form]');
        if (timingErrorForm) {
            openTimingBypassModal(timingErrorForm, 'IT Administrator Authorization', '');
            var pStep = document.getElementById('timingBypassStepPrompt');
            var passStep = document.getElementById('timingBypassStepPassword');
            var errDiv = document.getElementById('timingBypassError');
            if (pStep) pStep.style.display = 'none';
            if (passStep) passStep.style.display = 'block';
            if (errDiv) {
                errDiv.textContent = @json($errors->first('it_admin_password'));
                errDiv.style.display = 'block';
            }
        }
    @endif
})();

// Step notification highlight and smooth scroll
document.addEventListener('DOMContentLoaded', function () {
    @php
        $inHouseStatusStage = null;
        if (isset($propertyRequest) && $propertyRequest->isInHouse() && session('status')) {
            $statusStr = (string) session('status');
            $inHouseStatusStage = match (true) {
                str_starts_with($statusStr, 'Inspection') => 'step-inspection',
                str_starts_with($statusStr, 'Work Order') || str_contains($statusStr, 'Work Order') => 'step-work-order',
                str_starts_with($statusStr, 'Completion') || str_contains($statusStr, 'marked as Completed') => 'step-completion',
                default => null,
            };
        }
    @endphp
    var highlightTargetId = @json(request('highlight_stage')) || (window.location.hash ? window.location.hash.substring(1) : null) || @json($inHouseStatusStage);
    if (!highlightTargetId) return;

    var aliases = {
        'inspection': 'step-inspection',
        'work-order': 'step-work-order',
        'work_order': 'step-work-order',
        'service-report': 'step-service-report',
        'service_report': 'step-service-report',
        'completion': 'step-completion',
        'completion_report': 'step-completion',
        'request-completed': 'step-completion'
    };

    var target = document.getElementById(highlightTargetId) || document.getElementById(aliases[highlightTargetId]);
    if (target) {
        setTimeout(function () {
            target.scrollIntoView({ behavior: 'smooth', block: 'center' });
            target.classList.add('step-highlight-active');
            setTimeout(function () {
                target.classList.remove('step-highlight-active');
            }, 3000);
        }, 200);
    }
});
</script>
@endpush

@push('styles')
<style>
@keyframes stepHighlightPulse {
    0% {
        box-shadow: 0 0 0 0 rgba(36, 99, 255, 0.45);
        border-color: #2463ff;
    }
    40% {
        box-shadow: 0 0 0 8px rgba(36, 99, 255, 0.2);
        border-color: #2463ff;
    }
    100% {
        box-shadow: 0 0 0 0 rgba(36, 99, 255, 0);
    }
}
.step-highlight-active {
    animation: stepHighlightPulse 2.4s ease-out;
    border-color: #2463ff !important;
}
</style>
@endpush
@endsection
