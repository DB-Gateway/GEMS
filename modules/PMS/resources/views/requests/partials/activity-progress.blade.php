@php($steps = $requestItem->activity_progress)
<div class="activity-progress {{ ($compact ?? false) ? 'activity-progress-compact' : '' }}" aria-label="Request activity progress">
    @foreach($steps as $step)
        @php($showStepRemarks = !empty($step['remarks']) && !($previousAssessmentRemarks ?? collect())->contains($step['remarks']))
        <div class="activity-progress-step progress-{{ $step['status'] }}" @if(!empty($step['completed_at'])) title="{{ $step['name'] }}: Completed on {{ $step['completed_at']->format('M d, Y h:i A') }}{{ $showStepRemarks ? ' — Remarks: ' . $step['remarks'] : '' }}" @endif>
            <span class="activity-progress-dot" aria-hidden="true"></span>
            <span class="activity-progress-name">{{ $step['name'] }}</span>
            <div class="activity-progress-meta">
                <span class="activity-progress-status">{{ $step['label'] }}</span>
                @if(!($compact ?? false) && $showStepRemarks)
                    <span class="activity-progress-remarks" style="display: block; font-size: 10px; color: #64748b; font-style: italic; max-width: 140px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;" title="{{ $step['remarks'] }}">{{ $step['remarks'] }}</span>
                @endif
                @if(!($compact ?? false) && !empty($step['age']) && ($step['age']['level'] ?? '') !== 'normal' && ($step['status'] ?? '') !== 'completed' && empty($step['age']['is_completed']) && ($requestItem->status ?? '') !== 'completed')
                    @include('requests.partials.activity-age-badge', ['age' => $step['age'], 'compact' => ($compact ?? false), 'hideNormal' => true, 'hideCompleted' => true])
                @endif
            </div>
        </div>
    @endforeach
</div>
