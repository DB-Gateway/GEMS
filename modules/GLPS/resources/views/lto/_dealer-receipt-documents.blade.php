@php
    $isTransferredCustomerReceiving = $canHandleTransferredCustomerReceiving ?? false;
    $isCustomerReceivingOperator = auth()->user()->isDealers() || $isTransferredCustomerReceiving;
    $canPreviewCustomerReceipt = auth()->user()->isDealerPortalViewer() || $isTransferredCustomerReceiving;
    $dealerReceivingStep = collect($timelineSteps ?? [])->first(fn ($step) => array_key_exists('dealer_receipts', $step));
    $dealerReceiptConfirmation = auth()->user()?->isDealerPortalViewer()
        ? collect($dealerReceivingStep['dealer_receipts'] ?? [])->first(fn ($confirmation) => (int) $confirmation['record']->id === (int) $record->id)
        : null;
    if ($dealerReceiptConfirmation === null && auth()->user()?->isDealerPortalViewer() && $canViewDealerReceiptDocuments) {
        $dealerReceiptConfirmation = [
            'record' => $record,
            'can_confirm' => app(\App\Services\DealerReceiptWorkflow::class)->eligible($record, auth()->user())
                && strtolower(trim((string) auth()->user()->status)) === 'active',
            'can_receive_plate' => $record->canDealerReceivePhysicalPlate(),
        ];
    }
    if ($isTransferredCustomerReceiving) {
        $dealerReceiptConfirmation = ['record' => $record, 'can_confirm' => $canUploadDealerReceiptDocuments];
    }
    $receivingStages = app(\App\Services\DealerReceivingStage::class);
    $receiptStage = $transmittalStage ?? $receivingStages->resolve($record);
    $receiptStageState = $receivingStages->state($record, $receiptStage);
    $dealerReceiptSaved = $receivingStages->saved($record, $receiptStage);
    $receiptForm = $receivingStages->formForStage($record, $receiptStage);
    $receiptUndoLocked = false;
    $receivedBy = $receiptStageState['dealer_received_by'] ?? 'customer';
    $isFinancingReceipt = strtolower(trim((string) ($record->transmittal_type ?? ''))) === 'financing'
        || strtolower(trim((string) ($record->customerTransmittal?->type ?? ''))) === 'financing';
    $outstandingBalanceAmount = (float) ($record->outstanding_balance ?? 0);
    $crAcknowledgment = $record->dealerCrAcknowledgment();
    $hasRequiredDocs = $receivingStages->hasRequiredDocuments($record, $receiptStage);
    $receivingTimelineReady = ($twoStageTransmittal ?? $record->requiresTwoTransmittals())
        || $record->usesDocumentScopedTransmittal()
        || ($dealerReceivingStep['status'] ?? null) !== 'pending';
    $isPlateReceiptStage = ($transmittalStage ?? '') === 'plate';
    $isOriginalCrReceiptStage = ($transmittalStage ?? '') === 'original_cr';
    $isPlateOnlyReceipt = $record->hasDealerPlateOnlyReceipt();
    $documentScopedStageAvailable = $record->usesDocumentScopedTransmittal()
        ? (bool) ($selectedDealerStep['available'] ?? ($receiptForm?->isTransmitted() ?? false))
        : null;
    $dealerCanReceivePlateStage = $documentScopedStageAvailable !== null
        ? $documentScopedStageAvailable
        : $record->hasPhysicalPlateTransmitted();
    $canConfirmReceipt = (bool) ($dealerReceiptConfirmation['can_confirm'] ?? false)
        && $receivingTimelineReady
        && ($documentScopedStageAvailable !== null ? $documentScopedStageAvailable : (!$isPlateReceiptStage || $dealerCanReceivePlateStage));
    $canReceivePlate = $record->usesDocumentScopedTransmittal()
        ? (bool) ($receivingStages->stageItems($record, $receiptStage)['received_plate'] ?? false)
        : ((bool) ($dealerReceiptConfirmation['can_receive_plate'] ?? $record->canDealerReceivePhysicalPlate())
            && !in_array($transmittalStage ?? '', ['or_cr', 'original_cr'], true));
    $canAccessStep1 = (bool) $canUploadDealerReceiptDocuments
        && $receivingTimelineReady
        && ($documentScopedStageAvailable !== null ? $documentScopedStageAvailable : (!$isPlateReceiptStage || $dealerCanReceivePlateStage));
    $plateFollowUpUnlocked = $record->canConfirmFollowUpPhysicalPlateReceipt() && $canConfirmReceipt && $canAccessStep1
        && !in_array($transmittalStage ?? '', ['or_cr', 'original_cr'], true);
    $dealerStep1Locked = $isCustomerReceivingOperator && !$canAccessStep1;
    $dealerReceiptStep2Locked = $dealerStep1Locked || !$canAccessStep1 || !$canConfirmReceipt;
    $stageDocuments = $receivingStages->documents($record, $receiptStage);
    $authLetterDoc = $stageDocuments->firstWhere('document_type', $receivingStages->documentType(\App\Models\DealerReceiptDocument::AUTHORIZATION_LETTER, $receiptStage));
    $signedReceiptDoc = $stageDocuments->firstWhere('document_type', $receivingStages->documentType(\App\Models\DealerReceiptDocument::SIGNED_RECEIPT, $receiptStage));
    $hasAuthLetter = (bool) $authLetterDoc;
    $hasSignedReceipt = (bool) $signedReceiptDoc;
    $step1Complete = ($transmittalStage ?? '') === 'or_cr' ? $record->dealerOrCrReceiptComplete() : $record->dealerReceiptComplete();
    $step2Complete = $receivedBy === 'customer' || ($receivedBy === 'representative' && $hasAuthLetter);
    $step3Complete = $hasSignedReceipt;
    $checklistLocked = $dealerStep1Locked || !$canConfirmReceipt;
    $stageChecklistReadOnly = $isCustomerReceivingOperator && $record->usesDocumentScopedTransmittal();
    $dealerReceiptUnavailable = auth()->user()->can('upload-dealer-receipt-documents')
        && ! $canUploadDealerReceiptDocuments
        && $record->dealerReceiptDocuments->isEmpty()
        && ! $dealerReceiptConfirmation;
    $dealerReceiptLocked = $isCustomerReceivingOperator
        && ($dealerReceiptUnavailable || $dealerStep1Locked || ($dealerReceiptConfirmation && !$canConfirmReceipt));
    $embedRegistrationInDealerCard = $embedRegistrationInDealerCard ?? false;
    $showDealerReceiptCard = $canViewDealerReceiptDocuments
        && ($canUploadDealerReceiptDocuments || $record->dealerReceiptDocuments->isNotEmpty() || $dealerReceiptConfirmation || $dealerReceiptUnavailable || auth()->user()->isCentralAdmin());
    $dealerCardCanShowRegistrationInside = $showDealerReceiptCard && !$dealerReceiptUnavailable && !$dealerReceiptLocked;
    $isVehicleReceiptEligible = app(\App\Services\VehicleReceipt::class)->eligible($record);
    $transmittedDealerSteps = $record->usesDocumentScopedTransmittal()
        ? (($dealerTransmittalSteps ?? collect())->isNotEmpty() ? $dealerTransmittalSteps : $receivingStages->plannedSteps($record))
            ->filter(fn ($step) => ($step['stage'] ?? null) !== null && ($step['available'] ?? false))
            ->values()
        : collect();
    $legacyBothStagesTransmitted = !$record->usesDocumentScopedTransmittal()
        && ($twoStageTransmittal ?? $record->requiresTwoTransmittals())
        && !$isPlateOnlyReceipt
        && ($record->customerTransmittal?->isTransmitted() ?? false)
        && $record->hasPhysicalPlateTransmitted();
    if ($transmittedDealerSteps->count() > 1) {
        $receivingColumns = $transmittedDealerSteps->map(fn ($step) => [
            'stage' => $step['stage'],
            'title' => $step['title'],
            'step' => $step,
        ])->values()->all();
    } elseif ($legacyBothStagesTransmitted) {
        $receivingColumns = [
            ['stage' => 'or_cr', 'title' => 'OR/CR', 'step' => null],
            ['stage' => 'plate', 'title' => 'Physical Plate', 'step' => null],
        ];
    } else {
        $receivingColumns = [[
            'stage' => $receiptStage,
            'title' => $selectedDealerStep['title'] ?? null,
            'step' => $selectedDealerStep ?? null,
        ]];
    }
    $isParallelMultiStage = count($receivingColumns) > 1;
    $visibleReceivingColumnsCount = collect($receivingColumns)->filter(fn ($col) => !$receivingStages->saved($record, $col['stage']))->count();
    $columnRecipients = collect($receivingColumns)->map(fn ($col) => $receivingStages->state($record, $col['stage'])['dealer_received_by'] ?? 'customer');
    $defaultCombineRecipient = $isParallelMultiStage && $visibleReceivingColumnsCount > 1 && $columnRecipients->unique()->count() === 1;
    $anyDealerStageSaved = collect($receivingColumns)->contains(fn ($col) => $receivingStages->saved($record, $col['stage']));
    $allDealerStagesSaved = collect($receivingColumns)->every(fn ($col) => $receivingStages->saved($record, $col['stage']));

    $dealerPrintableTransmittals = ($isDealerOrCncViewer ?? false)
        ? collect($transmittalSection['printableTransmittals'] ?? [])
            ->filter(fn ($entry) => ($entry['form'] ?? null)?->isTransmitted() && filled($entry['form']->path))
            ->values()
            ->all()
        : [];
    $receivingColumnStages = collect($receivingColumns)->pluck('stage')->all();
    $dealerUploadedSignedReceipts = ($isDealerOrCncViewer ?? false)
        ? $record->dealerReceiptDocuments
            ->filter(fn ($doc) => str_ends_with((string) $doc->document_type, 'signed_receipt'))
            // Only surface an uploaded Transmittal to Customer once its stage's "Save Received Items" is done.
            ->filter(function ($doc) use ($receivingStages, $record, $receiptStage, $receivingColumnStages) {
                $docStage = match ((string) $doc->document_type) {
                    \App\Models\DealerReceiptDocument::PLATE_SIGNED_RECEIPT => 'plate',
                    \App\Models\DealerReceiptDocument::ORIGINAL_CR_SIGNED_RECEIPT => 'original_cr',
                    default => in_array('or_cr', $receivingColumnStages, true)
                        ? 'or_cr'
                        : (in_array('combined', $receivingColumnStages, true) ? 'combined' : (in_array($receiptStage, ['or_cr', 'combined'], true) ? $receiptStage : 'or_cr')),
                };

                return $receivingStages->saved($record, $docStage);
            })
            ->values()
        : collect();
