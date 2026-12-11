@php
    $viewer = $viewer ?? auth()->user();
    $inHouse = $propertyRequest->isInHouse();
    $awaitingReview = $propertyRequest->isAwaitingPmReview();
    $canManageAssignment = $viewer && ($viewer->isManager() || $viewer->isAdmin());
    $canManageInHouseSchedule = $viewer && $viewer->role === 'pm_manager';
    $canViewInHouseSchedule = $canManageInHouseSchedule || ($viewer && $viewer->isDealer());
    $inHouseCompleted = $inHouse && (bool) $propertyRequest->in_house_completed_at;
    $inspectionScheduled = (bool) $propertyRequest->in_house_inspection_start_date;
    $inspectionCompleted = (bool) $propertyRequest->in_house_inspection_completed_at;
    $workOrderScheduled = (bool) ($propertyRequest->in_house_work_order_start_date && $propertyRequest->in_house_work_order_end_date);
    $workOrderCompleted = (bool) ($propertyRequest->in_house_work_order_completed_at || $propertyRequest->in_house_work_order_at);
    $previousDialAInspectionRemarks = $propertyRequest->inspection_remarks
        ?: ($propertyRequest->previous_inspection_type === 'dial_a' ? $propertyRequest->previous_inspection_remarks : null);
@endphp

<section id="request-assignment" class="panel workflow-card request-assignment-card">
    <div class="workflow-card-head">
        <span class="workflow-title-icon" aria-hidden="true">&#8644;</span>
        <h2>PM Assessment <span class="sr-only">Request Assignment</span></h2>
        <span class="assignment-route-badge {{ $inHouse ? 'assignment-in-house' : '' }}">{{ $awaitingReview ? 'Awaiting PM Review' : $propertyRequest->assignment_label }}{{ $propertyRequest->isAssignmentStaged() ? ' — Awaiting Proceed' : '' }}</span>
    </div>

    <div class="assignment-panel-body">
        @if($awaitingReview)
        @elseif($propertyRequest->assignment_by_label)
        @else
        @endif

        @if($propertyRequest->pm_reviewed_at)
        @endif
        @if(!$awaitingReview && $propertyRequest->priority_remarks)
        @endif

        @if($canManageAssignment && $awaitingReview)
            <form method="POST" action="{{ route('requests.assignment.update', $propertyRequest) }}" class="assignment-form" data-pm-confirm-form data-pm-password-required="false" data-pm-action="{{ $awaitingReview ? 'Confirm PM Review' : 'Confirm Assignment and Priority' }}">
                @csrf @method('PATCH')
                @if($awaitingReview)<input type="hidden" name="review_pending" value="1">@endif
                <div class="form-field">
                    <label for="review_priority">Request Priority</label>
                    @if($viewer->canEditRequestPriority())
                    <select id="review_priority" name="priority" required>
                        <option value="regular" @selected(old('priority', $propertyRequest->priority) === 'regular')>Regular</option>
                        <option value="urgent" @selected(old('priority', $propertyRequest->priority) === 'urgent')>Urgent</option>
                    </select>
                    @else
                        <input id="review_priority" value="{{ $propertyRequest->priority_label }}" readonly>
                        <input type="hidden" name="priority" value="{{ $propertyRequest->priority }}">
                        <small>Only the PM Manager can change priority.</small>
                    @endif
                </div>
                <div class="form-field">
                    <label for="assignment_type">Assign to</label>
                    <select id="assignment_type" name="assignment_type" required>
                        <option value="" @selected(!in_array(old('assignment_type', $propertyRequest->assignment_type), ['dial_a', 'in_house', 'others'], true))>Assign to..</option>
                        <option value="dial_a" @selected(old('assignment_type', $propertyRequest->assignment_type) === 'dial_a')>Dial-A</option>
                        <option value="in_house" @selected(old('assignment_type', $propertyRequest->assignment_type) === 'in_house')>In house</option>
                        <option value="others" @selected(old('assignment_type', $propertyRequest->assignment_type) === 'others')>Others</option>
                    </select>
                </div>
                <div class="form-field assignment-other-field" id="assignment_other_group" style="{{ old('assignment_type', $propertyRequest->assignment_type) === 'others' ? '' : 'display: none;' }}">
                    <label for="assignment_type_other">Specify Others <span class="required">*</span></label>
                    <input id="assignment_type_other" name="assignment_type_other" type="text" maxlength="100" placeholder="Please specify other assignment..." value="{{ old('assignment_type_other', $propertyRequest->assignment_type_other) }}" {{ old('assignment_type', $propertyRequest->assignment_type) === 'others' ? 'required' : '' }}>
                </div>
                <div class="form-field assignment-remarks">
                    <label for="review_remarks">Remarks</label>
                    <textarea id="review_remarks" name="remarks" rows="3" maxlength="1000" required placeholder="Explain why you chose this priority and assignment.">{{ old('remarks', $propertyRequest->priority_remarks) }}</textarea>
                </div>
                <button class="button button-primary" type="submit">Assign</button>
            </form>

            <script>
            (function () {
                const assignSelect = document.getElementById('assignment_type');
                const otherGroup = document.getElementById('assignment_other_group');
                const otherInput = document.getElementById('assignment_type_other');
                if (!assignSelect || !otherGroup || !otherInput) return;

                function syncOtherField() {
                    const isOther = assignSelect.value === 'others';
                    if (isOther) {
                        otherGroup.style.display = '';
                        otherInput.required = true;
                        otherInput.disabled = false;
                    } else {
                        otherGroup.style.display = 'none';
                        otherInput.required = false;
                        otherInput.disabled = true;
                    }
                }

                assignSelect.addEventListener('change', function () {
                    syncOtherField();
                    if (assignSelect.value === 'others') {
                        otherInput.focus();
                    }
                });

                syncOtherField();
            })();
            </script>
        @elseif(!$awaitingReview)

            <div class="assignment-locked-fields">
                <div class="form-field"><label>Priority</label><input value="{{ $propertyRequest->priority_label }}" readonly></div>
                <div class="form-field"><label>To Assign</label><input value="{{ $propertyRequest->assignment_label }}" readonly></div>
                <div class="form-field assignment-remarks"><label>Remarks</label><textarea rows="3" readonly>{{ $propertyRequest->priority_remarks }}</textarea></div>
            </div>

            @if($propertyRequest->isAssignmentStaged() && $canManageAssignment)
                <div class="assignment-action-row">
                    <form method="POST" action="{{ route('requests.assignment.proceed', $propertyRequest) }}" data-pm-confirm-form data-pm-password-required="false" data-pm-action="Proceed with Assignment">
                        @csrf
                        <button class="button button-primary" type="submit">Proceed</button>
                    </form>
                </div>
                <form method="POST" action="{{ route('requests.assignment.undo', $propertyRequest) }}" data-pm-confirm-form data-pm-password-required="{{ $viewer->isAdmin() ? 'true' : 'false' }}" data-pm-action="Undo Assigned">
                    @csrf
                    <button class="button button-danger" type="submit">Undo Assigned</button>
                </form>
            @elseif($propertyRequest->hasProceeded())
                <p class="assignment-attribution"><strong>Proceeded</strong>@if($propertyRequest->assignment_proceeded_at)<span>{{ $propertyRequest->assignment_proceeded_at->format('M d, Y h:i A') }}</span>@endif</p>
            @endif
            @if($viewer && $viewer->canUndoWorkflow() && $propertyRequest->hasProceeded() && $propertyRequest->canUndoAssignment())
                <div class="assignment-action-row assignment-admin-actions">
                    <form method="POST" action="{{ route('requests.assignment.undo', $propertyRequest) }}" data-admin-password-form data-action-title="Undo Assigned" data-action-description="Reopen priority, remarks, and assignment for the PM team. Work is paused until they assign and proceed again. Existing work and attachments are retained.">
                        @csrf
                        <input type="hidden" name="current_password" data-admin-password-field>
                        <button class="button button-danger" type="submit">Undo Assigned</button>
                    </form>
                </div>
            @endif
        @endif

    </div>
