@if($remarks && !($previousAssessmentRemarks ?? collect())->contains($remarks))
    <div class="in-house-remarks-text" style="margin-top: 8px;">
        <strong>{{ $remarksLabel ?? 'Remarks' }}:</strong> {{ $remarks }}
    </div>
@endif
