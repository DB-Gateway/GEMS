@php
    $age = $age ?? null;
    $compact = $compact ?? false;
    $hideNormal = $hideNormal ?? false;
    $hideCompleted = $hideCompleted ?? false;
@endphp
@if(!empty($age) && ($age['is_started'] || $age['is_completed']) && (!$hideNormal || ($age['level'] ?? '') !== 'normal') && (!$hideCompleted || empty($age['is_completed'])))
    <span class="activity-age-badge activity-age-{{ $age['level'] }} {{ $compact ? 'activity-age-compact' : '' }}"
          title="Activity Duration: {{ $age['label'] }}{{ $age['is_completed'] ? ' (Completed - Age Frozen)' : ' (On-going)' }}"
          aria-label="Activity Age: {{ $age['label'] }}">
        @if($age['level'] === 'danger')
            {{-- 2+ days: Red indicator & Danger Alert Icon --}}
            <span class="activity-age-indicator indicator-red" aria-hidden="true"></span>
            <svg class="activity-age-icon" viewBox="0 0 20 20" fill="currentColor" width="12" height="12" aria-hidden="true">
                <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7 4a1 1 0 11-2 0 1 1 0 012 0zm-1-9a1 1 0 00-1 1v4a1 1 0 102 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/>
            </svg>
        @elseif($age['level'] === 'warning')
            {{-- 1 day: Yellow indicator & Caution Triangle Icon --}}
            <span class="activity-age-indicator indicator-yellow" aria-hidden="true"></span>
            <svg class="activity-age-icon" viewBox="0 0 20 20" fill="currentColor" width="12" height="12" aria-hidden="true">
                <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/>
            </svg>
        @else
            {{-- 0 days: Normal --}}
            <span class="activity-age-indicator indicator-normal" aria-hidden="true"></span>
            <svg class="activity-age-icon" viewBox="0 0 20 20" fill="currentColor" width="12" height="12" aria-hidden="true">
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm1-12a1 1 0 10-2 0v4a1 1 0 00.293.707l2.828 2.829a1 1 0 101.415-1.415L11 9.586V6z" clip-rule="evenodd"/>
            </svg>
        @endif
        <span class="activity-age-text">{{ $age['label'] }}</span>
    </span>
@endif