@endphp
@php
    $orCrSourceImported = $record->wasImportedClosed();
    $orCrImportedDocs = $record->relationLoaded('importedRegistrationDocuments')
        ? $record->importedRegistrationDocuments
        : $record->importedRegistrationDocuments()->get();
    $orCrRfpDocs = ($primaryRfpItem ?? null)?->registrationDocuments ?? collect();
    $uploadedOrCrItems = collect([
        'official_receipt' => 'OR Copy',
        'certificate_of_registration' => 'CR Copy',
    ])->map(function (string $docLabel, string $docType) use ($orCrSourceImported, $orCrImportedDocs, $orCrRfpDocs, $record, $primaryRfp, $primaryRfpItem) {
        $doc = $orCrSourceImported
            ? ($orCrImportedDocs->firstWhere('document_type', $docType) ?? $orCrRfpDocs->firstWhere('document_type', $docType))
            : ($primaryRfpItem ? $orCrRfpDocs->firstWhere('document_type', $docType) : $orCrImportedDocs->firstWhere('document_type', $docType));
        if (!$doc) {
            return null;
        }
        $isImportedDoc = $doc instanceof \App\Models\ImportedRegistrationDocument;
        if (!$isImportedDoc && (!$primaryRfp || !$primaryRfpItem)) {
            return null;
        }
        $routePrefix = $isImportedDoc ? 'lto.imported-registration' : 'rfp.registration';
        $routeParams = $isImportedDoc ? [$record, $doc] : [$primaryRfp, $primaryRfpItem, $doc];

        return [
            'label' => $docLabel,
            'document' => $doc,
            'preview_url' => route($routePrefix.'.preview', $routeParams),
            'download_url' => route($routePrefix.'.download', $routeParams),
        ];
    })->filter()->values();
