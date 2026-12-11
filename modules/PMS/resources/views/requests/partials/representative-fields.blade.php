@php
    $representativeValues = collect($values ?? [])->filter(fn ($value) => trim((string) $value) !== '')->values();
    if ($representativeValues->isEmpty()) {
        $representativeValues = collect(['']);
    }
    $representativeMaximum = $max ?? 10;
    $representativeInputId = $inputId ?? 'representative';
@endphp

<div class="form-field representative-field" data-representative-group data-max-representatives="{{ $representativeMaximum }}" data-input-name="{{ $inputName }}[]" data-input-id="{{ $representativeInputId }}">
    <label>{{ $label ?? 'Representatives' }} <em>*</em></label>
    <div class="representative-list" data-representative-list>
        @foreach($representativeValues as $representative)
            <div class="representative-row" data-representative-row>
                <input id="{{ $representativeInputId }}_{{ $loop->iteration }}" name="{{ $inputName }}[]" type="text" value="{{ $representative }}" placeholder="Enter representative name" maxlength="255" required pattern=".*\S+.*" title="Please enter a representative name.">
                <button class="representative-remove" type="button" data-remove-representative aria-label="Remove representative" @disabled($representativeValues->count() === 1)>Remove</button>
            </div>
        @endforeach
    </div>
    @if($errors->has($inputName) || $errors->has($inputName . '.*'))
        <small class="stage-timing-error">{{ $errors->first($inputName) ?: $errors->first($inputName . '.*') }}</small>
    @endif
    <button class="button button-light representative-add" type="button" data-add-representative>+ Add Representative</button>
</div>