</section>

@if($inHouse && $propertyRequest->hasProceeded())
    @php
        $statusMsg = (string) session('status', '');
        $inHouseNoticeStage = match (true) {
            str_starts_with($statusMsg, 'Inspection') => 'inspection',
            str_starts_with($statusMsg, 'Work Order') || str_contains($statusMsg, 'Work Order') => 'work-order',
            str_starts_with($statusMsg, 'Service Report') || str_starts_with($statusMsg, 'Completion') || str_contains($statusMsg, 'marked as Completed') => 'completion',
            !$inspectionCompleted => 'inspection',
            !$workOrderCompleted => 'work-order',
            default => 'completion',
        };
    @endphp
            <div class="in-house-workflow in-house-workflow-standalone">
                {{-- STEP 1: Inspection Request --}}
                @if(session('status') && $inHouseNoticeStage === 'inspection')
                    <div class="alert alert-success workflow-stage-alert">{{ session('status') }}</div>
                @endif
                <section class="panel workflow-card in-house-step" id="step-inspection">
                    <div class="in-house-step-heading">
                        <span class="in-house-step-number">1</span>
                        <h3>Inspection Request</h3>
                        <span class="stage-status {{ $inspectionCompleted ? 'stage-complete' : ($inspectionScheduled ? 'stage-active' : 'stage-waiting') }}">
                            {{ $inspectionCompleted ? 'Completed' : ($inspectionScheduled ? 'Scheduled' : 'Pending Schedule') }}
                        </span>
                        @include('requests.partials.activity-age-badge', ['age' => $propertyRequest->getActivityAge('inspection'), 'hideNormal' => true, 'hideCompleted' => true])
                    </div>

                    @if($propertyRequest->in_house_inspection_by_label)
                        <p class="assignment-attribution">c/o {{ $propertyRequest->in_house_inspection_by_label }}</p>
                    @endif
                    @if($inspectionCompleted && $propertyRequest->in_house_inspection_completed_at)
                        <p class="assignment-date">{{ $propertyRequest->in_house_inspection_completed_at->format('M d, Y h:i A') }}</p>
                    @endif

                    @php
                        $step1Files = $propertyRequest->inHouseInspectionFiles->concat($propertyRequest->inspectionFiles)->unique('id');
                    @endphp
                    @if($step1Files->isNotEmpty())
                        <div class="workflow-file-gallery compact-file-gallery">
                            @include('requests.partials.files', ['files' => $step1Files, 'gallery' => true])
                        </div>
                    @endif

                    @if($propertyRequest->in_house_inspection_remarks && !($previousAssessmentRemarks ?? collect())->contains($propertyRequest->in_house_inspection_remarks))
                        <div class="in-house-remarks-text" style="margin-top: 8px;">
                            <strong>Remarks:</strong> {{ $propertyRequest->in_house_inspection_remarks }}
                        </div>
                    @endif
                    @if($previousDialAInspectionRemarks && !($previousAssessmentRemarks ?? collect())->contains($previousDialAInspectionRemarks))
                        <div class="in-house-remarks-text" style="margin-top: 8px;">
                            <strong>Previous Remarks (Dial-A):</strong> {{ $previousDialAInspectionRemarks }}
                        </div>
                    @endif

                    @if($inspectionScheduled)
                        <div class="in-house-schedule-block has-schedule">
                            <div class="in-house-schedule-title">
                                <div>
                                    <span class="schedule-kicker">{{ $propertyRequest->schedule_kicker }}</span>
                                    <strong>{{ $propertyRequest->in_house_inspection_start_date->format('M d, Y') }} — {{ $propertyRequest->in_house_inspection_completed_at ? ($propertyRequest->in_house_inspection_end_date ? $propertyRequest->in_house_inspection_end_date->format('M d, Y') : $propertyRequest->in_house_inspection_completed_at->format('M d, Y')) : ($propertyRequest->in_house_inspection_end_date && $propertyRequest->in_house_inspection_end_date->gt($propertyRequest->in_house_inspection_start_date) ? $propertyRequest->in_house_inspection_end_date->format('M d, Y') : 'To be completed') }}</strong>
                                </div>
                                @if($canViewInHouseSchedule)
                                    <a class="button button-light schedule-print-button" style="color: #172b42 !important;" href="{{ route('requests.in-house.schedule-report', ['propertyRequest' => $propertyRequest, 'stage' => 'inspection']) }}" target="_blank" rel="noopener">View Schedule</a>
                                @endif
                            </div>
                            @if(!empty($propertyRequest->in_house_inspection_equipment_list))
                                <div class="in-house-schedule-equipment" style="margin-top: 5px; font-size: 11px; color: #475569;">
                                    <strong>Equipment:</strong> {{ implode(', ', $propertyRequest->in_house_inspection_equipment_list) }}
                                </div>
                            @endif
                        </div>
                    @elseif($canManageAssignment && $canManageInHouseSchedule && !$inspectionCompleted)
                        @include('requests.partials.in-house-schedule-form', [
                            'scheduleStage' => 'inspection',
                            'scheduleLabel' => 'Inspection',
                            'scheduleStart' => $propertyRequest->in_house_inspection_start_date,
                            'scheduleEnd' => $propertyRequest->in_house_inspection_end_date,
                            'scheduleEditable' => true,
                            'buttonLabel' => 'Submit Schedule',
                        ])
                    @elseif(!$inspectionScheduled)
                        <div class="workflow-readonly" style="margin-top: 10px;">
                            <span>Inspection Schedule</span>
                            <strong>Awaiting {{ $propertyRequest->isOthers() ? $propertyRequest->workflow_term : 'in-house' }} schedule.</strong>
                        </div>
                    @endif

                    @if($canManageAssignment && !$inspectionCompleted && $inspectionScheduled)
                        <form method="POST" action="{{ route('requests.in-house.inspection-complete', $propertyRequest) }}" enctype="multipart/form-data" class="in-house-detail-form" data-pm-confirm-form data-pm-password-required="false" data-pm-action="Complete Inspection" style="margin-top: 14px;" data-in-house-inspection-complete-form>
                            @csrf
                            <input type="hidden" name="device_date" value="">
                            <input type="hidden" name="device_time" value="">
                            <input type="hidden" name="device_timestamp" value="">
                            <input type="hidden" name="action_type" id="in_house_inspection_action_type" value="complete">
                            <div class="form-field">
                                <label for="in_house_inspection_files">Inspection Attachment @if($propertyRequest->inHouseInspectionFiles->isEmpty())<span class="required">*</span>@endif</label>
                                <div id="inHouseInspectionFilesGallery" class="workflow-file-gallery compact-file-gallery" hidden style="margin-bottom: 8px;">
                                    @if($propertyRequest->inHouseInspectionFiles->isNotEmpty())
                                        @include('requests.partials.files', ['files' => $propertyRequest->inHouseInspectionFiles, 'gallery' => true])
                                    @endif
                                </div>
                                <div class="file-drop">
                                    <input id="in_house_inspection_files" name="inspection_files[]" type="file" accept=".jpg,.jpeg,.png,.webp,.pdf,.doc,.docx,.xls,.xlsx,.csv" multiple @required($propertyRequest->inHouseInspectionFiles->isEmpty()) data-file-input data-max-files="5" data-max-total-mb="10">
                                        @if($propertyRequest->inHouseInspectionFiles->isNotEmpty())<small>Retained attachments will be used. Uploading additional files is optional.</small>@endif
                                </div>
                                <small>Images, PDF, Word or Excel. Up to 5 files, max 10 MB total.</small>
                            </div>
                            <div class="form-field">
                                <label for="in_house_inspection_remarks">Remarks <span class="required">*</span></label>
                                <textarea id="in_house_inspection_remarks" name="remarks" rows="2" maxlength="1000" required placeholder="Remarks for the inspection completion...">{{ old('remarks', $propertyRequest->in_house_inspection_remarks) }}</textarea>
                            </div>
                            <div class="in-house-form-actions">
                                <button class="button button-primary" type="submit" id="btnInHouseInspectionComplete">Inspection Completed</button>
                            </div>
                        </form>

                        <script>
                        document.addEventListener('DOMContentLoaded', function () {
                            const form = document.querySelector('[data-in-house-inspection-complete-form]');
                            if (!form) return;

                            const fileInput = document.getElementById('in_house_inspection_files');
                            const remarksInput = document.getElementById('in_house_inspection_remarks');
                            const completeBtn = document.getElementById('btnInHouseInspectionComplete');
                            const gallery = document.getElementById('inHouseInspectionFilesGallery');
                            const csrfToken = form.querySelector('input[name="_token"]')?.value;
                            const saveUrl = form.action;

                            let isSaving = false;
                            let queuedSave = false;
                            let remarksDebounce = null;
                            let lastSavedRemarks = (remarksInput?.value || '').trim();

                            function setLoading(isLoading, message) {
                                if (!completeBtn) return;
                                if (isLoading) {
                                    completeBtn.disabled = true;
                                    completeBtn.setAttribute('aria-busy', 'true');
                                    completeBtn.innerHTML = '<span class="btn-spinner" aria-hidden="true"></span><span>' + message + '</span>';
                                } else {
                                    completeBtn.disabled = false;
                                    completeBtn.removeAttribute('aria-busy');
                                    completeBtn.innerHTML = 'Inspection Completed';
                                }
                            }

                            async function passiveSave(hasFiles) {
                                if (isSaving) {
                                    queuedSave = true;
                                    return;
                                }

                                const currentRemarks = (remarksInput?.value || '').trim();
                                const filesSelected = fileInput && fileInput.files && fileInput.files.length > 0;

                                if (!filesSelected && currentRemarks === lastSavedRemarks) {
                                    return;
                                }

                                isSaving = true;
                                const msg = filesSelected ? 'Uploading attachment...' : 'Saving remarks...';
                                setLoading(true, msg);

                                try {
                                    const formData = new FormData();
                                    if (csrfToken) formData.append('_token', csrfToken);
                                    formData.append('action_type', 'save_draft');
                                    formData.append('save_draft', '1');
                                    formData.append('remarks', remarksInput?.value || '');

                                    if (filesSelected) {
                                        for (let i = 0; i < fileInput.files.length; i++) {
                                            formData.append('inspection_files[]', fileInput.files[i]);
                                        }
                                    }

                                    const response = await fetch(saveUrl, {
                                        method: 'POST',
                                        body: formData,
                                        headers: {
                                            'X-Requested-With': 'XMLHttpRequest',
                                            'Accept': 'application/json'
                                        }
                                    });

                                    const result = await response.json();
                                    if (response.ok && result.success) {
                                        lastSavedRemarks = currentRemarks;

                                        if (filesSelected && result.uploaded_files) {
                                            if (fileInput) {
                                                fileInput.value = '';
                                                fileInput.removeAttribute('required');
                                            }
                                            const star = form.querySelector('label[for="in_house_inspection_files"] .required');
                                            if (star) star.remove();

                                            if (gallery) {
                                                gallery.style.display = '';
                                                result.uploaded_files.forEach(function (file) {
                                                    const item = document.createElement('div');
                                                    item.className = 'attachment-file-item';
                                                    item.innerHTML = '<a class="workflow-file workflow-file-tile" href="' + file.url + '" target="_blank" rel="noopener">' +
                                                        '<span class="workflow-file-icon">▤</span>' +
                                                        '<span class="workflow-file-copy">' +
                                                        '<strong><span class="workflow-file-badge">FILE</span> ' + file.original_name + '</strong>' +
                                                        '<small>' + file.size + ' · Uploaded</small>' +
                                                        '</span></a>';
                                                    gallery.appendChild(item);
                                                });
                                            }
                                        }
                                    } else if (result.errors) {
                                        console.warn('Passive draft save validation:', result.errors);
                                    }
                                } catch (err) {
                                    console.error('Passive draft save error:', err);
                                } finally {
                                    isSaving = false;
                                    setLoading(false);
                                    if (queuedSave) {
                                        queuedSave = false;
                                        passiveSave(false);
                                    }
                                }
                            }

                            if (fileInput) {
                                fileInput.addEventListener('change', function () {
                                    if (fileInput.files && fileInput.files.length > 0) {
                                        passiveSave(true);
                                    }
                                });
                            }

                            if (remarksInput) {
                                remarksInput.addEventListener('input', function () {
                                    clearTimeout(remarksDebounce);
                                    remarksDebounce = setTimeout(function () {
                                        if ((remarksInput.value || '').trim() !== lastSavedRemarks) {
                                            passiveSave(false);
                                        }
                                    }, 800);
                                });

                                remarksInput.addEventListener('blur', function () {
                                    clearTimeout(remarksDebounce);
                                    if ((remarksInput.value || '').trim() !== lastSavedRemarks) {
                                        passiveSave(false);
                                    }
                                });
                            }
                        });
                        </script>
                    @endif

                    @if($canManageAssignment && $inspectionCompleted)
                        @include('requests.partials.in-house-undo-step', [
                            'stage' => 'inspection',
                            'label' => 'Inspection',
                            'cascadeMessage' => 'This will also reopen Work Order and Service Report.',
                        ])
                    @elseif($canManageAssignment && $inspectionScheduled && !$inspectionCompleted)
                        @include('requests.partials.in-house-undo-step', [
                            'stage' => 'inspection-schedule',
                            'label' => 'Inspection Schedule',
                            'cascadeMessage' => 'This will clear the scheduled inspection dates.',
                        ])
                    @endif
                </section>

                {{-- STEP 2: Work Order --}}
                @if(session('status') && $inHouseNoticeStage === 'work-order')
                    <div class="alert alert-success workflow-stage-alert">{{ session('status') }}</div>
                @endif
                <section class="panel workflow-card in-house-step" id="step-work-order">
                    <div class="in-house-step-heading">
                        <span class="in-house-step-number">2</span>
                        <h3>Work Order</h3>
                        <span class="stage-status {{ $workOrderCompleted ? 'stage-complete' : (!$inspectionCompleted ? 'stage-waiting' : ($workOrderScheduled ? 'stage-active' : 'stage-waiting')) }}">
                            {{ $workOrderCompleted ? 'Completed' : (!$inspectionCompleted ? 'Locked' : ($workOrderScheduled ? 'Scheduled' : 'Pending Schedule')) }}
                        </span>
                        @include('requests.partials.activity-age-badge', ['age' => $propertyRequest->getActivityAge('work-order'), 'hideNormal' => true, 'hideCompleted' => true])
                    </div>

                    @if(!$inspectionCompleted && !$workOrderCompleted)
                        <div class="locked-stage-message">Complete the Inspection Request before proceeding to Work Order.</div>
                    @else
                        @if($propertyRequest->in_house_work_order_by_label)
                            <p class="assignment-attribution">c/o {{ $propertyRequest->in_house_work_order_by_label }}</p>
                        @endif
                        @if($workOrderCompleted && ($propertyRequest->in_house_work_order_completed_at ?? $propertyRequest->in_house_work_order_at))
                            <p class="assignment-date">{{ ($propertyRequest->in_house_work_order_completed_at ?? $propertyRequest->in_house_work_order_at)->format('M d, Y h:i A') }}</p>
                        @endif

                        @php
                            $step2Files = $propertyRequest->inHouseWorkOrderFiles->concat($propertyRequest->workOrderFiles)->unique('id');
                        @endphp
                        @if($step2Files->isNotEmpty())
                            <div class="workflow-file-gallery compact-file-gallery">
                                @include('requests.partials.files', ['files' => $step2Files, 'gallery' => true])
                            </div>
                        @endif

                        @if(($propertyRequest->in_house_work_order_remarks || $propertyRequest->in_house_work_order) && !($previousAssessmentRemarks ?? collect())->contains($propertyRequest->in_house_work_order_remarks ?: $propertyRequest->in_house_work_order))
                            <div class="in-house-remarks-text" style="margin-top: 8px;">
                                <strong>Remarks:</strong> {{ $propertyRequest->in_house_work_order_remarks ?: $propertyRequest->in_house_work_order }}
                            </div>
                        @endif

                        @if($workOrderScheduled)
                            <div class="in-house-schedule-block has-schedule">
                                <div class="in-house-schedule-title">
                                    <div>
                                        <span class="schedule-kicker">{{ $propertyRequest->schedule_kicker }}</span>
                                        <strong>{{ $propertyRequest->in_house_work_order_start_date->format('M d, Y') }} — {{ $propertyRequest->in_house_work_order_completed_at ? ($propertyRequest->in_house_work_order_end_date ? $propertyRequest->in_house_work_order_end_date->format('M d, Y') : $propertyRequest->in_house_work_order_completed_at->format('M d, Y')) : 'To be completed' }}</strong>
                                    </div>
                                    @if($canViewInHouseSchedule)
                                        <a class="button button-light schedule-print-button" style="color: #172b42 !important;" href="{{ route('requests.in-house.schedule-report', ['propertyRequest' => $propertyRequest, 'stage' => 'work-order']) }}" target="_blank" rel="noopener">View Schedule</a>
                                    @endif
                                </div>
                                @if(!empty($propertyRequest->in_house_work_order_equipment_list))
                                    <div class="in-house-schedule-equipment" style="margin-top: 5px; font-size: 11px; color: #475569;">
                                        <strong>Equipment:</strong> {{ implode(', ', $propertyRequest->in_house_work_order_equipment_list) }}
                                    </div>
                                @endif
                            </div>
                        @elseif($canManageAssignment && $canManageInHouseSchedule && !$workOrderCompleted)
                            @include('requests.partials.in-house-schedule-form', [
                                'scheduleStage' => 'work-order',
                                'scheduleLabel' => 'Work Order',
                                'scheduleStart' => $propertyRequest->in_house_work_order_start_date,
                                'scheduleEnd' => $propertyRequest->in_house_work_order_end_date,
                                'scheduleEditable' => true,
                                'buttonLabel' => 'Submit Schedule',
                            ])
                        @elseif(!$workOrderScheduled && !$workOrderCompleted)
                            <div class="workflow-readonly" style="margin-top: 10px;">
                                <span>Work Order Schedule</span>
                                <strong>Awaiting {{ $propertyRequest->isOthers() ? $propertyRequest->workflow_term : 'in-house' }} schedule.</strong>
                            </div>
                        @endif

                        @if($canManageAssignment && !$workOrderCompleted && $workOrderScheduled)
                            <form method="POST" action="{{ route('requests.in-house.work-order-complete', $propertyRequest) }}" enctype="multipart/form-data" class="in-house-detail-form" data-pm-confirm-form data-pm-password-required="false" data-pm-action="Complete Work Order" style="margin-top: 14px;" data-in-house-work-order-complete-form>
                                @csrf
                                <input type="hidden" name="device_date" value="">
                                <input type="hidden" name="device_time" value="">
                                <input type="hidden" name="device_timestamp" value="">
                                <div class="form-field">
                                    <label for="in_house_work_order_files">Work Order Attachment @if($propertyRequest->inHouseWorkOrderFiles->isEmpty())<span class="required">*</span>@endif</label>
                                    <div class="file-drop">
                                        <input id="in_house_work_order_files" name="work_order_files[]" type="file" accept=".jpg,.jpeg,.png,.webp,.pdf,.doc,.docx,.xls,.xlsx,.csv" multiple @required($propertyRequest->inHouseWorkOrderFiles->isEmpty()) data-file-input data-max-files="5" data-max-total-mb="10">
                                        @if($propertyRequest->inHouseWorkOrderFiles->isNotEmpty())<small>Retained attachments will be used. Uploading additional files is optional.</small>@endif
                                    </div>
                                    <small>Images, PDF, Word or Excel. Up to 5 files, max 10 MB total.</small>
                                </div>
                                <div class="form-field">
                                    <label for="in_house_work_order">Remarks <span class="required">*</span></label>
                                    <textarea id="in_house_work_order" name="remarks" rows="2" maxlength="1000" required placeholder="Remarks or work order details...">{{ old('remarks', $propertyRequest->in_house_work_order) }}</textarea>
                                </div>
                                <div class="in-house-form-actions">
                                    <button class="button button-primary" type="submit">Work Completed</button>
                                </div>
                            </form>
                        @endif
                    @endif

                    @if($canManageAssignment && $workOrderCompleted)
                        @include('requests.partials.in-house-undo-step', [
                            'stage' => 'work-order',
                            'label' => 'Work Order',
                            'cascadeMessage' => 'This will also reopen Service Report.',
                        ])
                    @elseif($canManageAssignment && $workOrderScheduled && !$workOrderCompleted)
                        @include('requests.partials.in-house-undo-step', [
                            'stage' => 'work-order-schedule',
                            'label' => 'Work Order Schedule',
                            'cascadeMessage' => 'This will clear the scheduled work order dates.',
                        ])
                    @endif
                </section>

                {{-- STEP 3: Service Report --}}
                @if(session('status') && $inHouseNoticeStage === 'completion')
                    <div class="alert alert-success workflow-stage-alert">{{ session('status') }}</div>
                @endif
                <section class="panel workflow-card in-house-step" id="step-completion">
                    <div class="in-house-step-heading">
                        <span class="in-house-step-number">3</span>
                        <h3>Service Report</h3>
                        <span class="stage-status {{ $inHouseCompleted ? 'stage-complete' : (!$workOrderCompleted ? 'stage-waiting' : 'stage-waiting') }}">
                            {{ $inHouseCompleted ? 'Completed' : (!$workOrderCompleted ? 'Locked' : 'Pending') }}
                        </span>
                        @include('requests.partials.activity-age-badge', ['age' => $propertyRequest->getActivityAge('completion'), 'hideNormal' => true, 'hideCompleted' => true])
                    </div>

                    @if(!$workOrderCompleted && !$inHouseCompleted)
                        <div class="locked-stage-message">Complete the Work Order before proceeding to Service Report.</div>
                    @else
                        @if($propertyRequest->in_house_completion_by_label)
                            <p class="assignment-attribution">c/o {{ $propertyRequest->in_house_completion_by_label }}</p>
                        @endif
                        @if($inHouseCompleted && $propertyRequest->in_house_completed_at)
                            <p class="assignment-date">{{ $propertyRequest->in_house_completed_at->format('M d, Y h:i A') }}</p>
                        @endif

                        @if($propertyRequest->inHouseCompletionFiles->isNotEmpty())
                            <div class="workflow-file-gallery compact-file-gallery">
                                @include('requests.partials.files', ['files' => $propertyRequest->inHouseCompletionFiles, 'gallery' => true])
                            </div>
                        @endif

                        @if($canManageAssignment && !$inHouseCompleted)
                            <form method="POST" action="{{ route('requests.in-house.completion', $propertyRequest) }}" enctype="multipart/form-data" class="in-house-detail-form" data-pm-confirm-form data-pm-password-required="false" data-pm-action="Complete Service Report" style="margin-top: 14px;">
                                @csrf
                                <div class="form-field">
                                    <label for="in_house_completion_files">Attach Service Report @if($propertyRequest->inHouseCompletionFiles->isEmpty())<span class="required">*</span>@endif</label>
                                    <div class="file-drop">
                                        <input id="in_house_completion_files" name="completion_files[]" type="file" accept=".jpg,.jpeg,.png,.webp,.pdf,.doc,.docx,.xls,.xlsx,.csv" multiple @required($propertyRequest->inHouseCompletionFiles->isEmpty()) data-file-input data-max-files="5" data-max-total-mb="10">
                                        @if($propertyRequest->inHouseCompletionFiles->isNotEmpty())<small>Retained attachments will be used. Uploading additional files is optional.</small>@endif
                                    </div>
                                    <small>Images, PDF, Word or Excel. Up to 5 files, max 10 MB total.</small>
                                </div>
                                <div class="in-house-form-actions">
                                    <button class="button button-primary" type="submit">Service Report Completed</button>
                                </div>
                            </form>
                        @elseif(!$inHouseCompleted)
                            <p class="assignment-form-help">Awaiting the PM team's Service Report.</p>
                        @endif
                    @endif

                    @if($canManageAssignment && $inHouseCompleted)
                        @include('requests.partials.in-house-undo-step', [
                            'stage' => 'completion',
                            'label' => 'Service Report',
                            'cascadeMessage' => 'This will reopen the Service Report stage.',
                        ])
                    @endif
                </section>
            </div>
