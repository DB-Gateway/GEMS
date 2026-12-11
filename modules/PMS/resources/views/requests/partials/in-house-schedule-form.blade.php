@php
    $scheduleStage = $scheduleStage ?? 'inspection';
    $scheduleLabel = $scheduleLabel ?? 'Inspection';
    $scheduleStart = $scheduleStart ?? null;
    $scheduleEnd = $scheduleEnd ?? null;
    $scheduleEditable = $scheduleEditable ?? false;
    $scheduleKey = str_replace('-', '_', $scheduleStage);
    $hasSchedule = (bool) $scheduleStart && (bool) $scheduleEnd;
@endphp

<div class="in-house-schedule-block {{ $hasSchedule ? 'has-schedule' : '' }}">
    <div class="in-house-schedule-title">
        <div>
            <span class="schedule-kicker">{{ $propertyRequest->workflow_schedule_title }}</span>
            <strong>{{ $hasSchedule ? $scheduleStart->format('M d, Y').' — '.$scheduleEnd->format('M d, Y') : 'Schedule required' }}</strong>
        </div>
        @if($hasSchedule)
            <a class="button button-light schedule-print-button" style="color: #172b42 !important;" href="{{ route('requests.in-house.schedule-report', ['propertyRequest' => $propertyRequest, 'stage' => $scheduleStage]) }}" target="_blank" rel="noopener">View Schedule</a>
        @endif
    </div>

    @if($scheduleEditable)
        <style>
            @media (min-width: 781px) {
                .in-house-schedule-form { grid-template-columns: 1.2fr 1.2fr 1fr auto; }
            }
        </style>
        <form method="POST" action="{{ route('requests.in-house.schedule', [$propertyRequest, $scheduleStage]) }}" class="in-house-schedule-form" data-pm-confirm-form data-pm-password-required="false" data-pm-action="Submit {{ $scheduleLabel }} Schedule" data-schedule-range-form>
            @csrf @method('PATCH')
            @include('requests.partials.in-house-personnel-fields', [
                'personnelPrefix' => $scheduleKey,
                'personnelValues' => old('in_house_personnel', $propertyRequest->in_house_personnel ? $propertyRequest->in_house_personnel_list : []),
            ])
            @php
                $stageEquipment = $scheduleStage === 'work-order'
                    ? $propertyRequest->work_order_effective_equipment_list
                    : $propertyRequest->in_house_inspection_equipment_list;
            @endphp
            @include('requests.partials.in-house-equipment-fields', [
                'equipmentPrefix' => $scheduleKey,
                'equipmentValues' => old('in_house_equipment', $stageEquipment),
            ])
            <input type="hidden" id="{{ $scheduleKey }}_start_date" name="schedule_start_date" value="{{ old('schedule_start_date', $scheduleStart?->format('Y-m-d') ?? now()->format('Y-m-d')) }}" data-schedule-start>
            <div class="form-field">
                <label for="{{ $scheduleKey }}_end_date">Scheduled Date</label>
                <input id="{{ $scheduleKey }}_end_date" name="schedule_end_date" type="date" required value="{{ old('schedule_end_date', $scheduleEnd?->format('Y-m-d')) }}" data-schedule-end>
            </div>
            <button class="button button-primary" type="submit">{{ $buttonLabel ?? 'Submit Schedule' }}</button>
        </form>
    @elseif(!$hasSchedule)
        <p class="assignment-form-help">No {{ strtolower($scheduleLabel) }} date range was recorded.</p>
    @endif
</div>
