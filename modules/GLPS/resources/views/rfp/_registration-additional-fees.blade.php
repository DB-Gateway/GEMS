@php
    $scheduleAdditionalFees = $scheduleAdditionalFees ?? $rfp->registrationAdditionalFeeItems();
@endphp
@if($scheduleAdditionalFees->isNotEmpty())
<div class="rfp-schedule-additional-fees" style="margin-top:14px;" aria-label="Additional registration fees">
    <h3 style="font-size:10px;margin:0 0 7px;">Additional Fees / Short Payment Particulars</h3>
    @include('rfp._short-payment-items', ['shortItems' => $scheduleAdditionalFees, 'additionalFeesOnly' => true, 'additionalFeesTotal' => $scheduleAdditionalFees->sum('amount')])
</div>
@endif
