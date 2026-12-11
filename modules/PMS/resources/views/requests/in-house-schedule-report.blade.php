<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $propertyRequest->reference_no }} · {{ $propertyRequest->workflow_term }} Schedule</title>
    <style>
        :root { --ink: #12273d; --muted: #63778d; --line: #d8e1ea; --soft: #f4f7fa; --navy: #0b2742; --red: #d71938; --green: #1b7354; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #e9eef3; color: var(--ink); font: 12px/1.55 Arial, Helvetica, sans-serif; }
        .toolbar { position: sticky; top: 0; z-index: 5; display: flex; justify-content: flex-end; align-items: center; gap: 9px; padding: 11px max(18px, calc((100vw - 210mm) / 2)); background: #071c30; }
        .toolbar a, .toolbar button { display: inline-flex; align-items: center; justify-content: center; border: 0; border-radius: 5px; padding: 9px 15px; color: #ffffff !important; background: #526b82; font: 700 12px Arial, sans-serif; text-decoration: none !important; cursor: pointer; white-space: nowrap; }
        .toolbar button { background: var(--red); color: #ffffff !important; }
        .toolbar button:visited, .toolbar a:visited,
        .toolbar button:hover, .toolbar a:hover { color: #ffffff !important; }
        .toolbar button:disabled { opacity: 0.8; cursor: wait; color: #ffffff !important; }
        .toolbar button.is-submitting { cursor: wait !important; opacity: .78 !important; pointer-events: none !important; }
        @keyframes button-spin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
        .btn-spinner { display: inline-block; width: 13px; height: 13px; border: 2px solid rgba(255, 255, 255, 0.45); border-top-color: #ffffff; border-radius: 50%; animation: button-spin 0.75s linear infinite; margin-right: 7px; vertical-align: -1.5px; flex-shrink: 0; }
        .sheet { width: 210mm; min-height: 297mm; margin: 22px auto; padding: 10mm 14mm; background: #fff; box-shadow: 0 12px 40px rgba(17, 39, 61, .13); }
        .masthead { display: flex; align-items: center; justify-content: space-between; gap: 24px; padding-bottom: 5mm; border-bottom: 1px solid var(--line); }
        .brand { display: flex; align-items: center; gap: 12px; }
        .brand img { width: 14mm; height: 14mm; object-fit: contain; }
        .brand-name { color: var(--navy); font-size: 18px; font-weight: 800; letter-spacing: 1.2px; }
        .brand-name small { display: block; margin-top: 2px; color: var(--muted); font-size: 8px; font-weight: 700; letter-spacing: 1.5px; text-transform: uppercase; }
        .document-meta { text-align: right; }
        .document-meta span { display: block; color: var(--red); font-size: 9px; font-weight: 800; letter-spacing: 1.5px; text-transform: uppercase; }
        .document-meta strong { display: block; margin-top: 3px; color: var(--navy); font-size: 16px; }
        .document-meta small { color: var(--muted); }
        .title-block { position: relative; margin: 5mm 0 4mm; padding: 5mm 7mm; overflow: hidden; border-radius: 3px; color: #fff; background: var(--navy); }
        .title-block::after { content: ''; position: absolute; right: -18mm; top: -24mm; width: 64mm; height: 64mm; border: 13mm solid rgba(255,255,255,.055); border-radius: 50%; }
        .eyebrow { position: relative; z-index: 1; color: #f7a6b4; font-size: 9px; font-weight: 800; letter-spacing: 1.7px; text-transform: uppercase; }
        h1 { position: relative; z-index: 1; margin: 2px 0 4px; font-size: 24px; line-height: 1.15; }
        .title-block p { position: relative; z-index: 1; max-width: 125mm; margin: 0; color: #d8e4ef; }
        .recipient { display: grid; grid-template-columns: 32mm 1fr; margin-bottom: 5mm; border: 1px solid var(--line); border-radius: 3px; overflow: hidden; }
        .recipient-label { display: flex; align-items: center; padding: 5mm; color: #fff; background: var(--red); font-size: 9px; font-weight: 800; letter-spacing: 1px; text-transform: uppercase; }
        .recipient-value { padding: 3mm 5mm; background: #fff; }
        .recipient-value strong { display: block; font-size: 15px; }
        .recipient-value span { color: var(--muted); font-size: 10px; }
        .section-label { margin: 0 0 2.5mm; color: var(--navy); font-size: 9px; font-weight: 800; letter-spacing: 1.3px; text-transform: uppercase; }
        .facts { display: grid; grid-template-columns: 1.2fr 1fr 1fr; gap: 2.5mm; margin-bottom: 5mm; }
        .fact { min-height: 14mm; padding: 3mm; border: 1px solid var(--line); border-radius: 3px; background: var(--soft); }
        .fact span { display: block; margin-bottom: 2px; color: var(--muted); font-size: 8px; font-weight: 700; letter-spacing: .7px; text-transform: uppercase; }
        .fact strong { display: block; font-size: 11px; line-height: 1.35; overflow-wrap: anywhere; }
        .schedule-list { margin-bottom: 5mm; border-top: 2px solid var(--navy); }
        .schedule-row { display: grid; grid-template-columns: 13mm 42mm 1fr 28mm; align-items: center; min-height: 18mm; border-bottom: 1px solid var(--line); }
        .step { display: grid; place-items: center; width: 8mm; height: 8mm; color: #fff; border-radius: 50%; background: var(--navy); font-size: 10px; font-weight: 800; }
        .stage-name strong { display: block; color: var(--navy); font-size: 12px; }
        .stage-name span { color: var(--muted); font-size: 9px; }
        .stage-tools-inline { display: block; margin-top: 1.5mm; color: var(--navy); font-size: 8.5px; }
        .stage-tools-inline strong { color: var(--muted); text-transform: uppercase; font-size: 8px; font-weight: 800; letter-spacing: .5px; margin-right: 2px; }
        .date-range { display: flex; align-items: center; gap: 4mm; }
        .date { min-width: 34mm; }
        .date span { display: block; color: var(--muted); font-size: 8px; font-weight: 700; text-transform: uppercase; }
        .date strong { font-size: 11px; }
        .date-arrow { color: #9cadbc; font-size: 16px; }
        .status { justify-self: end; padding: 2px 7px; border: 1px solid #a9d5c4; border-radius: 12px; color: var(--green); background: #edf8f3; font-size: 8px; font-weight: 800; letter-spacing: .5px; text-transform: uppercase; }
        .status.pending { color: #8a6720; border-color: #ead9a8; background: #fff9e9; }
        .equipment-section { margin-bottom: 5mm; padding: 3.5mm 5mm; border-left: 3px solid var(--navy); background: var(--soft); border-radius: 0 3px 3px 0; }
        .equipment-grid { display: flex; flex-wrap: wrap; gap: 2.5mm; }
        .equipment-chip { display: inline-flex; align-items: center; gap: 4px; padding: 1.5mm 3.5mm; background: #fff; border: 1px solid var(--line); border-radius: 3px; }
        .equipment-chip .chip-num { display: inline-grid; place-items: center; width: 4mm; height: 4mm; border-radius: 50%; background: var(--navy); color: #fff; font-size: 8px; font-weight: 800; }
        .equipment-chip strong { color: var(--navy); font-size: 10px; font-weight: 700; }
        .equipment-empty { margin: 0; color: var(--muted); font-size: 9.5px; font-style: italic; }
        .work-scope { margin-bottom: 6mm; padding: 3.5mm 5mm; border-left: 3px solid var(--red); background: var(--soft); }
        .work-scope span { display: block; margin-bottom: 2mm; color: var(--muted); font-size: 8px; font-weight: 800; letter-spacing: .8px; text-transform: uppercase; }
        .work-scope p { margin: 0; white-space: pre-wrap; }
        .acknowledgement { margin-top: 7mm; }
        .acknowledgement p { margin: 0 0 9mm; color: var(--muted); font-size: 9px; }
        .signatures { display: grid; grid-template-columns: 1fr 1fr; gap: 18mm; }
        .signature { padding-top: 3mm; border-top: 1px solid #67798b; }
        .signature strong { display: block; font-size: 10px; }
        .signature span { color: var(--muted); font-size: 8px; }
        footer { display: flex; justify-content: space-between; gap: 12mm; margin-top: 8mm; padding-top: 3mm; border-top: 1px solid var(--line); color: var(--muted); font-size: 8px; }
        footer strong { color: var(--navy); }
        @page { size: A4 portrait; margin: 0; }
        @media print {
            body { background: #fff; print-color-adjust: exact; -webkit-print-color-adjust: exact; }
            .toolbar { display: none !important; }
            .sheet { width: 210mm; min-height: 297mm; margin: 0; box-shadow: none; page-break-after: avoid; }
        }
        @media screen and (max-width: 820px) {
            .sheet { width: 100%; min-height: 0; margin: 0; padding: 24px; }
            .facts { grid-template-columns: 1fr; }
            .schedule-row { grid-template-columns: 34px 1fr; padding: 13px 0; }
            .date-range, .status { grid-column: 2; justify-self: start; margin-top: 6px; }
        }
        .pdf-status { color: #94a3b8; font-size: 11px; margin-right: auto; padding: 8px 12px; align-self: center; }
        body.is-generating-pdf { background: #fff; }
        body.is-generating-pdf .sheet { margin: 0 !important; box-shadow: none !important; }
    </style>
</head>
<body>
    @php
        $requestedStage = $stage ?? request('stage');

        $stages = [];

        // 1. Inspection stage:
        // Shows in the print PDF first. Start date gets the submitted schedule date.
        // End date displays "To be completed" until "Inspection Completed" is clicked.
        if ($propertyRequest->in_house_inspection_start_date) {
            $inspectionStart = $propertyRequest->in_house_inspection_start_date;
            $inspectionCompletedAt = $propertyRequest->in_house_inspection_completed_at;

            $formattedStart = $inspectionStart->format('M d, Y');
            $formattedEnd = $inspectionCompletedAt
                ? $inspectionCompletedAt->format('M d, Y · h:i A')
                : 'To be completed';

            $stages[] = [
                'step' => 1,
                'stage' => 'inspection',
                'label' => 'Inspection',
                'description' => 'Site review and scope validation',
                'formatted_start' => $formattedStart,
                'formatted_end' => $formattedEnd,
                'status' => $inspectionCompletedAt ? 'Completed' : 'Scheduled',
                'is_pending' => false,
                'equipment' => $propertyRequest->in_house_inspection_equipment_list,
            ];
        }

        // 2. Work Order stage:
        // Only show Work Order if it has been submitted AND is printed from the scheduled Work Order print PDF button.
        // End date displays "To be completed" until "Work Completed" is clicked.
        $hasWorkOrderSchedule = (bool) $propertyRequest->in_house_work_order_start_date;
        $isWorkOrderPrint = $requestedStage === 'work-order' || (! $requestedStage && $hasWorkOrderSchedule);

        if ($hasWorkOrderSchedule && $isWorkOrderPrint && $requestedStage !== 'inspection') {
            $woStart = $propertyRequest->in_house_work_order_start_date;
            $woCompletedAt = $propertyRequest->in_house_work_order_completed_at ?? $propertyRequest->in_house_work_order_at;

            $formattedWoStart = $woStart?->format('M d, Y') ?? 'To be completed';
            $formattedWoEnd = $woCompletedAt
                ? $woCompletedAt->format('M d, Y · h:i A')
                : 'To be completed';

            $stages[] = [
                'step' => count($stages) + 1,
                'stage' => 'work-order',
                'label' => 'Work Order',
                'description' => 'Execution of approved maintenance work',
                'formatted_start' => $formattedWoStart,
                'formatted_end' => $formattedWoEnd,
                'status' => $woCompletedAt ? 'Completed' : 'Scheduled',
                'is_pending' => false,
                'equipment' => $propertyRequest->work_order_effective_equipment_list,
            ];
        }

        // Determine the specific activity label and tools for the report
        $isWorkOrderSpecific = $requestedStage === 'work-order';
        $isInspectionSpecific = $requestedStage === 'inspection';

        $currentActivityLabel = $isWorkOrderSpecific ? 'Work Order' : 'Inspection';
        if (! $isWorkOrderSpecific && ! $isInspectionSpecific && $hasWorkOrderSchedule) {
            $currentActivityLabel = 'Work Order';
        }

        $currentActivityEquipment = $currentActivityLabel === 'Work Order'
            ? $propertyRequest->work_order_effective_equipment_list
            : $propertyRequest->in_house_inspection_equipment_list;
    @endphp

    <nav class="toolbar" aria-label="Report actions">
        <span id="pdf-status" class="pdf-status"></span>
        <a href="{{ route('requests.show', $propertyRequest) }}#step-{{ $currentActivityLabel === 'Work Order' ? 'work-order' : 'inspection' }}" style="color: #ffffff !important;">Back to Request</a>
        <button type="button" id="download-pdf-btn" data-default-text="Download PDF" onclick="downloadPdf()" style="color: #ffffff !important;">Download PDF</button>
    </nav>

    <main class="sheet">
        <header class="masthead">
            <div class="brand">
                <img src="{{ asset('images/Gateway_logo_circle.png') }}" alt="Gateway logo">
                <div class="brand-name">GATEWAY<small>Property Management System</small></div>
            </div>
            <div class="document-meta">
                <span>Controlled document</span>
                <strong>{{ $propertyRequest->reference_no }}</strong>
                <small>Issued {{ now()->format('F d, Y · h:i A') }}</small>
            </div>
        </header>

        <section class="title-block">
            <span class="eyebrow">Operations · {{ $propertyRequest->workflow_term }} assignment · {{ $currentActivityLabel }} Schedule</span>
            <h1>Maintenance Schedule Report</h1>
            <p>Official work program for {{ strtolower($currentActivityLabel) }} execution and site coordination. Please coordinate access and report any schedule risk to the Property Management team.</p>
        </section>

        <section class="recipient">
            <div class="recipient-label">Prepared for</div>
            <div class="recipient-value">
                <strong>{{ implode(', ', $propertyRequest->in_house_personnel_list) }}</strong>
                <span>Assigned service personnel / {{ $propertyRequest->isOthers() ? $propertyRequest->workflow_term : 'maintenance team' }}</span>
            </div>
        </section>

        <h2 class="section-label">Request information</h2>
        <section class="facts">
            <div class="fact"><span>Dealer / Site</span><strong>{{ $propertyRequest->display_dealer_name }}</strong></div>
            <div class="fact"><span>Branch</span><strong>{{ $propertyRequest->display_branch ?: '—' }}</strong></div>
            <div class="fact"><span>Area</span><strong>{{ $propertyRequest->area ?: '—' }}</strong></div>
            <div class="fact"><span>Request Type</span><strong>{{ $propertyRequest->request_type }}</strong></div>
            <div class="fact"><span>Priority</span><strong>{{ $propertyRequest->priority_label }}</strong></div>
            <div class="fact"><span>Requested By</span><strong>{{ $propertyRequest->submitter_name }}</strong></div>
        </section>

        <h2 class="section-label">Approved work schedule</h2>
        <section class="schedule-list">
            @foreach($stages as $stageItem)
                <div class="schedule-row">
                    <span class="step">{{ $stageItem['step'] }}</span>
                    <div class="stage-name">
                        <strong>{{ $stageItem['label'] }}</strong>
                        <span>{{ $stageItem['description'] }}</span>
                        @if(!empty($stageItem['equipment']))
                            <span class="stage-tools-inline"><strong>Tools:</strong> {{ implode(', ', $stageItem['equipment']) }}</span>
                        @endif
                    </div>
                    <div class="date-range">
                        <div class="date"><span>Start</span><strong>{{ $stageItem['formatted_start'] }}</strong></div>
                        <span class="date-arrow">→</span>
                        <div class="date"><span>End</span><strong>{{ $stageItem['formatted_end'] }}</strong></div>
                    </div>
                    <span class="status {{ $stageItem['is_pending'] ? 'pending' : '' }}">{{ $stageItem['status'] }}</span>
                </div>
            @endforeach
        </section>

        <h2 class="section-label">Required Equipment & Tools ({{ $currentActivityLabel }})</h2>
        <section class="equipment-section">
            @if(!empty($currentActivityEquipment))
                <div class="equipment-grid">
                    @foreach($currentActivityEquipment as $toolIndex => $tool)
                        <div class="equipment-chip">
                            <span class="chip-num">{{ $toolIndex + 1 }}</span>
                            <strong>{{ $tool }}</strong>
                        </div>
                    @endforeach
                </div>
            @else
                <p class="equipment-empty">No specific tools or equipment recorded for {{ strtolower($currentActivityLabel) }}.</p>
            @endif
        </section>

        <section class="work-scope">
            <span>Request / Work scope</span>
            <p>{{ \Illuminate\Support\Str::limit($propertyRequest->in_house_work_order ?: $propertyRequest->description, 650) }}</p>
        </section>

        <section class="acknowledgement">
            <h2 class="section-label">Schedule acknowledgement</h2>
            <p>By signing below, the assigned personnel acknowledges receipt of this schedule and will coordinate any changes with the PM team before work begins.</p>
            <div class="signatures">
                <div class="signature"><strong>Prepared / Authorized by</strong><span>{{ $propertyRequest->assignment_by_label ?: 'Property Management' }} · Date</span></div>
                <div class="signature"><strong>Received by</strong><span>{{ implode(', ', $propertyRequest->in_house_personnel_list) }} · Signature / Date</span></div>
            </div>
        </section>

        <footer>
            <span><strong>Gateway Property Management System</strong><br>This report is valid for the request and revision shown above.</span>
            <span>Reference {{ $propertyRequest->reference_no }}<br>Page 1 of 1</span>
        </footer>
    </main>

    <script src="{{ asset('js/html2pdf.bundle.min.js') }}"></script>
    <script src="{{ asset('js/pdf-export.js') }}"></script>
    <script>
        function downloadPdf() {
            window.PMS_PDF.download({
                element: document.querySelector('.sheet'),
                filename: 'Maintenance-Schedule-{{ Str::slug($currentActivityLabel) }}-{{ $propertyRequest->reference_no }}.pdf',
                orientation: 'portrait',
                margin: 0,
                buttonId: 'download-pdf-btn',
                statusId: 'pdf-status'
            });
        }

    </script>
</body>
</html>

