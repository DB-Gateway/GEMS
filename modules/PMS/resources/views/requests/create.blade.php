@extends('layouts.app')
@section('sidebar-version', date('YmdHis', filemtime(resource_path('views/requests/create.blade.php'))) . ' create.blade.php')

@section('title', 'Submit Request')

@section('content')

<form class="request-form panel form-panel" id="request-create-form" data-submit-lock="true" method="POST" action="{{ route('requests.store') }}" enctype="multipart/form-data">
    @csrf
    <input type="hidden" name="submission_token" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
    <div class="form-section">
        <h2>Submitted By</h2>
        <div class="form-grid two-col">
            <div class="form-field"><label for="name">Name <em>*</em></label><input id="name" name="name" value="{{ old('name') }}" required></div>
            <div class="form-field"><label for="designation">Designation <em>*</em></label><input id="designation" name="designation" value="{{ old('designation') }}" required></div>
        </div>
    </div>

    <div class="form-section">
        <h2>Branch Information</h2>
        <div class="form-grid three-col">
            <div class="readonly-field"><span>BRANCH</span><strong>{{ $currentDealer->dealer_brand }} - {{ $branch }}</strong></div>
            <div class="readonly-field"><span>AREA</span><strong>{{ $area }}</strong></div>
            <div class="form-field"><label>Request Date <em>*</em></label><input value="{{ today()->format('d/m/Y') }}" readonly></div>
        </div>
    </div>

    <div class="form-section">
        <div class="form-grid two-col">
            <div class="form-field"><label for="request_type">Type of Inspection Request <em>*</em></label>
                <select id="request_type" name="request_type" required>
                    <option value="">Select request type</option>
                    @foreach($types as $type)<option value="{{ $type }}" data-suggestion="{{ $remarkSuggestions[$type] ?? '' }}" @selected(old('request_type') === $type)>{{ $type }}</option>@endforeach
                </select>
            </div>
            <div class="form-field">
                <label for="priority">Priority Status <em>*</em></label>
                <select id="priority" name="priority" required>
                    <option value="regular" @selected(old('priority', 'regular') === 'regular')>Regular</option>
                    <option value="urgent" @selected(old('priority', 'regular') === 'urgent')>Urgent</option>
                </select>
            </div>
        </div>
    </div>

    <div class="form-section">
        <div class="form-field">
            <label for="description">Description <em>*</em> <span style="font-size: 11px; font-weight: normal; color: #64748b;">(Suggested remarks)</span></label>
            <textarea id="description" name="description" rows="7" data-request-description required>{{ old('description') }}</textarea>
        </div>
    </div>

    <div class="form-section no-border">
        <div class="form-field"><label for="attachments">Attachments <span class="attachment-limit">Optional · Up to 5 files, max 10 MB total</span></label>
            <div class="file-drop">
                <input id="attachments" name="attachments[]" type="file" accept=".jpg,.jpeg,.png,.webp,image/*,.pdf,application/pdf,.doc,.docx,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,.xls,.xlsx,.csv,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" multiple data-file-input data-max-files="5" data-max-total-mb="10">
            </div>
            <ul class="selected-file-list" data-file-list></ul>
            <div class="attachment-preview-grid" data-attachment-preview></div>
        </div>
    </div>

    <div class="form-actions"><a class="button button-light" href="{{ route('requests.index') }}">Cancel</a><button class="button button-primary" id="submit-request-btn" data-submit-btn type="submit">Submit Request</button></div>
</form>

@endsection
