@php
    $equipmentPrefix = $equipmentPrefix ?? 'in_house';
    $rawEquipmentValues = old('in_house_equipment', $equipmentValues ?? []);
    $equipmentValues = collect($rawEquipmentValues)
        ->map(fn ($value) => trim((string) $value))
        ->filter()
        ->values();
    if ($equipmentValues->isEmpty()) {
        $equipmentValues = collect(['']);
    }
@endphp

<div class="form-field schedule-personnel-field" data-in-house-equipment-group data-max-equipment="5">
    <label>Equipment</label>
    <div class="in-house-personnel-list" data-in-house-equipment-list>
        @foreach($equipmentValues as $index => $equipment)
            <div class="in-house-personnel-row" data-in-house-equipment-row>
                <input id="{{ $equipmentPrefix }}_equipment_{{ $index + 1 }}" name="in_house_equipment[]" type="text" maxlength="100" value="{{ $equipment }}" placeholder="Equipment name">
                <button class="button personnel-remove-button" type="button" data-remove-in-house-equipment aria-label="Remove equipment">Remove</button>
            </div>
        @endforeach
    </div>
    @if($errors->has('in_house_equipment') || $errors->has('in_house_equipment.*'))
        <small class="stage-timing-error">{{ $errors->first('in_house_equipment') ?: $errors->first('in_house_equipment.*') }}</small>
    @endif
    <button class="button button-light personnel-add-button" type="button" data-add-in-house-equipment>+ Add equipment</button>
</div>