@endphp
@if($embedRegistrationInDealerCard && !empty($rfpSections[0]))
    <section class="table-card no-print" id="vehicle-registration-documents-section" style="margin-bottom: 16px; padding: 20px;">
        @if(!$dealerCardCanShowRegistrationInside && !empty($dealerPrintableTransmittals))
            <div class="dealer-receipt-documents-heading" data-dealer-receipt-heading style="margin-bottom: 12px; display:flex; align-items:center; justify-content:flex-end; gap:8px; flex-wrap:wrap;">
                @foreach($dealerPrintableTransmittals as $printableEntry)
                    <button type="button"
                            class="btn btn-primary btn-sm"
                            data-transmittal-document-open="{{ $printableEntry['modalId'] }}"
                            aria-haspopup="dialog"
                            aria-controls="{{ $printableEntry['modalId'] }}"
                            aria-expanded="{{ !empty($printableEntry['isPrintOpen']) ? 'true' : 'false' }}">
                        {{ $printableEntry['buttonLabel'] }}
                    </button>
                @endforeach
            </div>
        @endif
        @include('rfp._registration-documents', [
            ...$rfpSections[0],
            'embedded' => true,
            'hideRegistrationIdentityToggles' => true,
            'forceMinimizedIdentity' => true,
        ])
    </section>
