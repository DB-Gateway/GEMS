@if($requestDisplayStatus === 'COMPLETED' || $requestDisplayStatus === 'Transmitted')
    <div class="rfp-registration-message is-success" role="status"><strong>COMPLETED TRANSMITTAL</strong></div>
@elseif($requestDisplayStatus === 'Partially Registered')
    <div class="rfp-registration-message" role="status"><strong>PARTIALLY REGISTERED</strong></div>
@elseif(\App\Services\LtoRequestWorkflow::isPendingTransmittalStatus($requestDisplayStatus))
    <div class="rfp-registration-message" role="status"><strong>{{ strtoupper($requestDisplayStatus) }}</strong></div>
@elseif(in_array($requestDisplayStatus, ['CLOSED', 'COMPLETED', 'REGISTERED'], true))
    <div class="rfp-registration-message is-success" role="status"><strong>Completed Registration</strong></div>
@endif
