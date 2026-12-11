<?php

namespace App\Http\Controllers;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\ShortPaymentDraft;
use App\Models\VehicleRegistrationDocument;
use App\Services\AdminRecordMaintenance;
use App\Services\AdminRegistrationUndo;
use App\Services\AdminTransferUndo;
use App\Services\RfpSeries;
use App\Services\UserActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class AdminRecordMaintenanceController extends Controller
{
    public function downloadArchivedDocument(PaymentRequest $rfp, int $audit)
    {
        Gate::authorize('administer-processing-records');
        $entry = DB::table('admin_timeline_undo_audits')->where('id', $audit)->where('payment_request_id', $rfp->id)
            ->where('action', 'document')->first();
        abort_unless($entry, 404);
        $state = json_decode($entry->previous_state, true);
        $file = $state['document'] ?? [];
        abort_unless(is_string($file['disk'] ?? null) && is_string($file['path'] ?? null) && Storage::disk($file['disk'])->exists($file['path']), 404);

        return Storage::disk($file['disk'])->download($file['path'], $file['original_name'] ?? 'registration-document', [
            'Content-Type' => $file['mime_type'] ?? 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function undoRegistration(Request $request, PaymentRequest $rfp, PaymentRequestItem $item, string $action, AdminRegistrationUndo $maintenance): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $data = $request->validate(['state_token' => ['required', 'string', 'size:64'], 'password' => ['required', 'current_password'],
            'document_id' => ['nullable', 'integer']]);
        $document = $action === 'document' ? VehicleRegistrationDocument::findOrFail($data['document_id'] ?? 0) : null;
        $maintenance->undo($rfp, $item, $request->user(), $data['state_token'], $action, $document);

        UserActivityLogger::record(
            module: 'Registration',
            action: "admin.registration.undo.{$action}",
            description: "IT Admin undid registration step ({$action}) on request ".($rfp->request_series_code ?: $rfp->rfp_number).'.',
            subject: $rfp,
            subjectLabel: $rfp->request_series_code ?: $rfp->rfp_number,
            actor: $request->user(),
            request: $request,
        );

        return back()->with('success', 'Registration step undone.');
    }

    public function undoTransfer(Request $request, AreaTransferRequest $transfer, AdminTransferUndo $maintenance): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $data = $request->validate(['state_token' => ['required', 'string', 'size:64'], 'password' => ['required', 'current_password']]);
        $beforeTransfer = $transfer->getAttributes();
        $beforeRecord = $transfer->vehicle?->getAttributes();
        $target = $maintenance->undo($transfer, $request->user(), $data['state_token']);

        UserActivityLogger::record(
            module: 'Transfer',
            action: 'transfer.admin.undo',
            description: "IT Admin undid transfer #{$transfer->id} step back to {$target}.",
            subject: $transfer,
            subjectLabel: $transfer->request_series_code ?: "Transfer #{$transfer->id}",
            beforeState: ['status' => $beforeTransfer['status'] ?? null],
            afterState: ['status' => $target],
            undoHandler: 'undo_transfer_state',
            undoPayload: [
                'transfer_id' => $transfer->id,
                'transfer_before' => $beforeTransfer,
                'record_id' => $transfer->lto_record_id,
                'record_before' => $beforeRecord,
            ],
            actor: $request->user(),
            request: $request,
        );

        return back()->with('success', "Transfer returned to {$target}.");
    }

    public function destroyTransfer(Request $request, AreaTransferRequest $transfer): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $request->validate(['password' => ['required', 'string', 'current_password']]);

        $label = $transfer->request_series_code ?: "Transfer #{$transfer->id}";

        DB::transaction(function () use ($transfer, $request, $label) {
            $locked = AreaTransferRequest::query()->with('documents')->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            $record = $locked->lto_record_id ? LtoRecord::query()->whereKey($locked->lto_record_id)->lockForUpdate()->first() : null;
            $beforeRecord = $record?->only(['transfer_status', 'transfer_from_area', 'transfer_to_area', 'transferred_at']);
            $transferRow = $locked->getAttributes();
            $docSnapshots = [];
            foreach ($locked->documents as $doc) {
                $docSnapshots[] = [
                    'row' => $doc->getAttributes(),
                    'archive' => UserActivityLogger::archiveFile($doc->disk, $doc->path),
                ];
            }
            $locked->delete();

            if ($record) {
                $latest = $record->transferRequests()->latest('id')->first();
                if ($latest && $latest->status === AreaTransferRequest::STATUS_AWAITING_APPROVAL) {
                    $record->update([
                        'transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
                        'transfer_from_area' => $latest->from_area,
                        'transfer_to_area' => $latest->to_area,
                    ]);
                } elseif ($latest && $latest->status === AreaTransferRequest::STATUS_REJECTED) {
                    $record->update([
                        'transfer_status' => AreaTransferRequest::STATUS_REJECTED,
                        'transfer_from_area' => $latest->from_area,
                        'transfer_to_area' => $latest->to_area,
                    ]);
                } elseif ($latest && $latest->status === AreaTransferRequest::STATUS_ACCEPTED) {
                    $record->update([
                        'transfer_status' => 'Transferred',
                        'transfer_from_area' => $latest->from_area,
                        'transfer_to_area' => $latest->to_area,
                    ]);
                } else {
                    $record->update([
                        'transfer_status' => null,
                        'transfer_from_area' => null,
                        'transfer_to_area' => null,
                    ]);
                }
            }

            UserActivityLogger::record(
                module: 'Transfer',
                action: 'transfer.deleted',
                description: "Deleted area transfer request {$label}.",
                subject: null,
                subjectLabel: $label,
                beforeState: ['id' => $transferRow['id'], 'status' => $transferRow['status'], 'from_area' => $transferRow['from_area'], 'to_area' => $transferRow['to_area']],
                afterState: null,
                undoHandler: 'undo_transfer_deleted',
                undoPayload: [
                    'transfer' => $transferRow,
                    'documents' => $docSnapshots,
                    'record_id' => $record?->id,
                    'record_before' => $beforeRecord,
                ],
                actor: $request->user(),
                request: $request,
            );
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        return redirect()->route('transfers.index')->with('success', "Transfer request {$label} was deleted.");
    }

    public function undoTransmittalScan(Request $request, CustomerTransmittal $transmittal): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $request->validate(['password' => ['required', 'string', 'current_password']]);

        $ref = $transmittal->reference();
        DB::transaction(function () use ($transmittal, $request, $ref) {
            $locked = CustomerTransmittal::query()->whereKey($transmittal->id)->lockForUpdate()->firstOrFail();
            $before = $locked->getAttributes();
            $archive = UserActivityLogger::archiveFile($locked->disk, $locked->path);
            $locked->update([
                'status' => CustomerTransmittal::STATUS_PENDING,
                'disk' => null,
                'path' => null,
                'original_name' => null,
                'mime_type' => null,
                'size' => null,
                'uploaded_by' => null,
                'transmitted_at' => null,
            ]);

            UserActivityLogger::record(
                module: 'Transmittal',
                action: 'transmittal.signed_scan.admin_undone',
                description: "IT Admin undid signed scan upload on transmittal {$ref}.",
                subject: $locked,
                subjectLabel: $ref,
                beforeState: ['status' => $before['status'], 'original_name' => $before['original_name'] ?? null],
                afterState: ['status' => CustomerTransmittal::STATUS_PENDING],
                undoHandler: 'undo_transmittal_state',
                undoPayload: [
                    'transmittal_id' => $locked->id,
                    'transmittal_before' => $before,
                    'archive' => $archive,
                ],
                actor: $request->user(),
                request: $request,
            );
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        return back()->with('success', "Signed scan removed for transmittal {$ref}. Returned to Pending.");
    }

    public function undoTransmittalBankReceipt(Request $request, CustomerTransmittal $transmittal): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $request->validate(['password' => ['required', 'string', 'current_password']]);

        $ref = $transmittal->reference();
        DB::transaction(function () use ($transmittal, $request, $ref) {
            $locked = CustomerTransmittal::query()->whereKey($transmittal->id)->lockForUpdate()->firstOrFail();
            $before = $locked->getAttributes();
            $archive = UserActivityLogger::archiveFile($locked->bank_receipt_disk, $locked->bank_receipt_path);
            $locked->update([
                'bank_receipt_disk' => null,
                'bank_receipt_path' => null,
                'bank_receipt_original_name' => null,
                'bank_receipt_mime_type' => null,
                'bank_receipt_size' => null,
                'bank_receipt_uploaded_by' => null,
                'bank_receipt_uploaded_at' => null,
            ]);

            UserActivityLogger::record(
                module: 'Transmittal',
                action: 'transmittal.bank_receipt.admin_undone',
                description: "IT Admin undid bank transmittal receipt on {$ref}.",
                subject: $locked,
                subjectLabel: $ref,
                beforeState: ['bank_receipt_original_name' => $before['bank_receipt_original_name'] ?? null],
                afterState: ['bank_receipt_original_name' => null],
                undoHandler: 'undo_transmittal_state',
                undoPayload: [
                    'transmittal_id' => $locked->id,
                    'transmittal_before' => $before,
                    'archive' => $archive,
                ],
                actor: $request->user(),
                request: $request,
            );
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        return back()->with('success', "Bank transmittal receipt removed for {$ref}.");
    }

    public function destroyTransmittal(Request $request, CustomerTransmittal $transmittal): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $request->validate(['password' => ['required', 'string', 'current_password']]);

        $ref = $transmittal->reference();
        DB::transaction(function () use ($transmittal, $request, $ref) {
            $locked = CustomerTransmittal::query()->whereKey($transmittal->id)->lockForUpdate()->firstOrFail();
            $row = $locked->getAttributes();
            $signedArchive = UserActivityLogger::archiveFile($locked->disk, $locked->path);
            $bankArchive = UserActivityLogger::archiveFile($locked->bank_receipt_disk, $locked->bank_receipt_path);

            $linkedVehicles = LtoRecord::query()
                ->where('customer_transmittal_id', $locked->id)
                ->orWhere('or_cr_transmittal_id', $locked->id)
                ->orWhere('physical_plate_transmittal_id', $locked->id)
                ->orWhere('original_cr_transmittal_id', $locked->id)
                ->lockForUpdate()
                ->get();

            $vehicleSnapshots = [];
            foreach ($linkedVehicles as $rec) {
                $vehicleSnapshots[$rec->id] = $rec->only([
                    'customer_transmittal_id',
                    'or_cr_transmittal_id',
                    'physical_plate_transmittal_id',
                    'original_cr_transmittal_id',
                    'customer_transmittal_includes_plate',
                ]);
                $updates = [];
                if ((int) $rec->customer_transmittal_id === (int) $locked->id) {
                    $updates['customer_transmittal_id'] = null;
                    $updates['customer_transmittal_includes_plate'] = false;
                }
                if ((int) $rec->or_cr_transmittal_id === (int) $locked->id) {
                    $updates['or_cr_transmittal_id'] = null;
                }
                if ((int) $rec->physical_plate_transmittal_id === (int) $locked->id) {
                    $updates['physical_plate_transmittal_id'] = null;
                }
                if ((int) $rec->original_cr_transmittal_id === (int) $locked->id) {
                    $updates['original_cr_transmittal_id'] = null;
                }
                if ($updates !== []) {
                    $rec->update($updates);
                }
            }

            $locked->delete();

            UserActivityLogger::record(
                module: 'Transmittal',
                action: 'transmittal.deleted',
                description: "Deleted transmittal form {$ref} and unlinked ".$linkedVehicles->count().' vehicle(s).',
                subject: null,
                subjectLabel: $ref,
                beforeState: ['id' => $row['id'], 'type' => $row['type'] ?? null, 'status' => $row['status'] ?? null],
                afterState: null,
                undoHandler: 'undo_transmittal_deleted',
                undoPayload: [
                    'transmittal' => $row,
                    'signed_archive' => $signedArchive,
                    'bank_archive' => $bankArchive,
                    'vehicles' => $vehicleSnapshots,
                ],
                actor: $request->user(),
                request: $request,
            );
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        return redirect()->route('customer-transmittals.index')->with('success', "Transmittal {$ref} was deleted.");
    }

    public function destroyShortPaymentDraft(Request $request, ShortPaymentDraft $draft): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $request->validate(['password' => ['required', 'string', 'current_password']]);

        DB::transaction(function () use ($draft, $request) {
            $locked = ShortPaymentDraft::query()->with('records:id,cs_no')->whereKey($draft->id)->lockForUpdate()->firstOrFail();
            $row = $locked->getAttributes();
            $recordIds = $locked->records->pluck('id')->all();
            $csList = $locked->records->pluck('cs_no')->filter()->implode(', ');
            $locked->records()->detach();
            $locked->delete();

            UserActivityLogger::record(
                module: 'RFP',
                action: 'rfp.short_payment_draft.deleted',
                description: "Deleted Short Payment draft #{$row['id']} ({$csList}).",
                subject: null,
                subjectLabel: $csList ?: ("Draft #{$row['id']}"),
                beforeState: ['id' => $row['id'], 'status' => $row['status'], 'record_ids' => $recordIds],
                afterState: null,
                undoHandler: 'restore_short_payment_draft',
                undoPayload: ['row' => $row, 'record_ids' => $recordIds],
                actor: $request->user(),
                request: $request,
            );
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        return back()->with('success', 'Short Payment draft was deleted.');
    }

    public function undo(Request $request, PaymentRequest $rfp, AdminRecordMaintenance $maintenance): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $data = $request->validate(['state_token' => ['required', 'string', 'size:64'], 'password' => ['required', 'current_password']]);
        $beforeRfp = $rfp->only(['status', 'approved_by', 'approved_date', 'closed_by', 'closed_at', 'finished_by', 'finished_at', 'short_payment_decision', 'short_payment_decided_by', 'short_payment_decided_at', 'short_payment_decision_notes', 'notes']);
        $beforeVehicles = [];
        foreach ($rfp->items()->with('record')->get() as $it) {
            if ($it->record) {
                $beforeVehicles[$it->record->id] = $it->record->only(['status', 'short_payment_status', 'short_payment_amount', 'request_series_code']);
            }
        }
        $target = $maintenance->undo($rfp, $request->user(), $data['state_token']);

        UserActivityLogger::record(
            module: 'RFP',
            action: 'rfp.undo',
            description: 'IT Admin moved request '.($rfp->request_series_code ?: $rfp->rfp_number)." back from {$beforeRfp['status']} to {$target}.",
            subject: $rfp,
            subjectLabel: $rfp->request_series_code ?: $rfp->rfp_number,
            beforeState: ['status' => $beforeRfp['status']],
            afterState: ['status' => $target],
            undoHandler: 'undo_rfp_state',
            undoPayload: [
                'rfp_id' => $rfp->id,
                'before' => $beforeRfp,
                'vehicles' => $beforeVehicles,
            ],
            actor: $request->user(),
            request: $request,
        );

        return back()->with('success', "Request {$rfp->rfp_number} moved back to {$target}. Linked vehicle statuses were updated.");
    }

    public function destroy(Request $request, PaymentRequest $rfp, AdminRecordMaintenance $maintenance): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $data = $request->validate([
            'state_token' => ['required', 'string', 'size:64'],
            'password' => ['required', 'string', 'current_password'],
        ]);
        $maintenance->remove($rfp, $request->user(), $data['state_token']);

        return redirect()->route('lto.index')->with('success', "Request {$rfp->rfp_number} was removed. Its vehicle records were kept.");
    }
}
