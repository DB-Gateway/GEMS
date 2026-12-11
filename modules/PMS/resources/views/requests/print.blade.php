<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Requests Summary · Gateway PMS</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; color: #172b42; font: 10px Arial, sans-serif; background: #eef2f6; }
        .print-actions { position: sticky; top: 0; z-index: 2; display: flex; justify-content: flex-end; align-items: center; gap: 8px; padding: 10px; background: #061a2a; }
        .pdf-status { color: #94a3b8; font-size: 11px; margin-right: auto; padding: 8px 12px; }
        .print-actions button, .print-actions a { display: inline-flex; align-items: center; justify-content: center; padding: 9px 15px; border: 0; border-radius: 5px; color: #ffffff !important; background: #2463ff; font: 700 12px Arial, sans-serif; text-decoration: none !important; cursor: pointer; white-space: nowrap; }
        .print-actions a { background: #526b85; color: #ffffff !important; }
        .print-actions button:visited, .print-actions a:visited,
        .print-actions button:hover, .print-actions a:hover { color: #ffffff !important; }
        .print-actions button:disabled { opacity: 0.8; cursor: wait; color: #ffffff !important; }
        .print-actions button.is-submitting { cursor: wait !important; opacity: .78 !important; pointer-events: none !important; }
        @keyframes button-spin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
        .btn-spinner { display: inline-block; width: 13px; height: 13px; border: 2px solid rgba(255, 255, 255, 0.45); border-top-color: #ffffff; border-radius: 50%; animation: button-spin 0.75s linear infinite; margin-right: 7px; vertical-align: -1.5px; flex-shrink: 0; }
        .requests-page { width: min(100%, 1400px); min-height: 100vh; margin: 0 auto; padding: 28px; background: #fff; }
        .requests-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 24px; padding-bottom: 16px; border-bottom: 3px solid #ef1838; }
        .brand-wordmark { width: auto; max-width: 135px; height: 24px; object-fit: contain; filter: brightness(0); }
        .brand-subtitle { margin-top: 4px; color: #607895; font-size: 8px; font-weight: bold; letter-spacing: 1px; }
        .requests-title { text-align: right; }
        .requests-title h1 { margin: 0 0 4px; color: #061a2a; font-size: 21px; }
        .requests-title p { margin: 2px 0; color: #61748b; font-size: 9px; }
        .filters { margin: 16px 0 12px; padding: 9px 11px; color: #4d647e; border: 1px solid #dbe4ee; background: #f8fafc; }
        .filters span + span::before { content: " · "; color: #9aa9ba; }
        .filters strong { color: #172b42; }
        .result-count { margin: 0 0 10px; color: #607895; font-size: 9.5px; }
        table { width: 100%; border-collapse: collapse; }
        th { padding: 7px 6px; color: #fff; background: #102e4c; font-size: 7.5px; letter-spacing: .25px; text-align: left; text-transform: uppercase; }
        td { padding: 7px 6px; border: 1px solid #dce5ef; vertical-align: top; line-height: 1.35; font-size: 9px; }
        tbody tr:nth-child(even) { background: #f8fafc; }
        .number { width: 90px; font-weight: bold; color: #0f172a; }
        .badge { display: inline-block; padding: 2px 5px; border-radius: 3px; font-size: 7.5px; font-weight: bold; text-transform: uppercase; }
        .badge-urgent { background: #fde8eb; color: #d71938; }
        .badge-regular { background: #e8f0fe; color: #1a56db; }
        .badge-done { background: #e6f7ec; color: #0f8541; }
        .badge-pending { background: #fef3c7; color: #b45309; }
        .empty { padding: 24px; text-align: center; color: #61748b; }
        .footer { display: flex; justify-content: space-between; margin-top: 14px; padding-top: 9px; color: #6a7f98; border-top: 1px solid #dce5ef; font-size: 8px; }
        .image-attachment-page { width: min(100%, 210mm); min-height: 297mm; margin: 28px auto 0; padding: 16mm; display: flex; flex-direction: column; justify-content: space-between; background: #fff; page-break-before: always; break-before: page; page-break-inside: avoid; break-inside: avoid; }
        .image-attachment-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 24px; padding-bottom: 16px; border-bottom: 3px solid #ef1838; }
        .image-attachment-title { text-align: right; }
        .image-attachment-title h2 { margin: 0 0 4px; color: #061a2a; font-size: 17px; }
        .image-attachment-title p { margin: 2px 0; color: #61748b; font-size: 9px; }
        .image-attachment-content { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 16px; padding: 18px 0; text-align: center; }
        .image-attachment-content img { display: block; max-width: 100%; max-height: 205mm; width: auto; height: auto; object-fit: contain; border: 1px solid #c8d5e2; }
        .image-attachment-name { margin: 0; color: #172b42; font-size: 12px; font-weight: 700; overflow-wrap: anywhere; }
        @if(request()->boolean('request_summary'))
            .requests-page { width: min(100%, 210mm); min-height: 297mm; padding: 16mm; }
            thead { display: none; }
            tbody { display: block; }
            tbody tr { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); margin-bottom: 8px; border: 1px solid #dce5ef; break-inside: avoid; }
            td { min-width: 0; display: block; padding: 7px 9px; border: 0; border-bottom: 1px solid #edf1f5; overflow-wrap: anywhere; }
            td::before { content: attr(data-label); display: block; margin-bottom: 3px; color: #607895; font-size: 7px; font-weight: bold; text-transform: uppercase; }
            .number { grid-column: 1 / -1; width: auto; background: #f2f6fa; font-size: 12px; }
            .image-attachment-content img { max-height: 205mm; }
            @page { size: A4 portrait; margin: 8mm; }
            @media print {
                body { background: #fff; }
                .print-actions { display: none; }
                .requests-page { width: 100%; min-height: auto; margin: 0; padding: 0; }
                .image-attachment-page { width: 100%; height: 277mm; min-height: 277mm; max-height: 277mm; margin: 0; padding: 0; }
                thead { display: none; }
                tbody tr { break-inside: avoid; }
            }
            body.is-generating-pdf .requests-page, body.is-generating-pdf .image-attachment-page { width: 100% !important; max-width: 100% !important; margin: 0 !important; box-shadow: none !important; }
        @else
            @page { size: A4 landscape; margin: 9mm; }
            @media print {
                body { background: #fff; }
                .print-actions { display: none; }
                .requests-page { width: 100%; min-height: auto; margin: 0; padding: 0; }
                thead { display: table-header-group; }
                tr { break-inside: avoid; }
            }
            body.is-generating-pdf { background: #fff; }
            body.is-generating-pdf .requests-page { width: 100% !important; max-width: 100% !important; margin: 0 !important; box-shadow: none !important; }
        @endif
    </style>
</head>
<body>
    <div class="print-actions">
        <span id="pdf-status" class="pdf-status"></span>
        <a href="{{ route('requests.index', request()->except('download')) }}" style="color: #ffffff !important;">Back to Requests</a>
        <button type="button" id="download-pdf-btn" data-default-text="Download PDF" onclick="downloadPdf()" style="color: #ffffff !important;">Download PDF</button>
    </div>

    @php
        $imageAttachments = request()->boolean('request_summary') ? $records->flatMap(function ($item) {
            return $item->attachments
                ->filter(fn ($file) => $file->isImage())
                ->map(fn ($file) => [
                    'request' => $item,
                    'file' => $file,
                    'category' => match ($file->category) {
                        'request' => 'Request Attachment',
                        'inspection', 'in_house_inspection' => 'Inspection Attachment',
                        'work_order', 'in_house_work_order' => 'Work Order Attachment',
                        'service_report' => 'Service Report Attachment',
                        'in_house_completion' => 'Completion Report Attachment',
                        default => 'Request Attachment',
                    },
                ]);
            }) : collect();
    @endphp

    <div id="report-export-container">
    <main class="requests-page">
        <header class="requests-head">
            <div>
                <img class="brand-wordmark" src="{{ asset('images/no-bg-gateway-logo.png') }}" alt="Gateway">
                <div class="brand-subtitle">PROPERTY MANAGEMENT SYSTEM</div>
            </div>
            <div class="requests-title">
                <h1>{{ $user->isDealer() ? 'My Requests Summary' : 'Requests Operations Summary' }}</h1>
                <p>Generated on {{ now()->format('F d, Y · h:i A') }} by {{ $user->name }} ({{ $user->role_label }})</p>
            </div>
        </header>

        @if(!empty($activeFilters))
            <div class="filters">
                @foreach($activeFilters as $label => $value)
                    <span><strong>{{ $label }}:</strong> {{ $value }}</span>
                @endforeach
            </div>
        @endif

        <p class="result-count">{{ number_format($records->count()) }} matching {{ Str::plural('request', $records->count()) }}</p>

        <table>
            <thead>
                <tr>
                    <th class="number">Ticket No.</th>
                    <th>Request Submitted Date</th>
                    <th>Dealer / Site</th>
                    <th>Branch / Area</th>
                    <th>Repair Category</th>
                    <th>Assigned To</th>
                    <th>Priority</th>
                    <th>Stage & Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse($records as $item)
                    <tr>
                        <td class="number" data-label="Ticket No.">{{ $item->reference_no }}</td>
                        <td data-label="Request Submitted Date">{{ $item->created_at->format('M d, Y') }}</td>
                        <td data-label="Dealer / Site">
                            <strong>{{ $item->display_dealer_name }}</strong>
                        </td>
                        <td data-label="Branch / Area">{{ $item->display_branch }}{{ $item->area ? ' · '.$item->area : '' }}</td>
                        <td data-label="Repair Category">{{ $item->request_type }}</td>
                        <td data-label="Assigned To">
                            @if($item->isOthers())
                                <small>{{ $item->assignment_label }} · {{ $item->in_house_completion_by_label }}</small>
                            @elseif($item->isInHouse())
                                <small>In house · {{ $item->in_house_completion_by_label }}</small>
                            @else
                                <small>{{ $item->assignedSupport?->name ?? 'Unassigned' }}</small>
                            @endif
                        </td>
                        <td data-label="Priority">
                            <span class="badge {{ $item->priority === 'urgent' ? 'badge-urgent' : 'badge-regular' }}">
                                {{ $item->priority_label }}
                            </span>
                        </td>
                        <td data-label="Stage &amp; Status">
                            <span class="badge {{ $item->status === 'completed' ? 'badge-done' : 'badge-pending' }}">
                                {{ $item->status_label }}
                            </span>
                            @if($item->current_activity_label)
                                <div style="margin-top: 3px; font-size: 8px; color: #64748b;">
                                    {{ $item->current_activity_label }}
                                </div>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td class="empty" colspan="8">No requests found matching the selected filters.</td></tr>
                @endforelse
            </tbody>
        </table>

        <footer class="footer">
            <span>Gateway Property Management System · Requests Summary</span>
            <span>Total Records: {{ number_format($records->count()) }}</span>
        </footer>
    </main>

    @foreach($imageAttachments as $imageAttachment)
        <section class="image-attachment-page">
            <header class="image-attachment-head">
                <div>
                    <img class="brand-wordmark" src="{{ asset('images/no-bg-gateway-logo.png') }}" alt="Gateway">
                    <div class="brand-subtitle">PROPERTY MANAGEMENT SYSTEM</div>
                </div>
                <div class="image-attachment-title">
                    <h2>{{ $imageAttachment['category'] }}</h2>
                    <p>Image {{ $loop->iteration }} of {{ $imageAttachments->count() }}</p>
                    <p>Request {{ $imageAttachment['request']->reference_no }}</p>
                </div>
            </header>
            <div class="image-attachment-content">
                <p class="image-attachment-name">{{ $imageAttachment['file']->original_name }}</p>
                <img src="{{ route('attachments.show', $imageAttachment['file']) }}" alt="{{ $imageAttachment['file']->original_name }}">
            </div>
            <footer class="footer">
                <span>{{ $imageAttachment['request']->display_dealer_name }} · {{ $imageAttachment['request']->display_branch }}</span>
                <span>{{ $imageAttachment['file']->original_name }}</span>
            </footer>
        </section>
    @endforeach
    </div>

    <script src="{{ asset('js/html2pdf.bundle.min.js') }}"></script>
    <script src="{{ asset('js/pdf-export.js') }}"></script>
    <script>
        function downloadPdf() {
            window.PMS_PDF.download({
                element: document.getElementById('report-export-container'),
                filename: 'Requests-Summary-{{ now()->format("Y-m-d") }}.pdf',
                orientation: @json(request()->boolean('request_summary') ? 'portrait' : 'landscape'),
                margin: [8, 8, 8, 8],
                buttonId: 'download-pdf-btn',
                statusId: 'pdf-status'
            });
        }

    </script>
</body>
</html>
