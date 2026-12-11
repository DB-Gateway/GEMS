@extends('layouts.app')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/rfp.css') }}?v={{ filemtime(public_path('css/rfp.css')) }}">
<link rel="stylesheet" href="{{ asset('css/rfp-watermark.css') }}?v={{ filemtime(public_path('css/rfp-watermark.css')) }}">
@endpush
@section('content')
@php
    $displayText = fn($value) => trim(preg_replace('/\s+/', ' ', preg_replace('/\bLTMS\b/i', '', (string) ($value ?? ''))));
    $linkedShortPaymentPlates = [];
    foreach ($rfp->shortPaymentRfps->sortBy('id') as $shortPaymentRfp) {
        foreach ($shortPaymentRfp->items->sortBy('id') as $shortPaymentItem) {
            if ($shortPaymentItem->short_type === 'Plate Ending'
                && filled($shortPaymentItem->plate_number)
                && $shortPaymentItem->lto_record_id !== null) {
                $linkedShortPaymentPlates[$shortPaymentItem->lto_record_id] = $shortPaymentItem->plate_number;
            }
        }
    }
    $displayRfpPlate = fn($item) => $item->displayPlate($linkedShortPaymentPlates[$item->lto_record_id] ?? null);
    $shortPaymentRecordIds = $rfp->items
        ->filter(function ($item) use ($rfp) {
            if ($item->record === null) {
                return false;
            }
            if ($item->record->hasConfirmedRegistrationDocuments()) {
                return true;
            }
            return $item->registrationDocumentsComplete()
                && ($item->registrationDocumentsVerified() || in_array($rfp->status, ['Closed', 'Finished'], true));
        })
        ->pluck('lto_record_id')->unique()->values()->all();

    $vehicleItems = $rfp->items
        ->filter(fn($item) => $item->record !== null || !empty($item->unit_snapshot))
        ->values();
    $requestBranch = $rfp->rate_snapshot['branch'] ?? $vehicleItems->map(fn ($item) => $item->unit_snapshot['branch'] ?? $item->record?->branch)->filter()->unique()->implode(', ');
    $requestConvenienceFee = (float) ($rfp->convenience_fee ?? 0);
    $hasRequestConvenienceFee = ($rfp->rate_snapshot['convenience_fee_mode'] ?? null) === 'request' || $requestConvenienceFee > 0;
    $itemsSubtotal = (float) $rfp->items->sum('amount');
    $additionalFeeItems = $rfp->registrationAdditionalFeeItems();
    $plateRequestItems = $additionalFeeItems->filter(fn ($item) => in_array($item->short_type, ['Regular Plate Request', 'Special Plate Request'], true))->values();
    $otherAdditionalFeeItems = $additionalFeeItems->reject(fn ($item) => in_array($item->short_type, ['Regular Plate Request', 'Special Plate Request'], true))->values();

    $rawWords = strtoupper(trim((string) ($rfp->amount_in_words ?: \App\Services\RfpRates::amountInWords((float) $rfp->total_amount))));
    if ($rawWords === '' || str_contains($rawWords, 'ZERO PESOS AND 00/100') || str_contains($rawWords, 'ZERO AND 00/100')) {
        [$amountLine1, $amountLine2, $amountLine3] = ['ZERO PESOS', '', '00/100 PESOS ONLY'];
    } else {
        $mainWords = $rawWords;
        $amountLine3 = '00/100 PESOS ONLY';
        if (preg_match('/^(.*?)(?:\s+AND\s+)?(\d{1,2}\/100\s+PESOS\s+ONLY)$/i', $rawWords, $m)) {
            $mainWords = trim($m[1]);
            $amountLine3 = trim($m[2]);
        }
        $wordsArr = preg_split('/\s+/', $mainWords, -1, PREG_SPLIT_NO_EMPTY);
        if (count($wordsArr) <= 4) {
            $amountLine1 = $mainWords;
            $amountLine2 = '';
        } else {
            $mid = (int) ceil(count($wordsArr) / 2);
            $amountLine1 = implode(' ', array_slice($wordsArr, 0, $mid));
            $amountLine2 = implode(' ', array_slice($wordsArr, $mid));
        }
    }

    $accountRows = [];
    if (!empty($rfp->rate_snapshot['account_rows']) && is_array($rfp->rate_snapshot['account_rows'])) {
        foreach ($rfp->rate_snapshot['account_rows'] as $row) {
            if (is_array($row)) {
                $accountRows[] = [
                    'account_no' => $displayText($row['account_no'] ?? ''),
                    'description' => $displayText($row['description'] ?? ''),
                    'amount' => $row['amount'] ?? '',
                ];
            }
        }
    } elseif ($rfp->request_type === 'LTO Fees - Short Payment' || $vehicleItems->isEmpty()) {
        foreach ($rfp->items as $item) {
            $accountRows[] = [
                'account_no' => $displayText($item->account_number ?? ''),
                'description' => $displayText($item->item_description ?? ''),
                'amount' => $item->amount !== null ? number_format((float) $item->amount, 2) : '',
            ];
        }
    } else {
        $firstWithAccNo = $rfp->items->first(fn($item) => trim((string) ($item->account_number ?? '')) !== '');
        $accountRows[] = [
            'account_no' => $displayText($firstWithAccNo?->account_number ?? ''),
            'description' => '',
            'amount' => number_format($hasRequestConvenienceFee ? $itemsSubtotal : (float) $rfp->total_amount, 2),
        ];
    }
