<div class="fee-preset-controls">
    <div>
        <label for="{{ $formId }}Scope">Save rates for</label>
        <select name="scope" id="{{ $formId }}Scope" class="form-control" data-preset-scope>
            <option value="area" @selected($selectedPresetScope === 'area')>Area only</option>
            @if($user->isLTOAdmin())<option value="brand" @selected($selectedPresetScope === 'brand')>Brand only · all areas</option>@endif
            <option value="area_brand" @selected($selectedPresetScope === 'area_brand')>Area + Brand</option>
        </select>
    </div>
    @if($hasAreaSelector)
    <div>
        <label for="{{ $formId }}Area" data-preset-area-label>Area</label>
        <select id="{{ $formId }}Area" class="form-control" data-preset-area>
            @foreach(array_keys($displayedAreaRates) as $presetArea)
                <option value="{{ $presetArea }}" @selected($area === $presetArea)>{{ $presetArea }}</option>
            @endforeach
        </select>
    </div>
    @endif
    <div data-preset-brand-field @if($selectedPresetScope === 'area') hidden @endif>
        <label for="{{ $formId }}Brand">Brand</label>
        <select name="brand" id="{{ $formId }}Brand" class="form-control" data-preset-brand @disabled($selectedPresetScope === 'area') @required($selectedPresetScope !== 'area')>
            <option value="">Choose brand</option>
            @foreach($feePresetBrands as $presetBrand)
                <option value="{{ $presetBrand }}" @selected($selectedPresetBrand === $presetBrand)>{{ $presetBrand }}</option>
            @endforeach
        </select>
    </div>
    <div data-preset-branch-field @if($selectedPresetScope !== 'area_brand') hidden @endif>
        <label for="{{ $formId }}Branch">Branch</label>
        <select name="branch" id="{{ $formId }}Branch" class="form-control" data-preset-branch @disabled($selectedPresetScope !== 'area_brand')>
            <option value="">All branches in this area for this brand</option>
            @foreach($feePresetBranches as $presetBranch)
                <option value="{{ $presetBranch['branch'] }}" data-brand="{{ $presetBranch['brand'] }}" data-area="{{ $presetBranch['region'] }}" @selected($selectedPresetBranch === $presetBranch['branch'])>{{ $presetBranch['label'] }}</option>
            @endforeach
        </select>
    </div>
</div>
<p class="fee-preset-target" data-preset-target aria-live="polite"></p>
