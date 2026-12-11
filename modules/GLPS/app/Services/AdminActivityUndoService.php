<?php

namespace App\Services;

use App\Models\AreaFeeRate;
use App\Models\AreaTransferDocument;
use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\DealerReceiptDocument;
use App\Models\DealershipBranch;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\ScopedFeeRate;
use App\Models\ShortPaymentDraft;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Models\VehicleRegistrationDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Universal transactional undo dispatcher accessible strictly to active IT Admin accounts. */
class AdminActivityUndoService
{
    public function __construct(
        private readonly VehicleRegistrationWorkflow $registrationWorkflow,
    ) {}

    public function undo(UserActivityLog $log, User $admin, ?string $notes = null): string
    {
        if (! $admin->isITAdmin() || strtolower(trim((string) $admin->status)) !== 'active') {
            abort(403, 'Only active IT Admin accounts can undo logged user actions.');
        }

        $summary = DB::transaction(function () use ($log, $admin, $notes): string {
            $locked = UserActivityLog::query()->whereKey($log->id)->lockForUpdate()->firstOrFail();
            if ($locked->undone_at !== null) {
                throw ValidationException::withMessages([
                    'undo' => 'This action has already been undone.',
                ]);
            }
            if (! $locked->canBeUndone()) {
                throw ValidationException::withMessages([
                    'undo' => 'This logged action does not support automatic undo.',
                ]);
            }

            $payload = is_array($locked->undo_payload) ? $locked->undo_payload : [];
            $result = match ($locked->undo_handler) {
                'delete_short_payment_draft' => $this->undoShortPaymentDraftCreated($payload),
                'restore_short_payment_draft' => $this->restoreShortPaymentDraft($payload),
                'undo_vehicle_created' => $this->undoVehicleCreated($payload),
                'undo_vehicle_updated' => $this->undoVehicleUpdated($payload, $admin),
                'undo_vehicle_deleted' => $this->undoVehicleDeleted($payload),
                'undo_vehicle_imported' => $this->undoVehicleImported($payload),
                'undo_original_cr' => $this->undoOriginalCr($payload, $admin),
                'undo_bank_transmittal' => $this->undoBankTransmittal($payload),
                'undo_rfp_created' => $this->undoRfpCreated($payload),
                'undo_rfp_deleted' => $this->undoRfpDeleted($payload),
                'undo_rfp_state' => $this->undoRfpState($payload),
                'undo_registration_document_uploaded' => $this->undoRegistrationDocUploaded($payload),
                'undo_registration_document_undone' => $this->undoRegistrationDocUndone($payload),
                'undo_registration_item_state' => $this->undoRegistrationItemState($payload, $admin),
                'undo_imported_document_uploaded' => $this->undoImportedDocUploaded($payload),
                'undo_imported_document_undone' => $this->undoImportedDocUndone($payload),
                'undo_transfer_created' => $this->undoTransferCreated($payload),
                'undo_transfer_state' => $this->undoTransferState($payload),
                'undo_transfer_deleted' => $this->undoTransferDeleted($payload),
                'undo_transmittal_created' => $this->undoTransmittalCreated($payload),
                'undo_transmittal_state' => $this->undoTransmittalState($payload),
                'undo_transmittal_deleted' => $this->undoTransmittalDeleted($payload),
                'undo_dealer_receipt_state' => $this->undoDealerReceiptState($payload),
                'undo_dealer_receipt_document_uploaded' => $this->undoDealerReceiptDocUploaded($payload),
                'undo_dealer_receipt_document_undone' => $this->undoDealerReceiptDocUndone($payload),
                'undo_fee_row_updated' => $this->undoFeeRowUpdated($payload),
                'undo_area_fee_updated' => $this->undoAreaFeeUpdated($payload),
                'undo_branch_created' => $this->undoBranchCreated($payload),
                'undo_user_created' => $this->undoUserCreated($payload, $admin),
                'undo_user_updated' => $this->undoUserUpdated($payload),
                'undo_user_deleted' => $this->undoUserDeleted($payload),
                'undo_profile_updated' => $this->undoProfileUpdated($payload),
                default => throw ValidationException::withMessages([
                    'undo' => "Unsupported undo handler '{$locked->undo_handler}'.",
                ]),
            };

            $locked->update([
                'undone_at' => now(),
                'undone_by' => $admin->id,
                'undone_by_name' => $admin->name,
                'undo_notes' => filled($notes) ? trim((string) $notes) : null,
            ]);

            return $result;
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        UserActivityLogger::record(
            module: 'Admin',
            action: 'admin.activity.undone',
            description: "Undid log #{$log->id} ({$log->action}): {$summary}",
            subject: $log,
            subjectLabel: $log->subject_label ?: ("Log #{$log->id}"),
            beforeState: ['undone_log_id' => $log->id, 'original_action' => $log->action],
            afterState: ['summary' => $summary, 'notes' => $notes],
            actor: $admin,
        );

        return $summary;
    }

    private function undoShortPaymentDraftCreated(array $payload): string
    {
        $draft = ShortPaymentDraft::query()->lockForUpdate()->find($payload['draft_id'] ?? 0);
        if (! $draft) {
            return 'Short Payment draft was already removed.';
        }
        if ($draft->status === ShortPaymentDraft::STATUS_GENERATED) {
            throw ValidationException::withMessages(['undo' => 'Cannot remove a draft that already generated an RFP. Undo the RFP first.']);
        }
        $draft->records()->detach();
        $draft->delete();

        return "Removed pending Short Payment draft #{$draft->id}.";
    }

    private function restoreShortPaymentDraft(array $payload): string
    {
        $row = is_array($payload['row'] ?? null) ? $payload['row'] : null;
        if (! $row) {
            throw ValidationException::withMessages(['undo' => 'Draft snapshot missing.']);
        }
        $recordIds = array_values(array_unique(array_map('intval', (array) ($payload['record_ids'] ?? []))));
        if (! ShortPaymentDraft::query()->whereKey($row['id'] ?? 0)->exists()) {
            DB::table('short_payment_drafts')->insert($row);
        }
        $existingRecords = LtoRecord::query()->whereKey($recordIds)->pluck('id')->all();
        foreach ($existingRecords as $rid) {
            DB::table('short_payment_draft_records')->insertOrIgnore([
                'short_payment_draft_id' => $row['id'],
                'lto_record_id' => $rid,
            ]);
        }

        return "Restored Short Payment draft #{$row['id']}.";
    }

    private function undoVehicleCreated(array $payload): string
    {
        $record = LtoRecord::query()->lockForUpdate()->find($payload['record_id'] ?? 0);
        if (! $record) {
            return 'Vehicle record was already removed.';
        }
        if ($record->paymentRequestItems()->exists()) {
            throw ValidationException::withMessages(['undo' => 'Vehicle is linked to an RFP. Undo or delete the RFP first.']);
        }
        $cs = $record->cs_no;
        $record->delete();

        return "Removed created vehicle CS #{$cs}.";
    }

    private function undoVehicleUpdated(array $payload, User $admin): string
    {
        $record = LtoRecord::query()->lockForUpdate()->find($payload['record_id'] ?? 0);
        if (! $record) {
            throw ValidationException::withMessages(['undo' => 'Vehicle record no longer exists.']);
        }
        $before = is_array($payload['before'] ?? null) ? $payload['before'] : [];
        if ($before === []) {
            throw ValidationException::withMessages(['undo' => 'No prior field values available to restore.']);
        }
        $current = $record->only(array_keys($before));
        $updates = $before;
        if (array_key_exists('before_status', $payload) && $payload['before_status'] !== null) {
            $updates['status'] = $payload['before_status'];
        }
        $updates['updated_by'] = $admin->id;
        $record->update($updates);

        LtoRecordEditHistoryService::recordChanges(
            $record,
            $current,
            $record->only(array_keys($before)),
            $admin,
            'admin_undo',
            array_keys($before),
        );

        if (! empty($payload['sync_registration']) || array_key_exists('has_physical_plate', $before)) {
            $this->registrationWorkflow->syncRegistrationCompletion($record, $admin);
        }

        return "Restored previous field value(s) on vehicle CS #{$record->cs_no}.";
    }

    private function undoVehicleDeleted(array $payload): string
    {
        $row = is_array($payload['row'] ?? null) ? $payload['row'] : null;
        if (! $row || empty($row['id'])) {
            throw ValidationException::withMessages(['undo' => 'Vehicle snapshot missing.']);
        }
        if (LtoRecord::query()->whereKey($row['id'])->exists()) {
            return "Vehicle #{$row['id']} already exists.";
        }
        DB::table('lto_records')->insert($row);
        foreach ((array) ($payload['item_ids'] ?? []) as $itemId) {
            DB::table('payment_request_items')->where('id', $itemId)->whereNull('lto_record_id')->update(['lto_record_id' => $row['id']]);
        }

        return 'Restored deleted vehicle CS #'.($row['cs_no'] ?? $row['id']).'.';
    }

    private function undoVehicleImported(array $payload): string
    {
        $createdIds = array_values(array_map('intval', (array) ($payload['created_ids'] ?? [])));
        $updatedBefore = is_array($payload['updated_before'] ?? null) ? $payload['updated_before'] : [];
        $deletedCount = 0;
        if ($createdIds !== []) {
            $linked = PaymentRequestItem::query()->whereIn('lto_record_id', $createdIds)->exists();
            if ($linked) {
                throw ValidationException::withMessages(['undo' => 'One or more imported vehicles are already linked to an RFP. Remove those RFPs first.']);
            }
            foreach (LtoRecord::query()->whereKey($createdIds)->lockForUpdate()->get() as $rec) {
                $rec->delete();
                $deletedCount++;
            }
        }
        $restoredCount = 0;
        foreach ($updatedBefore as $recId => $attrs) {
            if (is_array($attrs)) {
                $rec = LtoRecord::query()->lockForUpdate()->find((int) $recId);
                if ($rec) {
                    DB::table('lto_records')->where('id', $rec->id)->update($attrs);
                    $restoredCount++;
                }
            }
        }

        return "Undid vehicle import (removed {$deletedCount} created, restored {$restoredCount} updated).";
    }

    private function undoOriginalCr(array $payload, User $admin): string
    {
        $record = LtoRecord::query()->lockForUpdate()->find($payload['record_id'] ?? 0);
        if (! $record) {
            throw ValidationException::withMessages(['undo' => 'Vehicle record no longer exists.']);
        }
        $before = is_array($payload['before'] ?? null) ? $payload['before'] : [];
        $prevBool = (bool) ($before['has_original_cr'] ?? false);
        $currentBool = (bool) $record->has_original_cr;
        $record->update([
            'has_original_cr' => $prevBool,
            'original_cr_confirmed_at' => $before['original_cr_confirmed_at'] ?? null,
            'original_cr_confirmed_by' => $before['original_cr_confirmed_by'] ?? null,
            'updated_by' => $admin->id,
        ]);
        PaymentRequestItem::query()->where('lto_record_id', $record->id)->update(['has_original_cr' => $prevBool]);
        LtoRecordEditHistoryService::recordChanges(
            $record,
            ['has_original_cr' => $currentBool],
            ['has_original_cr' => $prevBool],
            $admin,
            'admin_undo',
            ['has_original_cr'],
        );

        return "Restored Original CR state for vehicle CS #{$record->cs_no}.";
    }

    private function undoBankTransmittal(array $payload): string
    {
        $records = is_array($payload['records'] ?? null) ? $payload['records'] : [];
        $count = 0;
        foreach ($records as $recordId => $before) {
            if (! is_array($before)) {
                continue;
            }
            $updated = DB::table('lto_records')->where('id', (int) $recordId)->update([
                'bank_transmittal_completed_at' => $before['bank_transmittal_completed_at'] ?? null,
                'bank_transmittal_completed_by' => $before['bank_transmittal_completed_by'] ?? null,
            ]);
            if ($updated >= 0) {
                $count++;
            }
        }
        if (! empty($payload['transmittal_id']) && array_key_exists('transmittal_before', $payload) && is_array($payload['transmittal_before'])) {
            DB::table('customer_transmittals')->where('id', (int) $payload['transmittal_id'])->update($payload['transmittal_before']);
            if (! empty($payload['archived_bank_receipt'])) {
                UserActivityLogger::restoreArchivedFile($payload['archived_bank_receipt']);
            }
        }

        return "Restored Bank/Company Transmittal status for {$count} vehicle(s).";
    }

    private function undoRfpCreated(array $payload): string
    {
        $rfp = PaymentRequest::query()->lockForUpdate()->find($payload['rfp_id'] ?? 0);
        $label = $rfp?->request_series_code ?: ($rfp?->rfp_number ?: ('RFP #'.($payload['rfp_id'] ?? '')));
        if ($rfp) {
            if ($rfp->shortPaymentRfps()->exists()) {
                throw ValidationException::withMessages(['undo' => 'Delete or undo linked Short Payment RFP(s) first.']);
            }
            $rfp->delete();
        }
        foreach ((array) ($payload['vehicles'] ?? []) as $recId => $before) {
            if (is_array($before)) {
                DB::table('lto_records')->where('id', (int) $recId)->update($before);
            }
        }
        if (! empty($payload['source_rfp_id']) && array_key_exists('source_rfp_notes', $payload)) {
            DB::table('payment_requests')->where('id', (int) $payload['source_rfp_id'])->update([
                'notes' => $payload['source_rfp_notes'],
            ]);
        }
        foreach ((array) ($payload['short_payment_drafts'] ?? []) as $draftRef) {
            if (is_array($draftRef) && ! empty($draftRef['id'])) {
                DB::table('short_payment_drafts')->where('id', (int) $draftRef['id'])->update([
                    'status' => $draftRef['previous_status'] ?? ShortPaymentDraft::STATUS_DRAFT,
                    'previewed_at' => $draftRef['previous_previewed_at'] ?? null,
                    'generated_rfp_id' => null,
                    'generated_at' => null,
                ]);
            }
        }

        return "Removed generated request {$label} and restored linked vehicle state.";
    }

    private function undoRfpDeleted(array $payload): string
    {
        $row = is_array($payload['rfp'] ?? null) ? $payload['rfp'] : null;
        if (! $row || empty($row['id'])) {
            throw ValidationException::withMessages(['undo' => 'RFP snapshot missing.']);
        }
        if (! PaymentRequest::query()->whereKey($row['id'])->exists()) {
            DB::table('payment_requests')->insert($row);
        }
        foreach ((array) ($payload['items'] ?? []) as $itemRow) {
            if (is_array($itemRow) && ! empty($itemRow['id']) && ! PaymentRequestItem::query()->whereKey($itemRow['id'])->exists()) {
                DB::table('payment_request_items')->insert($itemRow);
            }
        }
        foreach ((array) ($payload['documents'] ?? []) as $docInfo) {
            if (is_array($docInfo) && is_array($docInfo['row'] ?? null)) {
                UserActivityLogger::restoreArchivedFile($docInfo['archive'] ?? null);
                if (! VehicleRegistrationDocument::query()->whereKey($docInfo['row']['id'] ?? 0)->exists()) {
                    DB::table('vehicle_registration_documents')->insert($docInfo['row']);
                }
            }
        }
        foreach ((array) ($payload['vehicles'] ?? []) as $recId => $before) {
            if (is_array($before)) {
                DB::table('lto_records')->where('id', (int) $recId)->update($before);
            }
        }

        return 'Restored deleted RFP '.($row['request_series_code'] ?: $row['rfp_number']).'.';
    }

    private function undoRfpState(array $payload): string
    {
        $rfps = is_array($payload['rfps'] ?? null) ? $payload['rfps'] : [];
        if (empty($rfps) && ! empty($payload['rfp_id']) && is_array($payload['before'] ?? null)) {
            $rfps[$payload['rfp_id']] = $payload['before'];
        }
        $count = 0;
        foreach ($rfps as $rfpId => $before) {
            if (is_array($before) && PaymentRequest::query()->whereKey((int) $rfpId)->exists()) {
                DB::table('payment_requests')->where('id', (int) $rfpId)->update($before);
                $count++;
            }
        }
        foreach ((array) ($payload['vehicles'] ?? []) as $recId => $before) {
            if (is_array($before)) {
                DB::table('lto_records')->where('id', (int) $recId)->update($before);
            }
        }
        foreach ((array) ($payload['items'] ?? []) as $itemId => $before) {
            if (is_array($before)) {
                DB::table('payment_request_items')->where('id', (int) $itemId)->update($before);
            }
        }

        return "Restored previous state for {$count} RFP(s).";
    }

    private function undoRegistrationDocUploaded(array $payload): string
    {
        $doc = VehicleRegistrationDocument::query()->lockForUpdate()->find($payload['document_id'] ?? 0);
        if ($doc) {
            $doc->delete();
        }
        if (! empty($payload['previous_document_row']) && is_array($payload['previous_document_row'])) {
            UserActivityLogger::restoreArchivedFile($payload['previous_document_archive'] ?? null);
            DB::table('vehicle_registration_documents')->insertOrIgnore($payload['previous_document_row']);
        }
        if (! empty($payload['item_id']) && is_array($payload['item_before'] ?? null)) {
            DB::table('payment_request_items')->where('id', (int) $payload['item_id'])->update($payload['item_before']);
        }
        if (! empty($payload['record_id']) && is_array($payload['record_before'] ?? null)) {
            DB::table('lto_records')->where('id', (int) $payload['record_id'])->update($payload['record_before']);
        }
        if (! empty($payload['rfp_id']) && is_array($payload['rfp_before'] ?? null)) {
            DB::table('payment_requests')->where('id', (int) $payload['rfp_id'])->update($payload['rfp_before']);
        }

        return 'Undid registration document upload and restored previous vehicle/RFP state.';
    }

    private function undoRegistrationDocUndone(array $payload): string
    {
        $row = is_array($payload['document_row'] ?? null) ? $payload['document_row'] : null;
        if (! $row) {
            throw ValidationException::withMessages(['undo' => 'Document snapshot missing.']);
        }
        UserActivityLogger::restoreArchivedFile($payload['archive'] ?? null);
        if (! VehicleRegistrationDocument::query()->whereKey($row['id'] ?? 0)->exists()) {
            DB::table('vehicle_registration_documents')->insert($row);
        }
        if (! empty($payload['item_id']) && is_array($payload['item_before'] ?? null)) {
            DB::table('payment_request_items')->where('id', (int) $payload['item_id'])->update($payload['item_before']);
        }
        if (! empty($payload['record_id']) && is_array($payload['record_before'] ?? null)) {
            DB::table('lto_records')->where('id', (int) $payload['record_id'])->update($payload['record_before']);
        }
        if (! empty($payload['rfp_id']) && is_array($payload['rfp_before'] ?? null)) {
            DB::table('payment_requests')->where('id', (int) $payload['rfp_id'])->update($payload['rfp_before']);
        }

        return 'Restored undone registration document.';
    }

    private function undoRegistrationItemState(array $payload, User $admin): string
    {
        if (! empty($payload['item_id']) && is_array($payload['item_before'] ?? null)) {
            DB::table('payment_request_items')->where('id', (int) $payload['item_id'])->update($payload['item_before']);
        }
        if (! empty($payload['record_id']) && is_array($payload['record_before'] ?? null)) {
            $rec = LtoRecord::query()->lockForUpdate()->find((int) $payload['record_id']);
            if ($rec) {
                $before = $payload['record_before'];
                $tracked = array_values(array_intersect(array_keys($before), LtoRecordEditHistoryService::trackedFields()));
                $current = $rec->only($tracked);
                DB::table('lto_records')->where('id', $rec->id)->update($before);
                if ($tracked !== []) {
                    $rec->refresh();
                    LtoRecordEditHistoryService::recordChanges($rec, $current, $rec->only($tracked), $admin, 'admin_undo', $tracked);
                }
            }
        }
        if (! empty($payload['rfp_id']) && is_array($payload['rfp_before'] ?? null)) {
            DB::table('payment_requests')->where('id', (int) $payload['rfp_id'])->update($payload['rfp_before']);
        }

        return 'Restored previous registration item state.';
    }

    private function undoImportedDocUploaded(array $payload): string
    {
        $doc = ImportedRegistrationDocument::query()->lockForUpdate()->find($payload['document_id'] ?? 0);
        if ($doc) {
            $doc->delete();
        }
        if (! empty($payload['previous_document_row']) && is_array($payload['previous_document_row'])) {
            UserActivityLogger::restoreArchivedFile($payload['previous_document_archive'] ?? null);
            DB::table('imported_registration_documents')->insertOrIgnore($payload['previous_document_row']);
        }
        if (! empty($payload['record_id']) && is_array($payload['record_before'] ?? null)) {
            DB::table('lto_records')->where('id', (int) $payload['record_id'])->update($payload['record_before']);
        }

        return 'Undid imported registration document upload.';
    }

    private function undoImportedDocUndone(array $payload): string
    {
        $row = is_array($payload['document_row'] ?? null) ? $payload['document_row'] : null;
        if (! $row) {
            throw ValidationException::withMessages(['undo' => 'Document snapshot missing.']);
        }
        UserActivityLogger::restoreArchivedFile($payload['archive'] ?? null);
        if (! ImportedRegistrationDocument::query()->whereKey($row['id'] ?? 0)->exists()) {
            DB::table('imported_registration_documents')->insert($row);
        }
        if (! empty($payload['record_id']) && is_array($payload['record_before'] ?? null)) {
            DB::table('lto_records')->where('id', (int) $payload['record_id'])->update($payload['record_before']);
        }

        return 'Restored undone imported registration document.';
    }

    private function undoTransferCreated(array $payload): string
    {
        $ids = array_values(array_map('intval', (array) ($payload['transfer_ids'] ?? [])));
        if ($ids !== []) {
            AreaTransferRequest::query()->whereKey($ids)->delete();
        }
        foreach ((array) ($payload['vehicles'] ?? []) as $recId => $before) {
            if (is_array($before)) {
                DB::table('lto_records')->where('id', (int) $recId)->update($before);
            }
        }

        return 'Removed created area transfer request(s) and restored vehicle transfer state.';
    }

    private function undoTransferState(array $payload): string
    {
        if (! empty($payload['created_retry_id'])) {
            AreaTransferRequest::query()->whereKey((int) $payload['created_retry_id'])->delete();
        }
        if (! empty($payload['added_document_ids'])) {
            AreaTransferDocument::query()->whereKey((array) $payload['added_document_ids'])->delete();
        }
        if (! empty($payload['transfer_id']) && is_array($payload['transfer_before'] ?? null)) {
            DB::table('area_transfer_requests')->where('id', (int) $payload['transfer_id'])->update($payload['transfer_before']);
        }
        if (! empty($payload['record_id']) && is_array($payload['record_before'] ?? null)) {
            DB::table('lto_records')->where('id', (int) $payload['record_id'])->update($payload['record_before']);
        }
        foreach ((array) ($payload['rfps'] ?? []) as $rfpId => $before) {
            if (is_array($before)) {
                DB::table('payment_requests')->where('id', (int) $rfpId)->update($before);
            }
        }

        return 'Restored previous area transfer state.';
    }

    private function undoTransferDeleted(array $payload): string
    {
        $row = is_array($payload['transfer'] ?? null) ? $payload['transfer'] : null;
        if (! $row || empty($row['id'])) {
            throw ValidationException::withMessages(['undo' => 'Transfer snapshot missing.']);
        }
        if (! AreaTransferRequest::query()->whereKey($row['id'])->exists()) {
            DB::table('area_transfer_requests')->insert($row);
        }
        foreach ((array) ($payload['documents'] ?? []) as $docInfo) {
            if (is_array($docInfo) && is_array($docInfo['row'] ?? null)) {
                UserActivityLogger::restoreArchivedFile($docInfo['archive'] ?? null);
                DB::table('area_transfer_documents')->insertOrIgnore($docInfo['row']);
            }
        }
        if (! empty($payload['record_id']) && is_array($payload['record_before'] ?? null)) {
            DB::table('lto_records')->where('id', (int) $payload['record_id'])->update($payload['record_before']);
        }

        return "Restored deleted area transfer #{$row['id']}.";
    }

    private function undoTransmittalCreated(array $payload): string
    {
        $transmittal = CustomerTransmittal::query()->lockForUpdate()->find($payload['transmittal_id'] ?? 0);
        $ref = $transmittal?->reference() ?: ('Transmittal #'.($payload['transmittal_id'] ?? ''));
        foreach ((array) ($payload['vehicles'] ?? []) as $recId => $before) {
            if (is_array($before)) {
                DB::table('lto_records')->where('id', (int) $recId)->update($before);
            }
        }
        if ($transmittal) {
            $transmittal->delete();
        }

        return "Removed created transmittal {$ref} and unlinked vehicle(s).";
    }

    private function undoTransmittalState(array $payload): string
    {
        if (! empty($payload['transmittal_id']) && is_array($payload['transmittal_before'] ?? null)) {
            UserActivityLogger::restoreArchivedFile($payload['archive'] ?? null);
            DB::table('customer_transmittals')->where('id', (int) $payload['transmittal_id'])->update($payload['transmittal_before']);
        }
        foreach ((array) ($payload['vehicles'] ?? []) as $recId => $before) {
            if (is_array($before)) {
                DB::table('lto_records')->where('id', (int) $recId)->update($before);
            }
        }

        return 'Restored previous transmittal state.';
    }

    private function undoTransmittalDeleted(array $payload): string
    {
        $row = is_array($payload['transmittal'] ?? null) ? $payload['transmittal'] : null;
        if (! $row || empty($row['id'])) {
            throw ValidationException::withMessages(['undo' => 'Transmittal snapshot missing.']);
        }
        UserActivityLogger::restoreArchivedFile($payload['signed_archive'] ?? null);
        UserActivityLogger::restoreArchivedFile($payload['bank_archive'] ?? null);
        if (! CustomerTransmittal::query()->whereKey($row['id'])->exists()) {
            DB::table('customer_transmittals')->insert($row);
        }
        foreach ((array) ($payload['vehicles'] ?? []) as $recId => $before) {
            if (is_array($before)) {
                DB::table('lto_records')->where('id', (int) $recId)->update($before);
            }
        }

        return "Restored deleted transmittal #{$row['id']}.";
    }

    private function undoDealerReceiptState(array $payload): string
    {
        if (! empty($payload['record_id']) && is_array($payload['record_before'] ?? null)) {
            DB::table('lto_records')->where('id', (int) $payload['record_id'])->update($payload['record_before']);
        }

        return 'Restored previous dealer receipt confirmation state.';
    }

    private function undoDealerReceiptDocUploaded(array $payload): string
    {
        $doc = DealerReceiptDocument::query()->lockForUpdate()->find($payload['document_id'] ?? 0);
        if ($doc) {
            $doc->delete();
        }
        if (! empty($payload['previous_document_row']) && is_array($payload['previous_document_row'])) {
            UserActivityLogger::restoreArchivedFile($payload['previous_document_archive'] ?? null);
            DB::table('dealer_receipt_documents')->insertOrIgnore($payload['previous_document_row']);
        }
        if (! empty($payload['record_id']) && is_array($payload['record_before'] ?? null)) {
            DB::table('lto_records')->where('id', (int) $payload['record_id'])->update($payload['record_before']);
        }

        return 'Undid dealer receipt document upload.';
    }

    private function undoDealerReceiptDocUndone(array $payload): string
    {
        $row = is_array($payload['document_row'] ?? null) ? $payload['document_row'] : null;
        if (! $row) {
            throw ValidationException::withMessages(['undo' => 'Document snapshot missing.']);
        }
        UserActivityLogger::restoreArchivedFile($payload['archive'] ?? null);
        DB::table('dealer_receipt_documents')->insertOrIgnore($row);
        if (! empty($payload['record_id']) && is_array($payload['record_before'] ?? null)) {
            DB::table('lto_records')->where('id', (int) $payload['record_id'])->update($payload['record_before']);
        }

        return 'Restored undone dealer receipt document.';
    }

    private function undoFeeRowUpdated(array $payload): string
    {
        $fee = ModelFeeReference::query()->lockForUpdate()->find($payload['fee_id'] ?? 0);
        if (! $fee || ! is_array($payload['before'] ?? null)) {
            throw ValidationException::withMessages(['undo' => 'Fee reference row or snapshot missing.']);
        }
        DB::table('model_fee_references')->where('id', $fee->id)->update($payload['before']);
        RfpRates::invalidateModelFeeSyncCache();

        return "Restored previous fee values for {$fee->brand} {$fee->model} ({$fee->region}).";
    }

    private function undoAreaFeeUpdated(array $payload): string
    {
        if (! empty($payload['area_fee_id']) && is_array($payload['area_before'] ?? null)) {
            DB::table('area_fee_rates')->where('id', (int) $payload['area_fee_id'])->update($payload['area_before']);
        }
        foreach ((array) ($payload['scoped_before'] ?? []) as $row) {
            if (is_array($row)) {
                DB::table('scoped_fee_rates')->updateOrInsert(
                    ['area' => $row['area'], 'brand' => $row['brand'], 'branch' => $row['branch']],
                    $row,
                );
            }
        }
        RfpRates::invalidateModelFeeSyncCache();

        return 'Restored previous area fee preset values.';
    }

    private function undoBranchCreated(array $payload): string
    {
        $branch = DealershipBranch::query()->lockForUpdate()->find($payload['branch_id'] ?? 0);
        $name = $branch?->branch ?: ($payload['branch_name'] ?? '');
        if ($branch) {
            $branch->delete();
        }
        if (! empty($payload['created_gm_user_id'])) {
            User::query()->whereKey((int) $payload['created_gm_user_id'])->delete();
        }

        return "Removed created dealership branch {$name}.";
    }

    private function undoUserCreated(array $payload, User $admin): string
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        if ($userId === $admin->id) {
            throw ValidationException::withMessages(['undo' => 'You cannot delete your own account.']);
        }
        $user = User::query()->lockForUpdate()->find($userId);
        if (! $user) {
            return 'User account was already removed.';
        }
        $name = $user->name;
        $user->delete();

        return "Removed created user account {$name}.";
    }

    private function undoUserUpdated(array $payload): string
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $user = User::query()->lockForUpdate()->find($userId);
        if (! $user) {
            throw ValidationException::withMessages(['undo' => 'User account no longer exists.']);
        }
        $updates = is_array($payload['attributes'] ?? null) ? $payload['attributes'] : [];
        if (! empty($payload['restore_password_hash'])) {
            $updates['password'] = $payload['restore_password_hash'];
        }
        if ($updates !== []) {
            DB::table('users')->where('id', $user->id)->update($updates);
        }

        return "Restored previous settings for user {$user->name}.";
    }

    private function undoUserDeleted(array $payload): string
    {
        $row = is_array($payload['row'] ?? null) ? $payload['row'] : null;
        if (! $row || empty($row['id'])) {
            throw ValidationException::withMessages(['undo' => 'User snapshot missing.']);
        }
        if (! User::query()->whereKey($row['id'])->exists()) {
            DB::table('users')->insert($row);
        }

        return 'Restored deleted user account '.($row['name'] ?? $row['id']).'.';
    }

    private function undoProfileUpdated(array $payload): string
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        if ($userId > 0 && is_array($payload['before'] ?? null)) {
            DB::table('users')->where('id', $userId)->update($payload['before']);
        }

        return 'Restored previous profile details.';
    }
}
