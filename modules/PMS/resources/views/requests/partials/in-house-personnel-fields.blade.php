@php
    $personnelPrefix = $personnelPrefix ?? 'in_house';
    $personnelValues = collect($personnelValues ?? $propertyRequest->in_house_personnel_list)
        ->map(fn ($value) => trim((string) $value))
        ->filter()
        ->values();
    if ($personnelValues->isEmpty()) {
        $personnelValues = collect(['']);
    }
@endphp

<div class="form-field schedule-personnel-field" data-in-house-personnel-group data-max-personnel="5">
    <label>Assigned Personnel</label>
    <div class="in-house-personnel-list" data-in-house-personnel-list>
        @foreach($personnelValues as $index => $personnel)
            <div class="in-house-personnel-row" data-in-house-personnel-row>
                <input id="{{ $personnelPrefix }}_personnel_{{ $index + 1 }}" name="in_house_personnel[]" type="text" maxlength="100" required value="{{ $personnel }}" placeholder="Enter representative name" @if($index === 0) data-in-house-required @endif>
                <button class="button personnel-remove-button" type="button" data-remove-in-house-personnel aria-label="Remove personnel">Remove</button>
            </div>
        @endforeach
    </div>
    <button class="button button-light personnel-add-button" type="button" data-add-in-house-personnel>+ Add personnel</button>
</div>