@endphp
<div class="rfp-page">
    <div class="rfp-page-heading">
        <div>
            <h1>Request for Payment - {{ $rfp->request_series_code ?: $rfp->rfp_number }}</h1>
            <p>{{ $rfp->rfp_number }} · {{ $rfp->request_type === 'LTO Fees - Short Payment' ? 'Short payment RFP' : 'Registration RFP' }} · ₱{{ number_format($rfp->total_amount, 2) }} · <span class="badge rfp-status-{{ strtolower(str_replace(' ', '-', $rfp->displayStatus())) }}">{{ $rfp->displayStatus() }}</span></p>
        </div>
        <div class="rfp-actions"><a href="{{ route('lto.index') }}" class="btn btn-secondary">&larr; Back to Table</a>
            @if(auth()->user()->can('create-payment-requests') && $rfp->canCreateShortPayment() && !empty($shortPaymentRecordIds))
                <a href="{{ route('rfp.create', ['type' => 'LTO Fees - Short Payment', 'brand' => $rfp->brand, 'region' => $rfp->from_region, 'record_ids' => $shortPaymentRecordIds, 'source_rfp' => $rfp->id]) }}" class="btn btn-secondary">{{ $rfp->shortPaymentRfps->isNotEmpty() ? 'Create Another Short RFP' : 'Create Short RFP' }}</a>
            @endif
            <button type="button" class="btn btn-primary" data-rfp-document-open aria-haspopup="dialog" aria-controls="rfp-document-modal" aria-expanded="false">View printable RFP</button>
            @if($rfp->request_type === 'LTO Fees - Short Payment')
                @if((auth()->user()->isLTOStaff() || auth()->user()->isLTOSupervisor() || auth()->user()->isITAdmin()) && !in_array($rfp->status, ['Paid', 'Closed', 'Cancelled', 'Finished'], true))
                    <form method="POST" action="{{ route('rfp.paid', $rfp) }}" style="margin:0">
                        @csrf
                        <button type="submit" class="btn btn-success" onclick="return confirm('Mark this short payment request as Accomplished?')">Mark as Accomplished</button>
                    </form>
                @endif
            @elseif(auth()->user()->can('mark-payment-requests-paid', $rfp) && $rfp->request_type !== 'LTO Registration Fees' && !in_array($rfp->status, ['Paid', 'Closed', 'Cancelled', 'Finished'], true))
                <form method="POST" action="{{ route('rfp.paid', $rfp) }}" style="margin:0">
                    @csrf
                    <button type="submit" class="btn btn-success" onclick="return confirm('Mark this Request for Payment as paid?')">Mark as paid</button>
                </form>
            @endif
            @include('transfers._transfer-modal', ['rfp' => $rfp])
        </div>
    </div>
    @if($rfp->request_type === 'LTO Fees - Short Payment' && $rfp->sourceRfp)
        <div class="rfp-short-payment-parent-banner" style="background:#f8fafc;border:1px solid #cbd5e1;border-left:4px solid #3b82f6;padding:12px 16px;border-radius:8px;margin-bottom:16px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;">
            <div style="font-size:12.5px;color:#334155;">
                <strong>Linked Registration Request:</strong>
                <a href="{{ route('rfp.show', $rfp->sourceRfp) }}" style="font-weight:700;color:#1d4ed8;text-decoration:underline;">{{ $rfp->sourceRfp->request_series_code }} ({{ $rfp->sourceRfp->rfp_number }})</a>
                · Status: <span class="badge rfp-status-{{ strtolower(str_replace(' ', '-', $rfp->sourceRfp->displayStatus())) }}">{{ $rfp->sourceRfp->displayStatus() }}</span>
            </div>
            <a href="{{ route('rfp.show', $rfp->sourceRfp) }}" class="btn btn-secondary btn-sm">Open Registration Request &rarr;</a>
        </div>
    @elseif($rfp->request_type === 'LTO Registration Fees' && $rfp->shortPaymentRfps->isNotEmpty())
        @foreach($rfp->shortPaymentRfps as $shortPaymentRfp)
            <div class="rfp-short-payment-parent-banner" style="background:#f8fafc;border:1px solid #cbd5e1;border-left:4px solid #3b82f6;padding:12px 16px;border-radius:8px;margin-bottom:16px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;">
                <div style="font-size:12.5px;color:#334155;">
                    <strong>Linked Short Payment Request:</strong>
                    <a href="{{ route('rfp.show', $shortPaymentRfp) }}" style="font-weight:700;color:#1d4ed8;text-decoration:underline;">{{ $shortPaymentRfp->request_series_code }} ({{ $shortPaymentRfp->rfp_number }})</a>
                    · Status: <span class="badge rfp-status-{{ strtolower(str_replace(' ', '-', $shortPaymentRfp->displayStatus())) }}">{{ $shortPaymentRfp->displayStatus() }}</span>
                </div>
                <a href="{{ route('rfp.show', $shortPaymentRfp) }}" class="btn btn-secondary btn-sm">Open Short Payment Request &rarr;</a>
            </div>
        @endforeach
    @endif
    @if(in_array($rfp->status, ['Closed', 'Finished'], true))
        <div class="rfp-registration-message is-success" role="status"><strong>CLOSED</strong><p>Marked CLOSED by {{ $rfp->finishedBy?->name ?: ($rfp->closedBy?->name ?: 'LTO Staff') }}{{ ($rfp->finished_at ?: $rfp->closed_at) ? ' on '.($rfp->finished_at ?: $rfp->closed_at)->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A').' PHT' : '' }}.</p></div>
    @endif
    @include('rfp._registration-documents')
    <div class="glps-modal rfp-document-modal" id="rfp-document-modal" role="dialog" aria-modal="true" aria-labelledby="rfp-document-modal-title">
        <div class="modal-card rfp-document-modal-card">
            <div class="modal-header">
                <h3 class="modal-title" id="rfp-document-modal-title">RFP Print Preview &middot; {{ $rfp->request_series_code ?: $rfp->rfp_number }}</h3>
                <button type="button" class="modal-close" data-rfp-document-close aria-label="Close print preview">&times;</button>
            </div>
            <div class="modal-body rfp-document-modal-body">
    <div class="rfp-document printable-area">
        @include('rfp._watermark')
        <div class="rfp-page-1">
            @include('rfp._watermark')
        <header class="rfp-document-header">
            <div class="rfp-header-center">
                <img src="{{ asset(config('registration-documents.header_wordmark', 'images/no-bg-gateway-logo-black.png')) }}" alt="GATEWAY" class="rfp-header-wordmark">
                <p>REQUEST FOR PAYMENT</p>
            </div>
        </header>
        <div class="rfp-document-meta" style="display:grid;grid-template-columns:1.2fr 0.8fr;gap:20px;font-size:11px;margin-bottom:12px;">
            <div class="rfp-meta-left" style="line-height:1.9;">
                <div style="display:flex;gap:8px;"><strong style="min-width:145px">DATE :</strong><span>{{ strtoupper(($rfp->requested_date ?: $rfp->created_at)->format('F d Y')) }}</span></div>
                <div style="display:flex;gap:8px;"><strong style="min-width:145px">REQUEST SERIES CODE:</strong><span style="font-weight:bold">{{ $displayText($rfp->request_series_code) }}</span></div>
                <div style="display:flex;gap:8px;"><strong style="min-width:145px">BRANCH :</strong><span>{{ strtoupper($displayText($requestBranch)) }}</span></div>
                <div style="display:flex;gap:8px;"><strong style="min-width:145px">AREA :</strong><span>{{ strtoupper($rfp->from_region) }}</span></div>
                <div style="display:flex;gap:8px;"><strong style="min-width:145px">TO :</strong><span>{{ strtoupper($rfp->rate_snapshot['to_department'] ?? 'Finance Department') }}</span></div>
                <div style="display:flex;gap:8px;margin-top:12px;"><strong style="min-width:145px">FROM :</strong><span>{{ strtoupper($rfp->rate_snapshot['from_department'] ?? 'SALES DEPARTMENT') }}</span></div>
                <div style="display:flex;gap:8px;margin-top:10px;"><strong style="min-width:145px">PAYEE :</strong><span style="font-weight:bold">{{ strtoupper($displayText($rfp->check_pay_to ?: 'LAND TRANSPORATION OFFICE')) }}</span></div>
            </div>
            <div class="rfp-meta-right" style="line-height:1.5;">
                <div style="font-weight:bold;margin-bottom:4px;">{{ $rfp->request_type === 'LTO Fees - Short Payment' ? 'Short Payment' : 'RE:' }}</div>
                @if($rfp->request_type !== 'LTO Fees - Short Payment')<div style="font-weight:bold;">PNP &amp; MISC &amp; LTO</div>@endif
                <div style="font-weight:bold;">{{ $vehicleItems->count() ?: $rfp->items->count() }} UNITS {{ strtoupper($displayText($rfp->brand ?: 'HONDA')) }}</div>
            </div>
        </div>
        <div class="rfp-check-amount-block" style="margin: 14px 0 18px;">
            <div style="display:flex;align-items:flex-start;gap:12px;">
                <div style="font-weight:bold;font-size:11px;min-width:65px;padding-top:2px;">AMOUNT :</div>
                <div style="flex:1;">
                    <div class="rfp-amount-ruled-line">{!! $amountLine1 ? e($amountLine1) : '&nbsp;' !!}</div>
                    <div class="rfp-amount-ruled-line">{!! $amountLine2 ? e($amountLine2) : '&nbsp;' !!}</div>
                    <div class="rfp-amount-ruled-line">{!! $amountLine3 ? e($amountLine3) : '&nbsp;' !!}</div>
                    <div style="display:flex;justify-content:flex-end;margin-top:6px;">
                        <div class="rfp-numeric-box">
                            {{ number_format((float) $rfp->total_amount, 2) }}
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="rfp-approval-container" style="border:1px solid #444;margin-top:12px;">
            <div style="display:grid;grid-template-columns:185px 1fr;">
                <div style="border-right:1px solid #444;display:flex;flex-direction:column;font-size:11px;">
                    <div style="border-bottom:1px solid #444;padding:6px 8px;font-weight:bold;font-size:11px;">PRE-APPROVAL</div>
                    <div style="padding:8px 10px;flex:1;display:flex;flex-direction:column;justify-content:space-between;">
                        <div style="font-size:10.5px;color:#333;">Noted &amp; Approved by:</div>
                        <div>
                            <div style="margin-top:24px;border-bottom:1px solid #444;min-height:18px;font-weight:bold;">
                                {!! $displayText($rfp->requesting_approver) ? e($displayText($rfp->requesting_approver)) : '&nbsp;' !!}
                            </div>
                            <div style="font-size:10px;margin-top:2px;">(Requesting Dept.)</div>
                            <div style="margin-top:22px;border-bottom:1px solid #444;min-height:18px;font-weight:bold;">
                                {!! $displayText($rfp->finance_approver) ? e($displayText($rfp->finance_approver)) : '&nbsp;' !!}
                            </div>
                            <div style="font-size:10px;margin-top:2px;">Finance Department</div>
                        </div>
                    </div>
                </div>
                <div>
                    <table class="rfp-approval-table" style="width:100%;border-collapse:collapse;margin:0;">
                        <thead>
                            <tr style="border-bottom:1px solid #444;">
                                <th style="width:28%;border-right:1px solid #444;padding:6px 8px;font-size:11px;text-align:left;">Account No.</th>
                                <th style="width:48%;border-right:1px solid #444;padding:6px 8px;font-size:11px;text-align:left;">Account Description</th>
                                <th style="width:24%;padding:6px 8px;font-size:11px;text-align:right;">Amount</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($accountRows as $accRow)
                                @php
                                    $rawRowAmt = str_replace(',', '', trim((string) ($accRow['amount'] ?? '')));
                                    $formattedRowAmt = $rawRowAmt !== '' && is_numeric($rawRowAmt)
                                        ? number_format((float) $rawRowAmt, 2)
                                        : ($accRow['amount'] ?? '');
                                @endphp
                                <tr>
                                    <td style="border-right:1px solid #444;border-bottom:1px solid #444;padding:4px 8px;font-size:11px;height:24px;">{!! ($accRow['account_no'] ?? '') !== '' ? e($accRow['account_no']) : '&nbsp;' !!}</td>
                                    <td style="border-right:1px solid #444;border-bottom:1px solid #444;padding:4px 8px;font-size:11px;height:24px;">{!! ($accRow['description'] ?? '') !== '' ? e($accRow['description']) : '&nbsp;' !!}</td>
                                    <td style="border-bottom:1px solid #444;padding:4px 8px;font-size:11px;text-align:right;height:24px;">{!! $formattedRowAmt !== '' ? e($formattedRowAmt) : '&nbsp;' !!}</td>
                                </tr>
                            @endforeach
                            @for($blank = count($accountRows); $blank < 6; $blank++)
                                <tr>
                                    <td style="border-right:1px solid #444;border-bottom:1px solid #444;padding:4px 8px;font-size:11px;height:24px;">&nbsp;</td>
                                    <td style="border-right:1px solid #444;border-bottom:1px solid #444;padding:4px 8px;font-size:11px;height:24px;">&nbsp;</td>
                                    <td style="border-bottom:1px solid #444;padding:4px 8px;font-size:11px;text-align:right;height:24px;">&nbsp;</td>
                                </tr>
                            @endfor
                        </tbody>
                        <tfoot>
                            @if($hasRequestConvenienceFee)
                            <tr>
                                <td style="border-right:1px solid #444;padding:5px 8px;">&nbsp;</td>
                                <td style="border-right:1px solid #444;padding:5px 8px;text-align:right;font-size:11px;">Subtotal</td>
                                <td style="padding:5px 8px;text-align:right;font-size:11px;">P {{ number_format($itemsSubtotal, 2) }}</td>
                            </tr>
                            <tr>
                                <td style="border-right:1px solid #444;padding:5px 8px;">&nbsp;</td>
                                <td style="border-right:1px solid #444;padding:5px 8px;text-align:right;font-size:11px;">Convenience Fee</td>
                                <td style="padding:5px 8px;text-align:right;font-size:11px;">P {{ number_format($requestConvenienceFee, 2) }}</td>
                            </tr>
                            @endif
                            <tr style="border-top:1px solid #444;font-weight:bold;">
                                <td style="border-right:1px solid #444;padding:5px 8px;">&nbsp;</td>
                                <td style="border-right:1px solid #444;padding:5px 8px;text-align:right;font-size:11px;">Total</td>
                                <td style="padding:5px 8px;text-align:right;font-size:11px;">P {{ number_format((float) $rfp->total_amount, 2) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:40px;margin-top:20px;font-size:11px;">
            <div>
                <div>Prepared by:</div>
                <div style="margin-top:26px;border-bottom:1px solid #444;min-height:18px;font-weight:bold;">
                    {!! $displayText($rfp->prepared_by ?: $rfp->requestedBy?->name) ? e($displayText($rfp->prepared_by ?: $rfp->requestedBy?->name)) : '&nbsp;' !!}
                </div>
            </div>
            <div>
                <div>Checked by:</div>
                <div style="margin-top:26px;border-bottom:1px solid #444;min-height:18px;font-weight:bold;">
                    {!! $displayText($rfp->checked_by) ? e($displayText($rfp->checked_by)) : '&nbsp;' !!}
                </div>
            </div>
        </div>
        <div style="margin-top:24px;border-bottom:1px solid #333;"></div>
        <div class="rfp-details-row rfp-page1-footer">
            <div>
                {{ $rfp->rfp_number }}@if($rfp->source_reference) · Imported source reference: {{ $rfp->source_reference }}@endif
                @if($rfp->approved_by || $rfp->approved_date)<br>Approved by {{ $rfp->approvedBy?->name ?: 'LTO Supervisor' }}{{ $rfp->approved_date ? ' · '.$rfp->approved_date->format('M d, Y') : '' }}@endif
            </div>
            <div class="rfp-document-system-notice">This document has been electronically generated and verified through the Gateway LTO System (GLPS).</div>
        </div>
        </div>

        {{-- Page 2: Supporting Vehicle Schedule matching create.blade.php and user PDF Page 2 --}}
        @if($rfp->request_type === 'LTO Fees - Short Payment')
            @foreach($rfp->items->values()->chunk(10) as $shortChunkIndex => $shortChunk)
            <div class="rfp-page-break" style="margin-top:35px;">
                @include('rfp._watermark')
                <h2 style="font-size:12px;margin-bottom:14px;">Short Payment Items &amp; Particulars{{ $shortChunkIndex > 0 ? ' (continued)' : '' }}</h2>
                @include('rfp._short-payment-items', ['shortItems' => $shortChunk, 'shortItemsOffset' => $shortChunkIndex * 10])
                <div class="rfp-details-row rfp-page2-footer">
                    <div>{{ $rfp->rfp_number }}</div>
                    <div class="rfp-document-system-notice">This document has been electronically generated and verified through the Gateway LTO System (GLPS).</div>
                </div>
            </div>
            @endforeach
        @elseif($vehicleItems->isNotEmpty())
            @php
                $reqDateObj = $rfp->requested_date ?: $rfp->created_at;
                $scheduleDate = $reqDateObj->format('m.d.Y');
                $scheduleBatch = $rfp->batch_no
                    ? strtoupper($displayText($rfp->batch_no))
                    : strtoupper($reqDateObj->format('F')).' BATCH '.$reqDateObj->format('j');
                $scheduleFees = $vehicleItems->map(fn ($item) => $item->registrationFeeBreakdown());
                $scheduleAmounts = $vehicleItems->map(fn ($item) => \App\Services\RfpRates::feeTotal($item->registrationCharges()));
                $vehicleBaseTotal = $scheduleAmounts->sum();
                $plateRequestTotal = (float) $plateRequestItems->sum('amount');
            @endphp
            <div class="rfp-page-break" style="margin-top:35px;">
                @include('rfp._watermark')
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;font-weight:bold;font-size:12px;letter-spacing:0.5px;">
                    <div>NEW PROCESS REQUEST <span>{{ $scheduleDate }}</span></div>
                    <div>{{ $scheduleBatch }}</div>
                </div>
                <table class="rfp-vehicle-schedule-table">
                    @include('rfp._vehicle-schedule-head', ['plateRequestColumn' => $plateRequestItems->isNotEmpty()])
                    <tbody>
                        @foreach($vehicleItems as $idx => $item)
                            @php
                                $unit = !empty($item->unit_snapshot) ? (object) $item->unit_snapshot : $item->record;
                                $vehiclePlateRequests = $plateRequestItems->filter(fn ($feeItem) => (int) $feeItem->lto_record_id === (int) $item->lto_record_id);
                                $vehiclePlateRequestTotal = (float) $vehiclePlateRequests->sum('amount');
                                $amtFmt = number_format($scheduleAmounts[$idx] + $vehiclePlateRequestTotal, 2);
                            @endphp
                            <tr>
                                <td style="padding:3px 5px;border:1px solid #666;text-align:center;">{{ $idx + 1 }}</td>
                                <td style="padding:3px 5px;border:1px solid #666;">{{ $displayText($unit->branch ?? '') }}</td>
                                <td style="padding:3px 5px;border:1px solid #666;"><strong>{{ $displayText($unit->customer ?? '') }}</strong></td>
                                <td style="padding:3px 5px;border:1px solid #666;font-family:monospace;font-weight:bold;">{{ $displayText($unit->cs_no ?? '') }}</td>
                                <td style="padding:3px 5px;border:1px solid #666;font-family:monospace;font-size:10px;">{{ $displayText($unit->engine_no ?? '') }}</td>
                                <td style="padding:3px 5px;border:1px solid #666;font-family:monospace;font-size:10px;">{{ $displayText($unit->chassis_no ?? '') }}</td>
                                <td style="padding:3px 5px;border:1px solid #666;">
                                    {{ $displayText($unit->model ?? '') }}
                                    @if($vehiclePlateRequests->isNotEmpty())
                                        @foreach($vehiclePlateRequests as $plateFee)
                                            @php $plateValue = trim((string) $plateFee->plate_number); @endphp
                                            <div style="font-size:8px;line-height:1.25;">
                                                {{ $plateFee->short_type }}: {{ $plateValue ?: '—' }}
                                                @if($plateFee->short_type === 'Regular Plate Request' && $plateValue !== '')
                                                    <br>Plate Ending Number is: {{ substr(preg_replace('/\s+/', '', $plateValue), -1) }}
                                                @endif
                                            </div>
                                        @endforeach
                                    @elseif($displayRfpPlate($item) !== '—')
                                        <div style="font-size:9px;">Plate / Ending: {{ $displayRfpPlate($item) }}</div>
                                    @endif
                                </td>
                                @foreach($scheduleFees[$idx] as $fee)
                                    <td style="padding:3px 5px;border:1px solid #666;text-align:right;">{{ number_format($fee, 2) }}</td>
                                @endforeach
                                @if($plateRequestItems->isNotEmpty())
                                    <td style="padding:3px 5px;border:1px solid #666;text-align:right;">{{ number_format($vehiclePlateRequestTotal, 2) }}</td>
                                @endif
                                <td style="padding:3px 5px;border:1px solid #666;text-align:right;">{{ $amtFmt }}</td>
                            </tr>
                        @endforeach
                        @if($otherAdditionalFeeItems->isNotEmpty())
                            <tr>
                                <td colspan="{{ $plateRequestItems->isNotEmpty() ? 12 : 11 }}" style="padding:7px 8px;border:1px solid #64748b;background:#eaf0f6;color:#1e293b;font-size:10px;font-weight:bold;letter-spacing:.2px;">Additional Fees / Short Payment Particulars</td>
                            </tr>
                            <tr style="background:#f8fafc;color:#334155;">
                                <th colspan="1" scope="col" style="padding:5px;border:1px solid #64748b;text-align:left;">No.</th>
                                <th colspan="1" scope="col" style="padding:5px;border:1px solid #64748b;text-align:left;">CS Number</th>
                                <th colspan="2" scope="col" style="padding:5px;border:1px solid #64748b;text-align:left;">Customer</th>
                                <th colspan="2" scope="col" style="padding:5px;border:1px solid #64748b;text-align:left;">Short Type</th>
                                <th colspan="{{ $plateRequestItems->isNotEmpty() ? 3 : 2 }}" scope="col" style="padding:5px;border:1px solid #64748b;text-align:left;">Particulars</th>
                                <th colspan="1" scope="col" style="padding:5px;border:1px solid #64748b;text-align:left;">Plate Number</th>
                                <th colspan="2" scope="col" style="padding:5px;border:1px solid #64748b;text-align:right;">Amount</th>
                            </tr>
                            @foreach($otherAdditionalFeeItems as $feeIndex => $feeItem)
                                @php $feeUnit = !empty($feeItem->unit_snapshot) ? (object) $feeItem->unit_snapshot : $feeItem->record; @endphp
                                <tr>
                                    <td colspan="1" style="padding:4px 6px;border:1px solid #94a3b8;text-align:center;">{{ $feeIndex + 1 }}</td>
                                    <td colspan="1" style="padding:4px 6px;border:1px solid #94a3b8;font-family:monospace;">{{ $displayText($feeUnit->cs_no ?? '') }}</td>
                                    <td colspan="2" style="padding:4px 6px;border:1px solid #94a3b8;">{{ $displayText($feeUnit->customer ?? '') }}</td>
                                    <td colspan="2" style="padding:4px 6px;border:1px solid #94a3b8;">{{ $feeItem->short_type ?: 'Short payment' }}</td>
                                    <td colspan="{{ $plateRequestItems->isNotEmpty() ? 3 : 2 }}" style="padding:4px 6px;border:1px solid #94a3b8;">{{ $feeItem->short_type === 'Fees & Penalties' && filled($feeItem->item_description) && trim((string) $feeItem->item_description) !== 'Fees & Penalties' ? $displayText($feeItem->item_description) : '—' }}</td>
                                    <td colspan="1" style="padding:4px 6px;border:1px solid #94a3b8;">{{ $feeItem->plate_number ?: '—' }}</td>
                                    <td colspan="2" style="padding:4px 6px;border:1px solid #94a3b8;text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums;">{{ number_format((float) $feeItem->amount, 2) }}</td>
                                </tr>
                            @endforeach
                        @endif
                    </tbody>
                    <tfoot>
                        <tr style="font-weight:bold;">
                            <td colspan="7" style="border:none;padding:5px 6px;"></td>
                            @foreach(['lto_fee', 'pnp_fee', 'misc_fee'] as $field)
                                <td style="padding:5px 6px;text-align:right;">{{ number_format($scheduleFees->sum($field), 2) }}</td>
                            @endforeach
                            @if($plateRequestItems->isNotEmpty())
                                <td style="padding:5px 6px;text-align:right;">{{ number_format($plateRequestTotal, 2) }}</td>
                            @endif
                            <td style="padding:5px 6px;text-align:right;">{{ number_format($vehicleBaseTotal + $plateRequestTotal, 2) }}</td>
                        </tr>
                        @if($otherAdditionalFeeItems->isNotEmpty())
                            <tr>
                                <td colspan="{{ $plateRequestItems->isNotEmpty() ? 11 : 10 }}" style="padding:5px 6px;text-align:right;border-top:1px solid #666;">Additional Fees / Short Payment Particulars</td>
                                <td style="padding:5px 6px;text-align:right;border-top:1px solid #666;">{{ number_format($otherAdditionalFeeItems->sum('amount'), 2) }}</td>
                            </tr>
                            <tr style="font-weight:bold;background:#f1f5f9;">
                                <td colspan="{{ $plateRequestItems->isNotEmpty() ? 11 : 10 }}" style="padding:6px;text-align:right;border-top:1px solid #666;">TOTAL INCLUDING ADDITIONAL FEES</td>
                                <td style="padding:6px;text-align:right;border-top:1px solid #666;">{{ number_format((float) $rfp->total_amount, 2) }}</td>
                            </tr>
                        @endif
                    </tfoot>
                </table>
                @php
                    $processingChannel = $rfp->rate_snapshot['processing_channel']
                        ?? (str_contains(strtoupper($rfp->liaison_officer ?? ''), 'REHISTRO') ? 'Rehistro PH' : 'Gateway Liaison');
                    $isRehistro = $processingChannel === 'Rehistro PH';
                    $rehistroCharge = (float) ($rfp->rate_snapshot['rehistro_charge'] ?? 0);
                    if ($rehistroCharge <= 0 && $isRehistro) {
                        $chargeItem = $rfp->items->first(fn ($item) => in_array($item->item_description, ['Rehistro PH', 'Rehistro PH Service Charge'], true));
                        if ($chargeItem) {
                            $rehistroCharge = (float) $chargeItem->amount;
                        }
                    }
                    $liaisonOfficerName = $rfp->liaison_officer ?: ($rfp->rate_snapshot['liaison_officer'] ?? 'AUGUSTO CEASAR CRUZ');
                @endphp
                <div style="margin-top:20px;font-weight:bold;font-size:10.5px;line-height:1.8;">
                    @if($additionalFeeItems->isNotEmpty())
                        <div style="display:flex;gap:35px;"><span style="min-width:130px">Registration Fees</span><span>{{ number_format($itemsSubtotal - $additionalFeeItems->sum('amount'), 2) }}</span></div>
                        @if($plateRequestItems->isNotEmpty())<div style="display:flex;gap:35px;"><span style="min-width:130px">Plate Requests</span><span>{{ number_format($plateRequestItems->sum('amount'), 2) }}</span></div>@endif
                        @if($otherAdditionalFeeItems->isNotEmpty())<div style="display:flex;gap:35px;"><span style="min-width:130px">Additional Fees</span><span>{{ number_format($otherAdditionalFeeItems->sum('amount'), 2) }}</span></div>@endif
                    @endif
                    @if($hasRequestConvenienceFee)
                        <div style="display:flex;gap:35px;"><span style="min-width:130px">Convenience Fee</span><span>{{ number_format($requestConvenienceFee, 2) }}</span></div>
                    @elseif($isRehistro)
                        <div style="display:flex;gap:35px;"><span style="min-width:130px">REHISTRO PH</span><span>{{ number_format($rehistroCharge, 2) }}</span></div>
                    @else
                        <div style="display:flex;gap:35px;"><span style="min-width:130px">GATEWAY LIAISON</span><span>{{ $displayText($liaisonOfficerName) }}</span></div>
                    @endif
                    <div style="display:flex;gap:35px;"><span style="min-width:130px">TOTAL</span><span>{{ number_format((float) $rfp->total_amount, 2) }}</span></div>
                </div>
                <div class="rfp-details-row rfp-page2-footer">
                    <div>
                        {{ $rfp->rfp_number }}@if($rfp->source_reference) · Imported source reference: {{ $rfp->source_reference }}@endif
                        @if($rfp->approved_by || $rfp->approved_date)<br>Approved by {{ $rfp->approvedBy?->name ?: 'LTO Supervisor' }}{{ $rfp->approved_date ? ' · '.$rfp->approved_date->format('M d, Y') : '' }}@endif
                    </div>
                    <div class="rfp-document-system-notice">This document has been electronically generated and verified through the Gateway LTO System (GLPS).</div>
                </div>
            </div>
        @endif
            </div>
            </div>
            <div class="modal-footer rfp-actions">
                <a href="{{ route('rfp.export', $rfp) }}" class="btn btn-primary">Export PDF</a>
                <a href="{{ route('rfp.print', $rfp) }}" target="_blank" rel="noopener" class="btn btn-secondary">Print form</a>
                <button type="button" class="btn btn-secondary" data-rfp-document-close>Close</button>
            </div>
        </div>
    </div>
    <script>
    (() => {
        const modal = document.getElementById('rfp-document-modal');
        const openButton = document.querySelector('[data-rfp-document-open]');
        if (!modal || !openButton) return;

        const closeButtons = modal.querySelectorAll('[data-rfp-document-close]');
        const open = () => {
            modal.classList.add('open');
            openButton.setAttribute('aria-expanded', 'true');
            modal.querySelector('[data-rfp-document-close]')?.focus();
        };
        const close = () => {
            modal.classList.remove('open');
            openButton.setAttribute('aria-expanded', 'false');
            openButton.focus();
        };

        openButton.addEventListener('click', open);
        closeButtons.forEach(button => button.addEventListener('click', close));
        modal.addEventListener('click', event => {
            if (event.target === modal) close();
        });
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && modal.classList.contains('open')) close();
        });
    })();
    </script>
    @if($rfp->request_type === 'LTO Fees - Short Payment')
        <div class="rfp-section rfp-vehicle-details">
            <div class="rfp-section-body"><h2 class="rfp-section-title" style="margin-bottom:4px">Short Payment Items &amp; Particulars</h2></div>
            <div class="table-responsive">@include('rfp._short-payment-items')</div>
        </div>
    @endif
    @if($rfp->rate_snapshot)
    @php
        $savedFeeAmounts = $rfp->request_type === 'LTO Registration Fees' ? $rfp->registrationFeeTotals() : $rfp->rate_snapshot;
        $snapshotTotal = \App\Services\RfpRates::feeTotal($savedFeeAmounts);
        $savedFeeLabels = ['lto_fee' => 'LTO', 'pnp_fee' => 'PNP', 'misc_fee' => 'MISC', 'convenience_fee' => 'Convenience', 'service_fee' => 'Service', 'total' => $rfp->request_type === 'LTO Registration Fees' ? 'Base Registration Fees' : 'Total / unit'];
        if ($hasRequestConvenienceFee) unset($savedFeeLabels['convenience_fee']);
    @endphp
    <div class="rfp-section rfp-vehicle-details"><div class="rfp-rate-card" style="border-top:0"><div class="rfp-rate-heading"><strong>{{ $rfp->from_region }} · Vehicle fees saved with this request</strong></div><div class="rfp-rate-chips">
        @foreach($savedFeeLabels as $key => $label)
            <div data-saved-fee="{{ $key }}"><small>{{ $label }}</small><b>₱{{ number_format($key === 'total' ? $snapshotTotal : ($savedFeeAmounts[$key] ?? 0), 2) }}</b></div>
        @endforeach
        @foreach($additionalFeeItems->groupBy('short_type') as $feeType => $feeItems)
            <div data-saved-additional-fee="{{ $feeType }}"><small>{{ $feeType }}</small><b>₱{{ number_format($feeItems->sum('amount'), 2) }}</b></div>
        @endforeach
        @if($hasRequestConvenienceFee)
            <div><small>Convenience Fee / request</small><b>₱{{ number_format($requestConvenienceFee, 2) }}</b></div>
        @endif
        <div class="total" data-saved-request-total><small>Request Total</small><b>₱{{ number_format((float) $rfp->total_amount, 2) }}</b></div>
    </div></div></div>
    @endif
    @if($rfp->items->contains(fn($item) => $item->record !== null || !empty($item->unit_snapshot)))
    <div class="rfp-section rfp-vehicle-details"><div class="rfp-section-body"><h2 class="rfp-section-title" style="margin-bottom:4px">Included vehicles</h2><p class="rfp-hint"></p></div><div class="table-responsive"><table class="glps-table"><thead><tr><th>CS number</th><th>Customer</th><th>Vehicle / Branch</th><th>Chassis / Engine</th><th>Plate / Ending</th><th>Requested amount</th></tr></thead><tbody>
        @foreach($rfp->items as $item)
            @php
                $unit = !empty($item->unit_snapshot) ? (object) $item->unit_snapshot : $item->record;
            @endphp
            @if($unit)
                @php
                    $unitBrand = $unit->brand ?? $item->record?->brand ?? $rfp->brand;
                    $unitColor = $unit->color ?? $item->record?->color;
                @endphp
                <tr><td><strong>@if($item->record)<a href="{{ route('lto.show', $item->record) }}">{{ $unit->cs_no ?? '—' }}</a>@else{{ $unit->cs_no ?? '—' }}@endif</strong></td><td>{{ $unit->customer ?? '—' }}</td><td>{{ collect([$unitBrand, $unit->model ?? null])->filter()->implode(' ') ?: '—' }}<div class="rfp-hint">{{ collect([$unitColor, $unit->branch ?? null])->filter()->implode(' · ') }}</div></td><td><span style="font-family:monospace">{{ $unit->chassis_no ?? '—' }}</span><div class="rfp-hint">{{ $unit->engine_no ?? '—' }}</div></td><td>{{ $displayRfpPlate($item) }}</td><td>₱{{ number_format($item->amount, 2) }}</td></tr>
            @endif
        @endforeach
    </tbody></table></div></div>
    @endif
</div>
@endsection