@elseif($showDealerReceiptCard && !$dealerReceiptUnavailable && $uploadedOrCrItems->isNotEmpty())
    @php
        $dealerFallbackCsNo = filled($record->cs_no) ? mb_strtoupper((string) $record->cs_no, 'UTF-8') : 'not provided';
        $dealerHasPlate = (bool) $record->has_physical_plate;
        $dealerHasOrigCr = (bool) $record->has_original_cr;
    @endphp
    <section class="table-card no-print" id="vehicle-registration-documents-section" style="margin-bottom: 16px; padding: 20px;" aria-labelledby="dealer-fallback-registration-heading">
        <div class="rfp-section rfp-registration">
            <div class="rfp-section-body rfp-registration-heading">
                <div>
                    <h2 class="rfp-section-title" id="dealer-fallback-registration-heading">Vehicle registration documents</h2>
                </div>
            </div>
            <div class="rfp-registration-vehicles">
                <article class="rfp-registration-vehicle is-minimized" aria-labelledby="dealer-fallback-vehicle-heading-{{ $record->id }}">
                    <div class="rfp-registration-vehicle-heading">
                        <div>
                            <h3 id="dealer-fallback-vehicle-heading-{{ $record->id }}">Vehicle 1 <span>&middot; CS {{ $dealerFallbackCsNo }}</span></h3>
                        </div>
                    </div>
                    <div class="rfp-registration-files">
                        @foreach($uploadedOrCrItems as $orCrItem)
                            @php
                                $doc = $orCrItem['document'];
                                $docUploadedAt = $doc->updated_at ?? $doc->created_at;
                                $docTitle = $orCrItem['label'] === 'OR Copy' ? 'Official receipt (OR)' : 'Certificate of registration (CR)';
                            @endphp
                            <div class="rfp-registration-file has-document">
                                <div class="rfp-registration-file-heading">
                                    <strong>{{ $docTitle }}</strong>
                                    <span>Uploaded</span>
                                </div>
                                <div class="rfp-registration-file-row" data-registration-saved-file>
                                    <a class="rfp-registration-download lto-doc-preview-trigger" data-loading-skip
                                       href="{{ $orCrItem['preview_url'] }}"
                                       data-preview-url="{{ $orCrItem['preview_url'] }}"
                                       data-download-url="{{ $orCrItem['download_url'] }}"
                                       data-doc-title="{{ $docTitle }}"
                                       data-doc-vehicle="Vehicle 1 &bull; CS {{ $dealerFallbackCsNo }}"
                                       data-filename="{{ $doc->original_name }}"
                                       data-mime="{{ $doc->mime_type }}"
                                       data-audit="Uploaded by {{ $doc->uploadedBy?->name ?: 'LTO team' }}{{ $docUploadedAt ? ' on '.$docUploadedAt->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A').' PHT' : '' }}"
                                       aria-haspopup="dialog"
                                       aria-controls="lto-document-viewer-modal"
                                       title="Click to view {{ $doc->original_name }} in modal">
                                        <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="flex-shrink:0;color:#0284c7;"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                        <x-attachment-icon :filename="$doc->original_name" :mime="$doc->mime_type" />
                                        <span class="rfp-doc-filename-text">{{ $doc->original_name }}</span>
                                    </a>
                                    <a href="{{ $orCrItem['download_url'] }}" data-loading-skip
                                       class="rfp-direct-download-icon"
                                       title="Download {{ $doc->original_name }} directly"
                                       aria-label="Download {{ $doc->original_name }} directly">
                                        <svg width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                                    </a>
                                </div>
                                @if($docUploadedAt)
                                    <p class="rfp-hint">{{ $docUploadedAt->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A') }}</p>
                                @endif
                            </div>
                        @endforeach
                    </div>
                    <div class="rfp-registration-confirmations">
                        <div class="rfp-physical-plate-container" data-physical-plate-container data-loading-exempt>
                            <div class="rfp-physical-plate-question-row">
                                <div class="rfp-physical-plate-info">
                                    <span class="rfp-field-label">Physical Plate Available?</span>
                                </div>
                                <div class="physical-plate-actions">
                                    <button type="button" class="btn btn-primary btn-sm {{ $dealerHasPlate ? 'is-confirmed-yes' : '' }}" disabled>{{ $dealerHasPlate ? 'Yes' : 'Pending' }}</button>
                                </div>
                            </div>
                        </div>
                        <div class="rfp-physical-plate-container" data-original-cr-panel data-loading-exempt>
                            <div class="rfp-physical-plate-question-row">
                                <div class="rfp-physical-plate-info">
                                    <span class="rfp-field-label">Original CR Available?</span>
                                </div>
                                <div class="physical-plate-actions">
                                    <button type="button" class="btn btn-primary btn-sm {{ $dealerHasOrigCr ? 'is-confirmed-yes' : '' }}" disabled>{{ $dealerHasOrigCr ? 'Yes' : 'Pending' }}</button>
                                </div>
                            </div>
                        </div>
                    </div>
                </article>
            </div>
        </div>
    </section>
@endif
@if($showDealerReceiptCard)
    @pushOnce('styles', 'dealer-receipt-documents-styles')
        <link rel="stylesheet" href="{{ asset('css/dealer-receipt-documents.css') }}?v={{ filemtime(public_path('css/dealer-receipt-documents.css')) }}">
    @endPushOnce
    @pushOnce('scripts', 'dealer-receipt-documents-scripts')
        <script src="{{ asset('js/dealer-receipt-documents.js') }}?v={{ filemtime(public_path('js/dealer-receipt-documents.js')) }}" defer></script>
    @endPushOnce
    <section class="table-card dealer-receipt-documents no-print {{ $dealerReceiptUnavailable ? 'is-unavailable' : '' }} {{ $isCustomerReceivingOperator ? 'is-dealer-receipt' : '' }} {{ $dealerReceiptLocked ? 'is-receipt-locked' : '' }}" id="dealer-receipt-documents"
        @if($dealerReceiptUnavailable) aria-label="Transmittal to Customer" @else aria-labelledby="dealer-receipt-documents-title" @endif
        @if($dealerReceiptLocked) aria-describedby="dealer-receipt-lock-description" @endif
        data-record-id="{{ $record->id }}"
        data-recipient-update-url="{{ route('lto.receipt-recipient.update', $record) }}"
        data-received-by="{{ $receivedBy }}"
        data-has-required-docs="{{ $hasRequiredDocs ? 'true' : 'false' }}"
        data-saved="{{ $dealerReceiptSaved ? 'true' : 'false' }}"
        data-receipt-complete="{{ $record->dealerReceiptComplete() ? 'true' : 'false' }}"
        data-partial-complete="{{ $record->dealerReceiptPartiallyComplete() ? 'true' : 'false' }}"
        data-transmittal-stage="{{ $transmittalStage ?? 'combined' }}"
        data-requires-cr="{{ $record->dealerReceiptRequiresCr() ? 'true' : 'false' }}"
        data-document-scoped="{{ $record->usesDocumentScopedTransmittal() ? 'true' : 'false' }}"
        data-plate-only="{{ $isPlateOnlyReceipt ? 'true' : 'false' }}"
        data-financing="{{ $isFinancingReceipt ? 'true' : 'false' }}"
        data-outstanding-balance="{{ number_format($outstandingBalanceAmount, 2) }}"
        data-cr-acknowledge-url="{{ route('lto.cr-reminder.acknowledge', $record) }}"
        data-cr-reminder-message="{{ $record->dealerCrReminderMessage() }}"
        data-cr-acknowledgment="{{ $crAcknowledgment ? json_encode($crAcknowledgment) : '' }}"
        data-eligible="{{ $canUploadDealerReceiptDocuments ? 'true' : 'false' }}"
        data-can-confirm="{{ $canConfirmReceipt ? 'true' : 'false' }}"
        data-can-receive-plate="{{ $canReceivePlate ? 'true' : 'false' }}"
        data-plate-follow-up="{{ $plateFollowUpUnlocked ? 'true' : 'false' }}"
        data-step-1-locked="{{ $dealerStep1Locked ? 'true' : 'false' }}"
        @if(session('dealer_receipt_modal_warning')) data-modal-alert="{{ session('dealer_receipt_modal_warning') }}" @endif>

        @if($dealerReceiptUnavailable)
            <div class="dealer-receipt-unavailable-preview" aria-hidden="true">
                <div class="dealer-receipt-documents-heading">
                    <div>
                        <h3 class="vehicle-section-title" id="dealer-receipt-documents-title"></h3>
                    </div>
                </div>
                <div class="dealer-receipt-unavailable-grid">
                    <div class="dealer-receipt-unavailable-panel">
                        <div class="dealer-receipt-unavailable-panel-heading"><span></span><i></i></div>
                        <div class="dealer-receipt-unavailable-lines"><span></span><span></span><span></span></div>
                        <div class="dealer-receipt-unavailable-drop"><span></span><i></i></div>
                    </div>
                    <div class="dealer-receipt-unavailable-panel">
                        <div class="dealer-receipt-unavailable-panel-heading"><span></span><i></i></div>
                        <div class="dealer-receipt-unavailable-lines"><span></span><span></span><span></span></div>
                        <div class="dealer-receipt-unavailable-drop"><span></span><i></i></div>
                    </div>
                </div>
                <div class="dealer-receipt-unavailable-checklist">
                    <span></span><span></span><span></span>
                </div>
            </div>
            @unless($dealerReceiptLocked)
                <div class="dealer-receipt-unavailable-overlay" role="status">
                    <div class="dealer-receipt-unavailable-lock" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3"/><path d="M12 14v3"/></svg>
                    </div>
                    <h3>Receipt documents are locked</h3>
                    <p>Awaiting signed LTO transmittal.</p>
                </div>
            @endunless
        @else
        @if($dealerReceiptLocked)
            <div class="dealer-receipt-content" inert>
        @endif
        <div class="dealer-receipt-documents-heading" data-dealer-receipt-heading style="display:flex;align-items:center;justify-content:space-between;gap:12px 20px;flex-wrap:wrap;">
            <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
                <h3 class="vehicle-section-title" id="dealer-receipt-documents-title" style="margin:0;">Transmittals</h3>
                <button type="button" class="dealer-cr-acknowledged-badge" data-cr-acknowledged-badge
                    aria-label="View who acknowledged the Certificate of Registration reminder" aria-haspopup="dialog"
                    @if(!$crAcknowledgment) hidden @endif>Acknowledged</button>
            </div>
            <div class="dealer-receipt-print-btn-wrap" style="display:flex;align-items:center;justify-content:flex-end;gap:8px;flex-wrap:wrap;margin-left:auto;">
                @unless($isParallelMultiStage || $hasSignedReceipt)
                    @if($canPreviewCustomerReceipt && $isVehicleReceiptEligible)
                        @include('lto._receipt-button', ['receiptRecord' => $record, 'receiptIconOnly' => false, 'receiptDraftForm' => $isCustomerReceivingOperator && $dealerReceiptConfirmation ? 'dealer-receiving-form-'.$record->id : null])
                    @else
                        <button type="button" class="btn btn-primary btn-sm" disabled title="Receipt printing is available after the signed LTO transmittal is uploaded and registration is complete.">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6zM18 12h.01"/></svg>
                            <span>Print receipt</span>
                        </button>
                    @endif
                @endunless
                @foreach($dealerPrintableTransmittals as $printableEntry)
                    <button type="button"
                            class="btn btn-primary btn-sm"
                            data-transmittal-document-open="{{ $printableEntry['modalId'] }}"
                            aria-haspopup="dialog"
                            aria-controls="{{ $printableEntry['modalId'] }}"
                            aria-expanded="{{ !empty($printableEntry['isPrintOpen']) ? 'true' : 'false' }}">
                        {{ $printableEntry['buttonLabel'] }}
                    </button>
                @endforeach
                @foreach($dealerUploadedSignedReceipts as $uploadedReceiptDoc)
                    @php
                        $receiptBtnLabel = match (true) {
                            str_contains((string) $uploadedReceiptDoc->document_type, 'plate') => 'Transmittal to Customer (Plate)',
                            str_contains((string) $uploadedReceiptDoc->document_type, 'original_cr') => 'Transmittal to Customer (Original CR)',
                            $isParallelMultiStage => 'Transmittal to Customer (OR/CR)',
                            default => 'Transmittal to Customer',
                        };
                        $uploadedReceiptStage = match ((string) $uploadedReceiptDoc->document_type) {
                            \App\Models\DealerReceiptDocument::PLATE_SIGNED_RECEIPT => 'plate',
                            \App\Models\DealerReceiptDocument::ORIGINAL_CR_SIGNED_RECEIPT => 'original_cr',
                            default => in_array('or_cr', $receivingColumnStages, true)
                                ? 'or_cr'
                                : (in_array('combined', $receivingColumnStages, true) ? 'combined' : (in_array($receiptStage, ['or_cr', 'combined'], true) ? $receiptStage : 'or_cr')),
                        };
                        $uploadedReceiptUndoFormId = 'dealer-receipt-undo-form-'.$record->id.'-'.$uploadedReceiptStage;
                    @endphp
                    <a href="{{ route('lto.receipt-documents.preview', [$record, $uploadedReceiptDoc]) }}"
                       class="btn btn-primary btn-sm dealer-receipt-doc-preview-trigger"
                       data-preview-url="{{ route('lto.receipt-documents.preview', [$record, $uploadedReceiptDoc]) }}"
                       data-download-url="{{ route('lto.receipt-documents.download', [$record, $uploadedReceiptDoc]) }}"
                       data-doc-title="{{ $receiptBtnLabel }}"
                       data-filename="{{ $uploadedReceiptDoc->original_name }}"
                       data-mime="{{ $uploadedReceiptDoc->mime_type }}"
                       data-doc-vehicle="CS #{{ $record->cs_no }}"
                       data-audit="{{ $uploadedReceiptDoc->updated_at->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A') }}"
                       data-undo-form="{{ $uploadedReceiptUndoFormId }}"
                       data-loading-skip
                       aria-haspopup="dialog"
                       aria-controls="dealer-receipt-document-viewer-modal">
                        {{ $receiptBtnLabel }}
                    </a>
                @endforeach
            </div>
        </div>

        @if($errors->dealerReceiptDocuments->any())
            <div class="dealer-receipt-document-errors" role="alert">
                @foreach($errors->dealerReceiptDocuments->all() as $message)
                    <p>{{ $message }}</p>
                @endforeach
            </div>
        @endif
        @if($errors->dealerReceiptRecipient->any())
            <div class="dealer-receipt-document-errors" role="alert">
                @foreach($errors->dealerReceiptRecipient->all() as $message)
                    <p>{{ $message }}</p>
                @endforeach
            </div>
        @endif

        @if($isParallelMultiStage && $visibleReceivingColumnsCount > 1)
            @include('lto._dealer-combined-recipient-card')
        @endif
        <div @class(['dealer-receiving-columns-grid' => $isParallelMultiStage && $visibleReceivingColumnsCount > 1, 'is-combined-recipient' => $defaultCombineRecipient]) data-dealer-columns-container @if($isParallelMultiStage && $visibleReceivingColumnsCount > 1) data-default-combined-recipient="{{ $defaultCombineRecipient ? 'true' : 'false' }}" @endif @if($allDealerStagesSaved) hidden style="display:none;" @endif>
            @foreach($receivingColumns as $columnIndex => $column)
                @include('lto._dealer-receipt-stage-column', ['column' => $column, 'columnIndex' => $columnIndex])
            @endforeach
        </div>
        @if($dealerReceiptLocked)
            </div>
        @endif
        @endif
        @if($dealerReceiptLocked)
            <div class="dealer-receipt-lock-overlay" role="status">
                <div class="dealer-receipt-lock-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3"/><path d="M12 14v3"/></svg>
                </div>
                <p id="dealer-receipt-lock-description">{{ $record->usesDocumentScopedTransmittal() ? ($selectedDealerStep['blocker'] ?? 'Awaiting signed LTO transmittal.') : ($isPlateReceiptStage ? 'Awaiting signed Physical Plate transmittal.' : 'Awaiting completed LTO registration.') }}</p>
            </div>
        @endif
    </section>
    <dialog id="dealer-registration-notice-modal" class="gls-system-dialog dealer-registration-notice-modal" data-tone="warning" aria-labelledby="dealer-notice-title" aria-describedby="dealer-notice-message" style="display: none;">
        <div class="gls-system-dialog-content">
            <header class="gls-system-dialog-header">
                <span class="gls-system-dialog-icon" aria-hidden="true">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"></circle><path d="M12 8v4m0 4h.01"></path></svg>
                </span>
                <div class="gls-system-dialog-heading">
                    <p class="gls-system-dialog-brand">Gateway New Vehicle Registration System</p>
                    <h2 id="dealer-notice-title">Awaiting Transmittal</h2>
                </div>
                <button type="button" class="gls-system-dialog-close" data-dealer-notice-close aria-label="Close dialog">&times;</button>
            </header>
            <div class="gls-system-dialog-body">
                <p id="dealer-notice-message" data-dealer-notice-message>Awaiting signed LTO transmittal.</p>
            </div>
            <footer class="gls-system-dialog-actions">
                <button type="button" class="gls-system-dialog-button gls-system-dialog-primary" data-dealer-notice-close>OK</button>
            </footer>
        </div>
    </dialog>
    @if($canPreviewCustomerReceipt)
        <x-document-viewer context="dealer-receipt" />
    @endif
@endif