@endif

@if($canManageInHouseSchedule)
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-in-house-personnel-group]').forEach(function (group) {
        var list = group.querySelector('[data-in-house-personnel-list]');
        var addButton = group.querySelector('[data-add-in-house-personnel]');
        var maximum = Number(group.dataset.maxPersonnel || 5);

        function updatePersonnelControls() {
            var rows = Array.from(list?.querySelectorAll('[data-in-house-personnel-row]') || []);
            rows.forEach(function (row, index) {
                var input = row.querySelector('input');
                var remove = row.querySelector('[data-remove-in-house-personnel]');
                if (input) {
                    input.required = true;
                }
                if (remove) {
                    remove.style.display = rows.length > 1 ? '' : 'none';
                }
            });
            if (addButton) {
                addButton.style.display = rows.length >= maximum ? 'none' : '';
            }
        }

        addButton?.addEventListener('click', function () {
            var rows = list?.querySelectorAll('[data-in-house-personnel-row]') || [];
            if (rows.length >= maximum) return;
            var row = document.createElement('div');
            row.className = 'in-house-personnel-row';
            row.dataset.inHousePersonnelRow = '';
            var input = document.createElement('input');
            input.type = 'text';
            input.name = 'in_house_personnel[]';
            input.maxLength = 100;
            input.required = true;
            input.placeholder = 'Enter representative name';
            var remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'button personnel-remove-button';
            remove.dataset.removeInHousePersonnel = '';
            remove.setAttribute('aria-label', 'Remove personnel');
            remove.textContent = 'Remove';
            row.append(input, remove);
            list.append(row);
            updatePersonnelControls();
            input.focus();
        });

        list?.addEventListener('click', function (event) {
            var remove = event.target.closest('[data-remove-in-house-personnel]');
            if (!remove || list.querySelectorAll('[data-in-house-personnel-row]').length === 1) return;
            remove.closest('[data-in-house-personnel-row]')?.remove();
            updatePersonnelControls();
        });

        updatePersonnelControls();
    });

    document.querySelectorAll('[data-in-house-equipment-group]').forEach(function (group) {
        var list = group.querySelector('[data-in-house-equipment-list]');
        var addButton = group.querySelector('[data-add-in-house-equipment]');
        var maximum = Number(group.dataset.maxEquipment || 5);

        function updateEquipmentControls() {
            var rows = Array.from(list?.querySelectorAll('[data-in-house-equipment-row]') || []);
            rows.forEach(function (row) {
                var remove = row.querySelector('[data-remove-in-house-equipment]');
                if (remove) {
                    remove.style.display = rows.length > 1 ? '' : 'none';
                }
            });
            if (addButton) {
                addButton.style.display = rows.length >= maximum ? 'none' : '';
            }
        }

        addButton?.addEventListener('click', function () {
            var rows = list?.querySelectorAll('[data-in-house-equipment-row]') || [];
            if (rows.length >= maximum) return;
            var row = document.createElement('div');
            row.className = 'in-house-personnel-row';
            row.dataset.inHouseEquipmentRow = '';
            var input = document.createElement('input');
            input.type = 'text';
            input.name = 'in_house_equipment[]';
            input.maxLength = 100;
            input.placeholder = 'Equipment name';
            var remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'button personnel-remove-button';
            remove.dataset.removeInHouseEquipment = '';
            remove.setAttribute('aria-label', 'Remove equipment');
            remove.textContent = 'Remove';
            row.append(input, remove);
            list.append(row);
            updateEquipmentControls();
            input.focus();
        });

        list?.addEventListener('click', function (event) {
            var remove = event.target.closest('[data-remove-in-house-equipment]');
            if (!remove || list.querySelectorAll('[data-in-house-equipment-row]').length === 1) return;
            remove.closest('[data-in-house-equipment-row]')?.remove();
            updateEquipmentControls();
        });

        updateEquipmentControls();
    });

    function getDeviceCurrentDate() {
        var now = new Date();
        var year = now.getFullYear();
        var month = String(now.getMonth() + 1).padStart(2, '0');
        var day = String(now.getDate()).padStart(2, '0');
        return year + '-' + month + '-' + day;
    }

    document.querySelectorAll('[data-schedule-range-form]').forEach(function (container) {
        var start = container.querySelector('[data-schedule-start]');
        var end = container.querySelector('[data-schedule-end]');

        function syncDeviceScheduleDates() {
            var deviceDate = getDeviceCurrentDate();
            if (end) {
                end.min = deviceDate;
                if (end.value && end.value < deviceDate) {
                    end.value = deviceDate;
                }
            }
            if (end && end.value && start) {
                start.value = end.value;
            } else if (start && !start.value) {
                start.value = deviceDate;
            }
        }

        syncDeviceScheduleDates();

        if (end) {
            end.addEventListener('change', function () {
                if (start && this.value) {
                    start.value = this.value;
                }
            });
            end.addEventListener('input', function () {
                if (start && this.value) {
                    start.value = this.value;
                }
            });
        }

        container.addEventListener('submit', function () {
            if (end && end.value && start) {
                start.value = end.value;
            }
        });
    });

    // Capture device date & time on In-House Inspection and Work Order completion submission
    document.querySelectorAll('[data-in-house-inspection-complete-form], [data-in-house-work-order-complete-form], form[action*="in-house/inspection-complete"], form[action*="in-house/work-order-complete"], form[action*="in-house/completion"]').forEach(function (form) {
        function applyInHouseDeviceTime() {
            var now = new Date();
            var pad = function (n) { return String(n).padStart(2, '0'); };
            var dateStr = now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' + pad(now.getDate());
            var timeStr = pad(now.getHours()) + ':' + pad(now.getMinutes()) + ':' + pad(now.getSeconds());

            var dateInput = form.querySelector('[name="device_date"]');
            if (!dateInput) {
                dateInput = document.createElement('input');
                dateInput.type = 'hidden';
                dateInput.name = 'device_date';
                form.appendChild(dateInput);
            }
            dateInput.value = dateStr;

            var timeInput = form.querySelector('[name="device_time"]');
            if (!timeInput) {
                timeInput = document.createElement('input');
                timeInput.type = 'hidden';
                timeInput.name = 'device_time';
                form.appendChild(timeInput);
            }
            timeInput.value = timeStr;

            var tsInput = form.querySelector('[name="device_timestamp"]');
            if (!tsInput) {
                tsInput = document.createElement('input');
                tsInput.type = 'hidden';
                tsInput.name = 'device_timestamp';
                form.appendChild(tsInput);
            }
            tsInput.value = dateStr + ' ' + timeStr;
        }

        form.addEventListener('submit', applyInHouseDeviceTime);
        var btn = form.querySelector('button[type="submit"]');
        if (btn) {
            btn.addEventListener('click', applyInHouseDeviceTime);
        }
    });
});
</script>
@endpush
@endif
