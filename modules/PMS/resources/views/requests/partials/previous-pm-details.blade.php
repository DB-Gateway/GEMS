@if($propertyRequest->shouldShowPreviousAssessments())
@php
    $previousActivities = $previousActivities ?? $propertyRequest->previousActivityAssessments();
    $prevAssignLabel = $propertyRequest->effective_previous_assignment_type_label;
    $prevPriorityRemarks = $propertyRequest->effective_previous_priority_remarks;
    $prevAttachments = $previousActivities->flatMap(fn ($activity) => $activity['files'])
        ->concat($propertyRequest->previousPmAttachments())
        ->unique('id');
@endphp

<div class="previous-pm-section" style="margin: 16px 0 24px 0;">
    <button type="button"
            class="button button-outline previous-pm-toggle-btn"
            id="togglePreviousPmBtn"
            aria-expanded="false"
            aria-controls="previousPmContainer"
            style="display: inline-flex; align-items: center; gap: 8px; font-weight: 600; padding: 9px 18px; border: 1.5px solid #0284c7; color: #0369a1; background: #f0f9ff; border-radius: 8px; cursor: pointer; transition: all .15s ease-in-out; font-size: 13px; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex-shrink:0;">
            <polyline points="1 4 1 10 7 10"></polyline>
            <path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"></path>
        </svg>
        <span id="previousPmToggleText">View Previous Assessments</span>
        <span class="previous-pm-chevron" aria-hidden="true" style="margin-left: 4px; font-size: 11px; transition: transform .2s ease;">&#9660;</span>
    </button>

    <div id="previousPmContainer"
         class="panel workflow-card previous-pm-content-box"
         style="display: none; margin-top: 14px; border: 1.5px solid #bae6fd; border-left: 5px solid #0284c7; background: #f8fafc; border-radius: 10px; padding: 20px 22px; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);"
         aria-label="Previous Assessments">
        
        <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #e2e8f0; padding-bottom: 12px; margin-bottom: 16px;">
            <div style="display: flex; align-items: center; gap: 8px;">
                <span class="workflow-title-icon" aria-hidden="true" style="color: #0284c7; font-size: 18px;">&#8630;</span>
                <h3 style="margin: 0; font-size: 16px; font-weight: 700; color: #0f172a;">Previous Assessments</h3>
            </div>
            @if($prevAssignLabel)
                <span class="badge" style="background: #e0f2fe; color: #0369a1; border: 1px solid #7dd3fc; font-weight: 700; font-size: 12px; padding: 4px 12px; border-radius: 999px;">
                    Previous Assigning: {{ $prevAssignLabel }}
                </span>
            @endif
        </div>

        @if($prevPriorityRemarks)
            <div class="request-information-grid" style="margin-bottom: 14px;">
                <div class="request-information-row" style="margin-bottom: 8px;">
                    <span style="color: #64748b; font-weight: 600; font-size: 13px;">Previous Remarks (PM Manager)</span>
                    <strong style="font-weight: normal; color: #1e293b; font-size: 13px; line-height: 1.5; white-space: pre-wrap;">{{ $prevPriorityRemarks }}</strong>
                </div>
            </div>
        @endif

        @foreach($previousActivities as $activity)
            <div class="previous-assessment-activity" style="border-top: 1px solid #e2e8f0; padding-top: 14px; margin-top: 14px;">
                <h4>{{ $activity['label'] }} <span class="badge">{{ $activity['type_label'] }}</span></h4>
                <div class="workflow-detail-summary">
                    @if($activity['personnel'])
                        <div><span>Personnel / Representatives</span><strong>{{ str_replace('|', ', ', $activity['personnel']) }}</strong></div>
                    @endif
                    @if($activity['start_date'])
                        <div><span>Start Date</span><strong>{{ $activity['start_date']->format('M d, Y') }}{{ $activity['start_time'] ? ' at '.$activity['start_time'] : '' }}</strong></div>
                    @endif
                    @if($activity['end_date'])
                        <div><span>End Date</span><strong>{{ $activity['end_date']->format('M d, Y') }}{{ $activity['end_time'] ? ' at '.$activity['end_time'] : '' }}</strong></div>
                    @endif
                    @if($activity['equipment'])
                        <div><span>Equipment</span><strong>{{ is_array($activity['equipment']) ? implode(', ', $activity['equipment']) : str_replace('|', ', ', $activity['equipment']) }}</strong></div>
                    @endif
                    @if($activity['completed_at'])
                        <div><span>Completed</span><strong>{{ $activity['completed_at']->format('M d, Y h:i A') }}</strong></div>
                    @endif
                    @if($activity['remarks'])
                        <div><span>{{ $activity['type'] === 'in_house' ? 'Previous Remarks (PM Manager)' : 'Previous Remarks (Dial-A)' }}</span><strong style="white-space: pre-wrap;">{{ $activity['remarks'] }}</strong></div>
                    @endif
                </div>
            </div>
        @endforeach

        @if($prevAttachments->isNotEmpty())
            <div style="border-top: 1px solid #e2e8f0; padding-top: 14px; margin-top: 14px;">
                <span style="display: block; font-size: 12px; font-weight: 700; color: #475569; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 10px;">
                    Previous Activity Attachments ({{ $prevAttachments->count() }})
                </span>
                <div class="workflow-file-gallery compact-file-gallery">
                    @include('requests.partials.files', ['files' => $prevAttachments, 'gallery' => true, 'allowRemove' => false, 'showPreviousAssessmentFiles' => true, 'emptyMessage' => 'No previous attachments.'])
                </div>
            </div>
        @endif
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const btn = document.getElementById('togglePreviousPmBtn');
    const container = document.getElementById('previousPmContainer');
    const btnText = document.getElementById('previousPmToggleText');
    const chevron = btn ? btn.querySelector('.previous-pm-chevron') : null;

    if (btn && container) {
        btn.addEventListener('click', function () {
            const isHidden = container.style.display === 'none' || container.style.display === '';
            if (isHidden) {
                container.style.display = 'block';
                btn.setAttribute('aria-expanded', 'true');
                if (btnText) btnText.textContent = 'Hide Previous Assessments';
                if (chevron) chevron.style.transform = 'rotate(180deg)';
                btn.style.background = '#e0f2fe';
            } else {
                container.style.display = 'none';
                btn.setAttribute('aria-expanded', 'false');
                if (btnText) btnText.textContent = 'View Previous Assessments';
                if (chevron) chevron.style.transform = 'rotate(0deg)';
                btn.style.background = '#f0f9ff';
            }
        });
    }
});
</script>
@endif
