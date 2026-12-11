@php
    $importBranchGroups = collect(\App\Support\VehicleBranches::entries())->groupBy('region');
@endphp
<section class="unified-import-requirements" aria-labelledby="importRequirementsTitle">
    <h4 id="importRequirementsTitle">Import requirements</h4>
    <ul>
        <li><strong>Minimum 5 vehicle records per import.</strong> Include records with different CS numbers, excluding the header and empty rows.</li>
        <li><strong>BRANCH and AREA REGION must match an approved preset.</strong> Brand is identified from BRANCH. If you include a BRAND column, it must match that branch.</li>
        <li><strong>STATUS accepts only “For Request” or “Closed”.</strong> Use this spelling and capitalization.</li>
        <li><strong>Closed vehicles require both the official receipt (OR) and certificate of registration (CR).</strong> Save each vehicle's document pair on the import review page before confirming the batch. They will be marked <strong>Imported as Registered</strong> and bypass RFP creation and supervisor approval. PDF, JPG, JPEG or PNG; maximum 10 MB per file.</li>
        <li>If any record is invalid, the entire upload fails and no records are saved. The error dialog shows the worksheet rows and hints to help you correct the file.</li>
    </ul>
    <details class="unified-import-presets" data-import-presets>
        <summary>View approved Brand, Branch and Area presets</summary>
        <div class="unified-import-preset-filters">
            <label for="importPresetBrand">Brand
                <select class="form-control" id="importPresetBrand" data-import-preset-brand>
                    <option value="">All brands</option>
                    @foreach(\App\Support\VehicleBranches::brands() as $importBrand)
                        <option value="{{ $importBrand }}">{{ \App\Support\VehicleBranches::brandLabel($importBrand) }}</option>
                    @endforeach
                </select>
            </label>
            <label for="importPresetArea">Area Region
                <select class="form-control" id="importPresetArea" data-import-preset-area>
                    <option value="">All areas</option>
                    @foreach($importBranchGroups->keys() as $importArea)
                        <option value="{{ $importArea }}">{{ $importArea }}</option>
                    @endforeach
                </select>
            </label>
        </div>
        <p class="unified-import-preset-count" data-import-preset-count aria-live="polite">{{ $importBranchGroups->flatten(1)->count() }} approved branches</p>
        <div class="unified-import-preset-list">
            @foreach($importBranchGroups as $importArea => $importBranches)
                <details data-import-preset-group>
                    <summary>{{ $importArea }}</summary>
                    <ul>
                        @foreach($importBranches as $importBranch)
                            <li data-import-preset-entry data-brand="{{ $importBranch['brand'] }}" data-area="{{ $importArea }}">{{ $importBranch['label'] }}</li>
                        @endforeach
                    </ul>
                </details>
            @endforeach
        </div>
        <p class="unified-import-preset-empty" data-import-preset-empty hidden>No approved branches match this brand and area. Change a filter to see available presets.</p>
    </details>
</section>
