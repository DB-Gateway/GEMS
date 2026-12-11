<?php

namespace App\Services;

use App\Models\CustomerTransmittal;
use App\Models\DealerReceiptDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Support\VehicleFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class CustomerTransmittalWorkflow
{
    public function __construct(private readonly LtoRequestWorkflow $workflow) {}

    public function canManage(?User $user): bool
    {
        return $user && strtolower(trim((string) $user->status)) === 'active'
            && ($user->isLTOStaff() || $user->isLTOSupervisor());
    }

    public function canMutateForm(User $user, CustomerTransmittal $form): bool
    {
        if (! $this->canManage($user)) {
            return false;
        }
        if ($form->isTransferred()) {
            return $user->isLTOSupervisor() && $user->assignedArea() === ($form->document_plan['from_area'] ?? null);
        }
        if (! $form->isIndependentCnc()) {
            return true;
        }

        $origin = $this->cncPreparationArea($form);
        if ($origin !== null) {
            return $user->assignedArea() === $origin;
        }

        // Previously signed CNC forms stay with the area that sent them.
        return ! $form->isTransmitted() || ! $this->incomingTransferCustomerUnits($user)
            ->where('lto_records.original_cr_transmittal_id', $form->id)->exists();
    }

    private function cncPreparationArea(CustomerTransmittal $form): ?string
    {
        $area = $form->document_plan['origin_area'] ?? null;
        if ($area !== null || $form->isTransmitted()) {
            return $area;
        }

        // Pick up unsigned forms prepared before the origin area owned this step.
        $records = $form->linkedRecords()->loadMissing('latestAcceptedTransferRequest');
        $origins = $records->map(fn (LtoRecord $record) => RfpRates::canonicalArea((string) $record->latestAcceptedTransferRequest?->from_area))->unique();

        return $origins->count() === 1 && filled($origins->first()) ? $origins->first() : null;
    }

    public function canPrepareTransferred(User $user, LtoRecord $record): bool
    {
        $transfer = $record->latestAcceptedTransferRequest;

        return $this->canManage($user) && $user->isLTOSupervisor()
            && $transfer !== null && $user->assignedArea() !== null
            && $user->assignedArea() === RfpRates::canonicalArea((string) $transfer->to_area)
            && $user->assignedArea() === RfpRates::canonicalArea((string) $record->region)
            && $record->customer_transmittal_id === null && $record->has_original_cr && $record->has_physical_plate
            && $this->readyUnits(LtoRecord::query(), $user)->whereKey($record->id)->exists();
    }

    public function incomingTransferCustomerUnits(User $user): Builder
    {
        $query = LtoRecord::query();
        if (! $this->canManage($user) || $user->assignedArea() === null) {
            return $query->whereRaw('1 = 0');
        }

        $area = $user->assignedArea();
        $aliases = $this->workflow->areaAliases($area);

        return $query->whereHas('latestAcceptedTransferRequest', fn (Builder $transfer) => $transfer
            ->whereIn(DB::raw('UPPER(TRIM(area_transfer_requests.from_area))'), $aliases))
            ->whereHas('customerTransmittal', fn (Builder $form) => $this->signedTransferredTo($form, $area));
    }

    public function canReceiveTransferred(User $user, LtoRecord $record): bool
    {
        return $this->incomingTransferCustomerUnits($user)->whereKey($record->id)->exists();
    }

    public function isTransferredFormRecipient(User $user, CustomerTransmittal $form): bool
    {
        return $form->isTransferred() && $form->isTransmitted()
            && $this->canManage($user) && $user->assignedArea() !== null
            && $user->assignedArea() === ($form->document_plan['to_area'] ?? null);
    }

    public function transferredReceiptPendingLabel(User $user, CustomerTransmittal $form): string
    {
        return $this->isTransferredFormRecipient($user, $form)
            ? 'Awaiting Customer Confirmation'
            : 'Returned to '.$form->document_plan['to_area'];
    }

    private function signedTransferredTo(Builder $form, string $area): Builder
    {
        return $form->where('customer_transmittals.type', CustomerTransmittal::TYPE_TRANSFERRED)
            ->where('customer_transmittals.document_plan->to_area', $area)
            ->where('customer_transmittals.status', 'Transmitted')->whereNotNull('customer_transmittals.transmitted_at')
            ->whereNotNull('customer_transmittals.path')->where('customer_transmittals.path', '!=', '');
    }

    public function eligibleUnits(Builder $query, ?User $user = null): Builder
    {
        $local = $this->readyUnits(LtoRecord::query(), $user)->where(function (Builder $eligible) use ($user) {
            $eligible->where(fn (Builder $initial) => $initial->whereNull('lto_records.customer_transmittal_id')
                ->whereDoesntHave('latestAcceptedTransferRequest'))
                ->orWhere(fn (Builder $plateReady) => $this->applyPhysicalPlateEligibility($plateReady))
                ->orWhere(fn (Builder $originalCrReady) => $this->applyOriginalCrEligibility($originalCrReady))
                ->orWhere(fn (Builder $orCrReady) => $this->applyOrCrEligibility($orCrReady));

            if ($user?->isLTOSupervisor() && $user->assignedArea() !== null) {
                $eligible->orWhere(fn (Builder $transfer) => $this->scopeTransferredPreparation($transfer, $user->assignedArea()));
            }
        });

        return $query->where(function (Builder $eligible) use ($local, $user) {
            $eligible->whereIn('lto_records.id', $local->select('lto_records.id'));
            if ($user && $this->canManage($user)) {
                $eligible->orWhereIn('lto_records.id', $this->eligibleReturnedOriginalCrUnits($user)->select('lto_records.id'));
            }
        });
    }

    public function eligibleTransferredUnits(Builder $query, User $user): Builder
    {
        if (! $this->canManage($user) || ! $user->isLTOSupervisor() || $user->assignedArea() === null) {
            return $query->whereRaw('1 = 0');
        }

        return $this->scopeTransferredPreparation($this->readyUnits($query, $user), $user->assignedArea());
    }

    private function scopeTransferredPreparation(Builder $query, string $area): Builder
    {
        $aliases = $this->workflow->areaAliases($area);

        return $query->whereNull('lto_records.customer_transmittal_id')
            ->where('lto_records.has_original_cr', true)->where('lto_records.has_physical_plate', true)
            ->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $aliases)
            ->whereHas('latestAcceptedTransferRequest', fn (Builder $accepted) => $accepted
                ->whereIn(DB::raw('UPPER(TRIM(area_transfer_requests.to_area))'), $aliases)
                ->whereNotIn(DB::raw('UPPER(TRIM(area_transfer_requests.from_area))'), $aliases));
    }

    public function eligiblePhysicalPlateUnits(Builder $query, ?User $user = null): Builder
    {
        return $this->readyUnits($query, $user)
            ->where(fn (Builder $plateReady) => $this->applyPhysicalPlateEligibility($plateReady));
    }

    public function eligibleOriginalCrUnits(Builder $query, ?User $user = null): Builder
    {
        return $query->where(function (Builder $eligible) use ($user) {
            $eligible->where(fn (Builder $local) => $this->applyOriginalCrEligibility($this->readyUnits($local, $user)));
            if ($user && $this->canManage($user)) {
                $eligible->orWhereIn('lto_records.id', $this->eligibleReturnedOriginalCrUnits($user)->select('lto_records.id'));
            }
        });
    }

    private function eligibleReturnedOriginalCrUnits(User $user): Builder
    {
        return $this->readyUnits($this->incomingTransferCustomerUnits($user), null)
            ->whereNull('lto_records.original_cr_transmittal_id')
            ->where('lto_records.has_original_cr', true)
            ->where('lto_records.outstanding_balance', '>', 0);
    }

    public function eligibleOrCrUnits(Builder $query, ?User $user = null): Builder
    {
        return $this->readyUnits($query, $user)
            ->where(fn (Builder $orCrReady) => $this->applyOrCrEligibility($orCrReady));
    }

    public function eligible(LtoRecord $record, ?User $user = null): bool
    {
        if ($user && ! $this->canManage($user)) {
            return false;
        }

        if (! $this->eligibleUnits(LtoRecord::query(), $user)->whereKey($record->id)->exists()) {
            return false;
        }

        if ($record->customer_transmittal_id !== null && $record->usesDocumentScopedTransmittal()) {
            return $record->readyDocumentFollowUpPlans() !== [];
        }

        return true;
    }

    /** Signed forms whose vehicles have completed both LTO transmittal and Dealer/CNC confirmation. */
    public function completedTransmittals(Builder $query): Builder
    {
        $completeIds = $this->workflow->completedTransitUnits(LtoRecord::query())->select('lto_records.id');

        return $query->where('status', 'Transmitted')->whereNotNull('transmitted_at')->whereNotNull('path')->where('path', '!=', '')
            ->where(fn (Builder $forms) => $this->forRecordLinks($forms, fn (Builder $form, string $relation) => $form
                ->whereDoesntHave($relation, fn (Builder $records) => $records->whereNotIn('lto_records.id', clone $completeIds))));
    }

    /** Whole forms are visible only when every original vehicle remains in the viewer's scope. */
    public function visibleTransmittals(User $user): Builder
    {
        $visible = $this->workflow->visibleRecords($user)->select('lto_records.id');

        $query = CustomerTransmittal::query()->where(function (Builder $forms) use ($user, $visible) {
            $this->forRecordLinks($forms, fn (Builder $form, string $relation, string $column) => $form->whereHas($relation)
                ->whereDoesntHave($relation, fn (Builder $records) => $records->whereNotIn('lto_records.id', $visible))
                ->whereRaw("(SELECT COUNT(*) FROM lto_records WHERE lto_records.{$column} = customer_transmittals.id) = customer_transmittals.records_count"));

            $forms->orWhere(function (Builder $mixed) use ($visible) {
                $mixed->where('customer_transmittals.document_plan->mixed_follow_up', true)
                    ->where(fn (Builder $has) => $has
                        ->whereHas('orCrRecords')
                        ->orWhereHas('plateRecords')
                        ->orWhereHas('originalCrRecords'))
                    ->whereDoesntHave('orCrRecords', fn (Builder $records) => $records->whereNotIn('lto_records.id', $visible))
                    ->whereDoesntHave('plateRecords', fn (Builder $records) => $records->whereNotIn('lto_records.id', $visible))
                    ->whereDoesntHave('originalCrRecords', fn (Builder $records) => $records->whereNotIn('lto_records.id', $visible))
                    ->whereRaw('(SELECT COUNT(*) FROM lto_records WHERE lto_records.or_cr_transmittal_id = customer_transmittals.id OR lto_records.physical_plate_transmittal_id = customer_transmittals.id OR lto_records.original_cr_transmittal_id = customer_transmittals.id) = customer_transmittals.records_count');
            });

            if ($this->canManage($user) && $user->assignedArea() !== null) {
                $originRecords = $this->incomingTransferCustomerUnits($user)->select('lto_records.id');
                $forms->orWhere(fn (Builder $incoming) => $this->signedTransferredTo($incoming, $user->assignedArea())
                    ->whereHas('records')->whereDoesntHave('records', fn (Builder $records) => $records->whereNotIn('lto_records.id', $originRecords))
                    ->whereRaw('(SELECT COUNT(*) FROM lto_records WHERE lto_records.customer_transmittal_id = customer_transmittals.id) = customer_transmittals.records_count'));
                $forms->orWhere(fn (Builder $cnc) => $cnc->where('customer_transmittals.type', CustomerTransmittal::TYPE_ORIGINAL_CR)
                    ->where('customer_transmittals.document_plan->destination', 'cnc')
                    ->whereHas('originalCrRecords')
                    ->whereDoesntHave('originalCrRecords', fn (Builder $records) => $records->whereNotIn('lto_records.id', $originRecords))
                    ->whereRaw('(SELECT COUNT(*) FROM lto_records WHERE lto_records.original_cr_transmittal_id = customer_transmittals.id) = customer_transmittals.records_count'));
            }
        });

        if ($user->isCNC()) {
            $query->where(function (Builder $cnc) {
                $cnc->where('customer_transmittals.type', CustomerTransmittal::TYPE_FINANCING)
                    ->orWhere('customer_transmittals.document_plan->destination', 'cnc')
                    ->orWhere(fn (Builder $originalCr) => $originalCr
                        ->where('customer_transmittals.type', CustomerTransmittal::TYPE_ORIGINAL_CR)
                        ->where(fn (Builder $dest) => $dest
                            ->whereNull('customer_transmittals.document_plan')
                            ->orWhereNull('customer_transmittals.document_plan->destination')
                            ->orWhere('customer_transmittals.document_plan->destination', '!=', 'dealer')));
            });
        } elseif ($user->isDealerPortalViewer() || $user->isDealerGM()) {
            $query->where(function (Builder $dealer) {
                $dealer->whereIn('customer_transmittals.type', [CustomerTransmittal::TYPE_CASH, CustomerTransmittal::TYPE_OR_CR])
                    ->orWhere(fn (Builder $originalCr) => $originalCr
                        ->where('customer_transmittals.type', CustomerTransmittal::TYPE_ORIGINAL_CR)
                        ->where('customer_transmittals.document_plan->destination', 'dealer'))
                    ->orWhere(function (Builder $plate) {
                        $plate->where('customer_transmittals.type', CustomerTransmittal::TYPE_PHYSICAL_PLATE)
                            ->where(fn (Builder $destination) => $destination->whereNotNull('customer_transmittals.document_plan')
                                ->orWhere(fn (Builder $legacy) => $legacy
                                    ->whereHas('plateRecords', fn (Builder $records) => $records
                                        ->whereHas('customerTransmittal', fn (Builder $initial) => $initial
                                            ->where('customer_transmittals.type', CustomerTransmittal::TYPE_CASH)))
                                    ->whereDoesntHave('plateRecords', fn (Builder $records) => $records
                                        ->whereHas('customerTransmittal', fn (Builder $initial) => $initial
                                            ->where('customer_transmittals.type', '!=', CustomerTransmittal::TYPE_CASH)))));
                    });
            });
        }

        return $query;
    }

    private function forRecordLinks(Builder $forms, callable $filter): void
    {
        $types = [
            'records' => [CustomerTransmittal::TYPE_CASH, CustomerTransmittal::TYPE_FINANCING, CustomerTransmittal::TYPE_TRANSFERRED],
            'orCrRecords' => [CustomerTransmittal::TYPE_OR_CR],
            'plateRecords' => [CustomerTransmittal::TYPE_PHYSICAL_PLATE],
            'originalCrRecords' => [CustomerTransmittal::TYPE_ORIGINAL_CR],
        ];
        foreach (CustomerTransmittal::recordLinks() as $relation => $column) {
            $forms->orWhere(fn (Builder $form) => $filter($form->whereIn('customer_transmittals.type', $types[$relation]), $relation, $column));
        }
    }

    public function preview(User $user, array $recordIds, ?string $requestedType = null, bool $configure = false): array
    {
        abort_unless($this->canManage($user), 403);
        $ids = $this->normalizeIds($recordIds);
        $records = $this->selectionRecords($user)
            ->whereKey($ids)
            ->with(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal', 'importedRegistrationDocuments', 'paymentRequests.items.registrationDocuments'])
            ->orderBy('id')
            ->get();
        $options = $this->documentOptions($records);
        $include = null;
        $requestedCnc = in_array(strtolower(trim((string) $requestedType)), [CustomerTransmittal::TYPE_FINANCING, 'cnc'], true);
        if ($configure && $requestedCnc && $records->isNotEmpty()
            && $records->every(fn (LtoRecord $record) => $record->isReadyForOriginalCrTransmittal() && (float) ($record->outstanding_balance ?? 0) > 0)) {
            $requestedType = CustomerTransmittal::TYPE_ORIGINAL_CR;
        } elseif ($configure && $records->every(fn (LtoRecord $record) => $record->customer_transmittal_id === null)) {
            $include = $requestedCnc
                ? ['destination' => 'cnc', 'original_cr' => true, 'physical_plate' => false]
                : ['destination' => 'dealer', 'original_cr' => $options['canIncludeOriginalCrForDealer'], 'physical_plate' => $options['canIncludePhysicalPlate']];
        }
        [$type, $plan] = $this->resolveSelection($user, $ids, $records, $requestedType, $include);
        $isPartial = $plan ? $type !== CustomerTransmittal::TYPE_TRANSFERRED && $plan['step'] === 1 && count($plan['documents']) < 4
            : $records->contains(fn (LtoRecord $record) => ! (bool) $record->has_physical_plate);
        $header = $plan ? (new CustomerTransmittal(['type' => $type, 'document_plan' => $plan]))->header()
            : CustomerTransmittal::headerFor($type, $isPartial, $records->first()?->customerTransmittal?->type);
        $canChooseDealer = $records->every(fn (LtoRecord $record) => $this->allowsDealerDestination($record));
        $canChooseCnc = $records->every(fn (LtoRecord $record) => $this->allowsCncDestination($record));
        $stepDestination = $plan
            ? (($plan['destination'] ?? null) ?: (in_array($type, [CustomerTransmittal::TYPE_FINANCING, CustomerTransmittal::TYPE_ORIGINAL_CR], true) ? 'cnc' : 'dealer'))
            : ($type === CustomerTransmittal::TYPE_FINANCING ? 'cnc' : 'dealer');

        return [
            'records' => $records,
            'type' => $type,
            'header' => $header,
            'is_partial' => $isPartial,
            'can_choose_dealer' => $canChooseDealer,
            'can_choose_cnc' => $canChooseCnc,
            'vehicles' => $records->map(fn (LtoRecord $record) => $this->previewSnapshot($record, $type, $plan))->all(),
            'documentScoped' => $plan !== null,
            'isMixedFollowUp' => (bool) ($plan['mixed_follow_up'] ?? false),
            'transferFromArea' => $plan['from_area'] ?? null,
            'transferToArea' => $plan['to_area'] ?? null,
            'stepDestination' => $stepDestination,
            'includeOriginalCr' => in_array('original_cr', $plan['documents'] ?? [], true),
            'includePhysicalPlate' => in_array('physical_plate', $plan['documents'] ?? [], true),
            'stepNumber' => $plan['step'] ?? 1,
        ] + $options;
    }

    public function create(User $user, array $recordIds, ?string $requestedType = null, ?string $receivedBy = null, ?string $preparedBy = null, ?array $include = null): CustomerTransmittal
    {
        abort_unless($this->canManage($user), 403);
        $ids = $this->normalizeIds($recordIds);

        return DB::transaction(function () use ($user, $ids, $requestedType, $receivedBy, $preparedBy, $include) {
            $records = $this->lockRegistrationRecords($ids, $user);
            $records->load(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal', 'importedRegistrationDocuments', 'paymentRequests.items.registrationDocuments']);
            [$type, $plan] = $this->resolveSelection($user, $ids, $records, $requestedType, $include);
            $transmittal = CustomerTransmittal::create([
                'type' => $type, 'status' => 'Pending', 'prepared_by' => $user->id,
                'prepared_by_name' => trim((string) $preparedBy) ?: $user->name,
                'received_by' => trim((string) $receivedBy) ?: null,
                'records_count' => $records->count(),
                'vehicles' => $records->map(fn (LtoRecord $record) => $this->snapshot($record, $type, $plan))->all(),
                'document_plan' => $plan,
            ]);
            $isMixedFollowUp = (bool) ($plan['mixed_follow_up'] ?? false);
            $linkColumn = CustomerTransmittal::recordLinks()[$transmittal->recordLink()];
            foreach ($records as $record) {
                $attributes = ['updated_by' => $user->id];
                if ($isMixedFollowUp) {
                    $docs = $plan['record_documents'][$record->id] ?? [];
                    if (in_array('physical_plate', $docs, true)) {
                        $attributes['physical_plate_transmittal_id'] = $transmittal->id;
                    }
                    if (in_array('original_cr', $docs, true)) {
                        $attributes['original_cr_transmittal_id'] = $transmittal->id;
                    }
                    if (in_array('or', $docs, true) || in_array('cr_copy', $docs, true)) {
                        $attributes['or_cr_transmittal_id'] = $transmittal->id;
                    }
                } else {
                    $attributes[$linkColumn] = $transmittal->id;
                    if ($linkColumn === 'customer_transmittal_id') {
                        $attributes['customer_transmittal_includes_plate'] = $plan
                            ? $transmittal->includesDocument('physical_plate') : (bool) $record->has_physical_plate;
                        if ($plan !== null && $record->original_cr_transmittal_id === null) {
                            $attributes['bank_transmittal_completed_at'] = null;
                            $attributes['bank_transmittal_completed_by'] = null;
                        }
                    }
                }
                $record->update($attributes);
            }

            return $transmittal;
        }, 3);
    }

    private function documentOptions(Collection $records): array
    {
        $original = $records->isNotEmpty() && $records->every(fn (LtoRecord $record) => (bool) $record->has_original_cr);
        $plate = $records->isNotEmpty() && $records->every(fn (LtoRecord $record) => (bool) $record->has_physical_plate);
        $zeroBalanceRecords = $records->filter(fn (LtoRecord $record) => (float) ($record->outstanding_balance ?? 0) <= 0);
        $allZeroBalance = $records->isNotEmpty() && $zeroBalanceRecords->count() === $records->count();
        $allWithBalance = $records->isNotEmpty() && $zeroBalanceRecords->isEmpty();
        $hasOutstandingBalance = $records->contains(fn (LtoRecord $record) => (float) ($record->outstanding_balance ?? 0) > 0);
        $canIncludeOriginalCrForDealer = $zeroBalanceRecords->isNotEmpty()
            && $zeroBalanceRecords->contains(fn (LtoRecord $record) => (bool) $record->has_original_cr);

        return [
            'canIncludeOriginalCr' => $original,
            'canIncludePhysicalPlate' => $plate,
            'allZeroBalance' => $allZeroBalance,
            'allWithBalance' => $allWithBalance,
            'hasOutstandingBalance' => $hasOutstandingBalance,
            'canIncludeOriginalCrForDealer' => $canIncludeOriginalCrForDealer,
            'canIncludeAllDocuments' => $canIncludeOriginalCrForDealer && $plate && $allZeroBalance,
            'canPrioritizeCnc' => $original && $allWithBalance,
        ];
    }

    private function primaryPlan(Collection $records, array $include, ?string $requestedType = null): array
    {
        $options = $this->documentOptions($records);
        $explicitDest = isset($include['destination']) ? strtolower(trim((string) $include['destination'])) : null;
        $includeOriginalCr = (bool) ($include['original_cr'] ?? false);
        $includePhysicalPlate = (bool) ($include['physical_plate'] ?? false);

        if (in_array($explicitDest, ['dealer', 'cnc'], true)) {
            $destination = $explicitDest;
        } elseif (in_array(strtolower(trim((string) $requestedType)), [CustomerTransmittal::TYPE_FINANCING, 'cnc'], true)) {
            $destination = 'cnc';
        } elseif ($includeOriginalCr && ! $includePhysicalPlate && ! $options['allZeroBalance'] && $options['allWithBalance']) {
            $destination = 'cnc';
        } else {
            $destination = 'dealer';
        }

        if ($destination === 'cnc') {
            if (! $options['allWithBalance']) {
                throw ValidationException::withMessages([
                    'type' => 'CNC transmittal is only available for vehicles with an outstanding balance.',
                ]);
            }
            if (! $options['canIncludeOriginalCr']) {
                throw ValidationException::withMessages([
                    'include_original_cr' => 'Confirm Original CR for every selected vehicle before transmitting to CNC.',
                ]);
            }

            return [
                CustomerTransmittal::TYPE_ORIGINAL_CR,
                ['step' => 1, 'destination' => 'cnc', 'documents' => ['original_cr'], 'independent' => true],
            ];
        }

        if ($includeOriginalCr && ! $options['canIncludeOriginalCrForDealer']) {
            throw ValidationException::withMessages(['type' => 'Original CR can be transmitted to Dealer only when at least one selected vehicle has no outstanding balance and a confirmed Original CR.']);
        }
        if ($includePhysicalPlate && ! $options['canIncludePhysicalPlate']) {
            throw ValidationException::withMessages(['include_physical_plate' => 'Confirm the physical plate for every selected vehicle before including it.']);
        }

        $documents = ['or', 'cr_copy'];
        if ($includeOriginalCr) {
            $documents[] = 'original_cr';
        }
        if ($includePhysicalPlate) {
            $documents[] = 'physical_plate';
        }

        return [
            CustomerTransmittal::TYPE_CASH,
            ['step' => 1, 'destination' => 'dealer', 'documents' => $documents],
        ];
    }

    private function resolveSelection(User $user, array $ids, Collection $records, ?string $requestedType, ?array $include): array
    {
        $normalizedRequested = strtolower(trim((string) $requestedType));
        $isIndependentCncRequest = ($normalizedRequested === CustomerTransmittal::TYPE_ORIGINAL_CR
                || ($include !== null && strtolower(trim((string) ($include['destination'] ?? ''))) === 'cnc'))
            && $records->isNotEmpty()
            && $records->every(fn (LtoRecord $record) => (float) ($record->outstanding_balance ?? 0) > 0);
        $hasTransferred = $records->contains(fn (LtoRecord $record) => $record->latestAcceptedTransferRequest !== null);
        if ($normalizedRequested === CustomerTransmittal::TYPE_TRANSFERRED || ($hasTransferred && ! $isIndependentCncRequest)) {
            if ($records->count() !== count($ids) || ! $records->every(fn (LtoRecord $record) => $this->canPrepareTransferred($user, $record))) {
                throw ValidationException::withMessages(['record_ids' => 'The processing area supervisor can create a transferred transmittal after OR, CR Copy, Original CR, and Physical Plate are confirmed. Select eligible transferred vehicles.']);
            }
            if (! in_array($normalizedRequested, ['', CustomerTransmittal::TYPE_TRANSFERRED], true)) {
                throw ValidationException::withMessages(['record_ids' => 'Use a Transfered Transmittal to return these vehicles to their origin area.']);
            }
            foreach ($records as $record) {
                $this->assertDocumentsStored($record);
            }

            return [CustomerTransmittal::TYPE_TRANSFERRED, $this->transferredPlan($records, $user, 'record_ids')];
        }
        $hasDealerPrimary = $records->contains(fn (LtoRecord $record) => $record->customer_transmittal_id !== null);
        $followUp = in_array($requestedType, [CustomerTransmittal::TYPE_ORIGINAL_CR, CustomerTransmittal::TYPE_OR_CR], true)
            || ($hasDealerPrimary && $records->contains(fn (LtoRecord $record) => $record->customerTransmittal?->isDocumentScoped() ?? false));
        if ($include === null && ! $followUp && ! $isIndependentCncRequest) {
            return [$this->validateEligibleSelection($user, $ids, $records, $requestedType), null];
        }

        $originCnc = $hasTransferred && $isIndependentCncRequest;
        $ready = $originCnc ? $this->eligibleReturnedOriginalCrUnits($user) : $this->readyUnits(LtoRecord::query(), $user);
        if ($records->count() !== count($ids) || $ready->whereKey($ids)->count() !== count($ids)) {
            if ($originCnc) {
                throw ValidationException::withMessages(['record_ids' => 'The origin area can create Original CR for CNC after the signed return is uploaded. Select eligible financing vehicles from the same origin area.']);
            }
            throw ValidationException::withMessages(['record_ids' => 'Select available vehicles with OR and CR and no pending transfer or unpaid short payments.']);
        }
        foreach ($records as $record) {
            $this->assertDocumentsStored($record);
        }

        if ($isIndependentCncRequest) {
            if (! $records->every(fn (LtoRecord $record) => $record->isReadyForOriginalCrTransmittal())) {
                throw ValidationException::withMessages([
                    'record_ids' => 'Confirm Original CR for every selected financing vehicle without an existing CNC transmittal.',
                ]);
            }

            return [
                CustomerTransmittal::TYPE_ORIGINAL_CR,
                ['step' => 1, 'destination' => 'cnc', 'documents' => ['original_cr'], 'independent' => true]
                    + ($originCnc ? ['origin_area' => $user->assignedArea()] : []),
            ];
        }

        if ($include !== null) {
            if ($hasDealerPrimary) {
                $includeDest = strtolower(trim((string) ($include['destination'] ?? 'dealer')));
                if ($includeDest !== 'cnc' && $records->every(fn (LtoRecord $record) => $record->customer_transmittal_id !== null)) {
                    $mixedPlan = $this->resolveMixedDealerFollowUpPlan($records);
                    if ($mixedPlan !== null) {
                        return $mixedPlan;
                    }
                }
                throw ValidationException::withMessages(['record_ids' => 'The initial Dealer transmittal has already been created for at least one selected vehicle.']);
            }

            return $this->primaryPlan($records, $include, $requestedType);
        }

        if ($records->contains(fn (LtoRecord $record) => $record->customer_transmittal_id === null)) {
            throw ValidationException::withMessages(['record_ids' => 'Vehicles without a transmittal and additional document transmittal vehicles require separate forms.']);
        }

        if (in_array($normalizedRequested, [CustomerTransmittal::TYPE_CASH, 'dealer'], true)) {
            $mixedPlan = $this->resolveMixedDealerFollowUpPlan($records);
            if ($mixedPlan !== null) {
                return $mixedPlan;
            }
            throw ValidationException::withMessages([
                'record_ids' => 'Vehicles with an outstanding balance require Original CR to be transmitted to CNC separately from Dealer follow-up transmittals.',
            ]);
        }

        if ($requestedType === null) {
            $nextTypes = $records->map(function (LtoRecord $record) {
                $ready = $record->readyDocumentFollowUpPlans();
                if ($ready !== []) {
                    return array_key_first($ready);
                }

                return collect($record->pendingDocumentFollowUps())->keys()->first();
            })->unique();
            if ($nextTypes->count() !== 1 || $nextTypes->first() === null) {
                $mixedPlan = $this->resolveMixedDealerFollowUpPlan($records);
                if ($mixedPlan !== null) {
                    return $mixedPlan;
                }
                throw ValidationException::withMessages(['record_ids' => 'Select vehicles with the same pending transmittal document.']);
            }
            $requestedType = $nextTypes->first();
        }

        $type = $requestedType;
        $eligible = match ($type) {
            CustomerTransmittal::TYPE_OR_CR => fn (LtoRecord $record) => $record->isReadyForOrCrTransmittal(),
            CustomerTransmittal::TYPE_ORIGINAL_CR => fn (LtoRecord $record) => $record->isReadyForOriginalCrTransmittal(),
            CustomerTransmittal::TYPE_PHYSICAL_PLATE => fn (LtoRecord $record) => $record->usesDocumentScopedTransmittal() && $record->isReadyForPhysicalPlateTransmittal(),
            default => fn () => false,
        };
        if (! $records->every($eligible)) {
            throw ValidationException::withMessages(['record_ids' => 'Confirm the required document for every selected vehicle before creating this transmittal.']);
        }

        $plans = $records->map(fn (LtoRecord $record) => $record->resolvePendingFollowUpPlan($type))->unique();
        if ($plans->count() !== 1) {
            $mixedPlan = $this->resolveMixedDealerFollowUpPlan($records);
            if ($mixedPlan !== null) {
                return $mixedPlan;
            }
            throw ValidationException::withMessages(['record_ids' => 'Create vehicles with different transmittal documents separately.']);
        }

        return [$type, $plans->first()];
    }

    private function resolveMixedDealerFollowUpPlan(Collection $records): ?array
    {
        $recordDocuments = [];
        $allDocuments = [];
        $steps = [];

        foreach ($records as $record) {
            $dealerPlans = array_filter(
                $record->readyDocumentFollowUpPlans(),
                fn (array $plan) => ($plan['destination'] ?? 'dealer') === 'dealer'
            );
            if ($dealerPlans === []) {
                return null;
            }

            $docs = [];
            foreach ($dealerPlans as $plan) {
                $steps[] = (int) ($plan['step'] ?? 2);
                foreach ($plan['documents'] ?? [] as $doc) {
                    if ($doc === 'original_cr' && (float) ($record->outstanding_balance ?? 0) > 0) {
                        continue;
                    }
                    $docs[] = $doc;
                }
            }
            $docs = array_values(array_unique($docs));
            if ($docs === []) {
                return null;
            }
            $recordDocuments[$record->id] = $docs;
            $allDocuments = array_values(array_unique([...$allDocuments, ...$docs]));
        }

        return [
            CustomerTransmittal::TYPE_CASH,
            [
                'step' => $steps !== [] ? min($steps) : 2,
                'destination' => 'dealer',
                'documents' => $allDocuments,
                'mixed_follow_up' => true,
                'record_documents' => $recordDocuments,
            ],
        ];
    }

    private function transferredPlan(Collection $records, User $user, string $field): array
    {
        $areas = $records->map(fn (LtoRecord $record) => RfpRates::canonicalArea((string) $record->latestAcceptedTransferRequest?->from_area))->unique();
        $from = $user->assignedArea();
        if ($areas->count() !== 1 || ! $areas->first() || $from === null || $from === $areas->first()
            || ! $records->every(fn (LtoRecord $record) => $record->has_original_cr && $record->has_physical_plate
                && RfpRates::canonicalArea((string) $record->latestAcceptedTransferRequest?->to_area) === $from
                && RfpRates::canonicalArea((string) $record->region) === $from)) {
            throw ValidationException::withMessages([$field => 'Select transferred vehicles from the same origin area with Original CR and Physical Plate confirmed.']);
        }

        $documents = ['or', 'cr_copy', 'physical_plate'];
        if ($records->contains(fn (LtoRecord $record) => (float) ($record->outstanding_balance ?? 0) <= 0)) {
            $documents = ['or', 'cr_copy', 'original_cr', 'physical_plate'];
        }

        return ['step' => 1, 'destination' => 'customer', 'from_area' => $from, 'to_area' => $areas->first(), 'documents' => $documents];
    }

    private function normalizeIds(array $recordIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $recordIds), fn (int $id) => $id > 0)));
        if ($ids === []) {
            throw ValidationException::withMessages(['record_ids' => 'Select at least one vehicle for transmittal.']);
        }

        return $ids;
    }

    private function validateEligibleSelection(User $user, array $ids, Collection $records, ?string $requestedType = null): string
    {
        if ($records->count() !== count($ids)) {
            throw ValidationException::withMessages(['record_ids' => 'Select available vehicles with OR and CR, no pending transfer, and no unpaid short payments. Physical plate availability is optional for initial transmittal; Physical Plate transmittal is only available after a partial transmittal is completed and the physical plate is confirmed.']);
        }
        $transmittalLabel = $user->transmittalLabel();
        foreach ($records as $record) {
            if ($record->hasPartialStep1Transmittal() && ! $record->step1TransmittalConfirmed()) {
                $prerequisite = $record->customerTransmittal?->isFinancing()
                    ? 'CNC must confirm Bank/Company Transmittal for the first transmittal'
                    : 'The dealer must click Save Received Items for the first transmittal';
                throw ValidationException::withMessages([
                    'record_ids' => "Step 2 is locked for vehicle {$record->cs_no}. {$prerequisite} before creating the Physical Plate transmittal.",
                ]);
            }
            if ($record->customer_transmittal_id && ! ($record->customerTransmittal?->isTransmitted() ?? false)) {
                $ref = $record->customerTransmittal?->reference() ?: 'initial transmittal';
                throw ValidationException::withMessages([
                    'record_ids' => "Vehicle {$record->cs_no} has an ongoing {$transmittalLabel} ({$ref}) awaiting signed scan upload. Complete and confirm the first transmittal before creating another.",
                ]);
            }
            if ($record->physical_plate_transmittal_id && ! ($record->physicalPlateTransmittal?->isTransmitted() ?? false)) {
                $ref = $record->physicalPlateTransmittal?->reference() ?: 'Physical Plate transmittal';
                throw ValidationException::withMessages([
                    'record_ids' => "Vehicle {$record->cs_no} has an ongoing Physical Plate transmittal ({$ref}) awaiting signed scan upload.",
                ]);
            }
        }
        if ($records->count() !== count($ids)
            || $this->eligibleUnits(LtoRecord::query(), $user)->whereKey($ids)->count() !== count($ids)) {
            throw ValidationException::withMessages(['record_ids' => 'Select available vehicles with OR and CR, no pending transfer, and no unpaid short payments. Physical plate availability is optional for initial transmittal; Physical Plate transmittal is only available after a partial transmittal is completed and the physical plate is confirmed.']);
        }
        $allPlateReady = $records->every(fn (LtoRecord $record) => $record->isReadyForPhysicalPlateTransmittal()
            || ($record->physical_plate_transmittal_id !== null && $record->hasPartialStep1Transmittal()));
        $hasPlateReady = $records->contains(fn (LtoRecord $record) => $record->isReadyForPhysicalPlateTransmittal()
            || ($record->physical_plate_transmittal_id !== null && $record->hasPartialStep1Transmittal()));

        if ($hasPlateReady && ! $allPlateReady) {
            throw ValidationException::withMessages(['record_ids' => 'Physical Plate transmittals require a separate form from Cash or Financing transmittals. Select vehicles of one transmittal type.']);
        }

        if ($allPlateReady) {
            if ($requestedType !== null && strtolower(trim($requestedType)) !== CustomerTransmittal::TYPE_PHYSICAL_PLATE) {
                throw ValidationException::withMessages(['type' => 'Selected vehicles require a follow-up OR/CR & Plate transmittal using the original destination.']);
            }
            if ($records->map(fn (LtoRecord $record) => $record->customerTransmittal->type)->unique()->count() > 1) {
                throw ValidationException::withMessages(['record_ids' => 'Follow-up transmittals must keep the original Dealer or CNC destination. Select vehicles with the same original destination.']);
            }
            foreach ($records as $record) {
                $this->assertDocumentsStored($record);
            }

            return CustomerTransmittal::TYPE_PHYSICAL_PLATE;
        }

        if ($requestedType !== null && strtolower(trim($requestedType)) === CustomerTransmittal::TYPE_PHYSICAL_PLATE) {
            throw ValidationException::withMessages(['type' => 'TRANSMITTAL - Physical Plate is only available after a partially registered vehicle has a completed transmittal and its physical plate is confirmed.']);
        }

        $normalizedRequested = null;
        if ($requestedType !== null && trim($requestedType) !== '') {
            $raw = strtolower(trim($requestedType));
            if (in_array($raw, [CustomerTransmittal::TYPE_CASH, 'dealer'], true)) {
                $normalizedRequested = CustomerTransmittal::TYPE_CASH;
            } elseif (in_array($raw, [CustomerTransmittal::TYPE_FINANCING, 'cnc'], true)) {
                $normalizedRequested = CustomerTransmittal::TYPE_FINANCING;
            } else {
                throw ValidationException::withMessages(['type' => 'The transmittal destination must be Dealer or CNC.']);
            }
        }

        $canChooseDealer = $records->every(fn (LtoRecord $r) => $this->allowsDealerDestination($r));
        $canChooseCnc = $records->every(fn (LtoRecord $r) => $this->allowsCncDestination($r));

        if (! $canChooseDealer && ! $canChooseCnc) {
            $missingOriginalCr = $records->contains(fn (LtoRecord $r) => ! (bool) $r->has_original_cr);
            throw ValidationException::withMessages([
                'record_ids' => $missingOriginalCr
                    ? 'Vehicles without a confirmed CR Original Copy cannot be combined with CNC-only vehicles. Please confirm CR Original first to proceed with CNC transmittal, or transmit them separately.'
                    : 'Dealer-only vehicles (complete documents with no outstanding balance) and CNC-only vehicles (complete documents with an outstanding balance) require separate transmittal forms.',
            ]);
        }

        if ($normalizedRequested === CustomerTransmittal::TYPE_FINANCING) {
            if (! $canChooseCnc) {
                $missingOriginalCr = $records->contains(fn (LtoRecord $r) => ! (bool) $r->has_original_cr);
                throw ValidationException::withMessages([
                    'type' => $missingOriginalCr
                        ? 'CR Original Copy must be confirmed to proceed with CNC transmittal, since CNC requires the CR Original.'
                        : 'Dealer only: vehicles with complete OR, CR Photocopy, CR Original Copy, and Physical Plate and no outstanding balance can only be transmitted to Dealer.',
                ]);
            }
            $resolvedType = CustomerTransmittal::TYPE_FINANCING;
        } elseif ($normalizedRequested === CustomerTransmittal::TYPE_CASH) {
            if (! $canChooseDealer) {
                throw ValidationException::withMessages([
                    'type' => 'CNC only: vehicles with complete OR, CR Photocopy, CR Original Copy, and Physical Plate and an outstanding balance must be transmitted to CNC since the CR Original Copy should be given to the bank.',
                ]);
            }
            $resolvedType = CustomerTransmittal::TYPE_CASH;
        } else {
            $types = $records->map(fn (LtoRecord $record) => $this->typeFor($record))->unique();
            if ($types->count() > 1) {
                throw ValidationException::withMessages(['record_ids' => 'Cash and Financing vehicles require separate transmittal forms. Select vehicles of one type.']);
            }
            if ($canChooseDealer && ! $canChooseCnc) {
                $resolvedType = CustomerTransmittal::TYPE_CASH;
            } elseif (! $canChooseDealer && $canChooseCnc) {
                $resolvedType = CustomerTransmittal::TYPE_FINANCING;
            } else {
                $resolvedType = $types->first() === CustomerTransmittal::TYPE_FINANCING
                    ? CustomerTransmittal::TYPE_FINANCING
                    : CustomerTransmittal::TYPE_CASH;
            }
        }

        foreach ($records as $record) {
            $this->assertDocumentsStored($record);
        }

        return $resolvedType;
    }

    public function hasCompleteTransmittalDocuments(LtoRecord $record): bool
    {
        return (bool) $record->has_original_cr && (bool) $record->has_physical_plate;
    }

    public function allowsDealerDestination(LtoRecord $record): bool
    {
        return $record->latestAcceptedTransferRequest === null;
    }

    public function allowsCncDestination(LtoRecord $record): bool
    {
        return (bool) $record->has_original_cr && (float) ($record->outstanding_balance ?? 0) > 0;
    }

    public function upload(CustomerTransmittal $transmittal, User $user, UploadedFile $file): void
    {
        abort_unless($this->canManage($user), 403);
        $newFiles = [];
        try {
            DB::transaction(function () use ($transmittal, $user, $file, &$newFiles) {
                $recordIds = $transmittal->vehicles ? array_column($transmittal->vehicles, 'id') : [];
                $records = $this->lockRegistrationRecords($recordIds);
                $records->load(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal']);
                $current = CustomerTransmittal::query()->lockForUpdate()->findOrFail($transmittal->id);
                abort_unless($this->visibleTransmittals($user)->whereKey($current->id)->exists(), 404);
                abort_unless($this->canMutateForm($user, $current), 403);
                abort_if($current->isTransmitted() || filled($current->path), 409, 'The signed transmittal has already been uploaded.');

                if ($current->isDocumentScoped()) {
                    $this->validatePreparedPlan($current, $records, $user, 'document');
                } elseif ($current->isPhysicalPlate()) {
                    if ($records->contains(fn (LtoRecord $record) => ! $record->step1TransmittalConfirmed())) {
                        $prerequisite = $current->isCncDestination()
                            ? 'CNC must confirm Bank/Company Transmittal for the first transmittal of every vehicle'
                            : 'The dealer must click Save Received Items for the first transmittal of every vehicle';
                        throw ValidationException::withMessages(['document' => "Step 2 is locked. {$prerequisite} before uploading the signed Physical Plate transmittal."]);
                    }
                    $readyCount = $this->readyUnits(LtoRecord::query(), $user)
                        ->where('lto_records.physical_plate_transmittal_id', $current->id)
                        ->where('lto_records.has_physical_plate', true)
                        ->where('lto_records.customer_transmittal_includes_plate', false)
                        ->whereHas('customerTransmittal', fn (Builder $t) => $t
                            ->where('status', 'Transmitted')->whereNotNull('transmitted_at')->whereNotNull('path')->where('path', '!=', ''))
                        ->count();
                    if ($records->count() !== $current->records_count || $readyCount !== $current->records_count) {
                        throw ValidationException::withMessages(['document' => 'Every vehicle must still have its OR, CR, confirmed physical plate, and completed initial transmittal before the signed Physical Plate transmittal can be uploaded.']);
                    }
                } else {
                    if ($records->count() !== $current->records_count
                        || $this->readyUnits(LtoRecord::query(), $user)->where('customer_transmittal_id', $current->id)->count() !== $current->records_count) {
                        throw ValidationException::withMessages(['document' => 'Every vehicle must still have its OR and CR, with no pending transfer or unpaid short payments, before the signed transmittal can be uploaded. Physical plate availability is optional.']);
                    }
                    if ($current->isFinancing() && $records->contains(fn (LtoRecord $record) => ! (bool) $record->has_original_cr)) {
                        throw ValidationException::withMessages(['document' => 'CR Original Copy must be confirmed for every vehicle before uploading a signed CNC transmittal.']);
                    }
                }
                foreach ($records as $record) {
                    $this->assertDocumentsStored($record);
                }
                $this->assertSnapshotUnchanged($current, $records);
                $disk = (string) config('registration-documents.disk', 'registration_documents');
                $path = $file->store('customer-transmittals/'.$current->id, $disk);
                if (! is_string($path) || $path === '') {
                    throw new \RuntimeException('The signed transmittal could not be saved.');
                }
                $newFiles[] = ['disk' => $disk, 'path' => $path];
                app(EmergencyUploadBackup::class)->capture($file, 'customer-transmittals', $disk, $path);
                $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
                $name = mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?: 'signed-transmittal.'.$file->extension(), 0, 255);
                $current->update([
                    'status' => 'Transmitted', 'disk' => $disk, 'path' => $path,
                    'original_name' => $name, 'mime_type' => $file->getMimeType(), 'size' => $file->getSize(),
                    'uploaded_by' => $user->id, 'transmitted_at' => now(),
                ]);
            });
        } catch (Throwable $exception) {
            app(ImportedRegistrationWorkflow::class)->cleanup($newFiles);
            throw $exception;
        }
    }

    public function undo(CustomerTransmittal $transmittal, User $user): void
    {
        abort_unless($this->canManage($user), 403);

        DB::transaction(function () use ($transmittal, $user) {
            $records = $this->lockRegistrationRecords(array_column($transmittal->vehicles ?? [], 'id'));
            $current = CustomerTransmittal::query()->lockForUpdate()->findOrFail($transmittal->id);
            abort_unless($this->visibleTransmittals($user)->whereKey($current->id)->exists(), 404);
            abort_unless($this->canMutateForm($user, $current), 403);
            abort_unless($current->isTransmitted(), 409, 'There is no signed transmittal upload to undo.');
            if ($current->hasBankReceipt()) {
                throw ValidationException::withMessages(['document' => 'Undo the Bank/Company Transmittal Receipt upload before undoing this signed transmittal scan.']);
            }

            if ($current->isDocumentScoped()) {
                $isMixedFollowUp = (bool) ($current->document_plan['mixed_follow_up'] ?? false);
                $link = CustomerTransmittal::recordLinks()[$current->recordLink()];
                abort_unless($records->count() === $current->records_count
                    && $records->every(fn (LtoRecord $record) => $isMixedFollowUp
                        ? in_array((int) $current->id, array_map('intval', [
                            $record->physical_plate_transmittal_id,
                            $record->original_cr_transmittal_id,
                            $record->or_cr_transmittal_id,
                        ]), true)
                        : (int) $record->{$link} === (int) $current->id), 409);
                $records->load(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal', 'dealerReceiptDocuments']);
                $stages = app(DealerReceivingStage::class);
                foreach ($records as $record) {
                    $originalCr = $record->originalCrTransmittal;
                    if ($current->isTransferred() && $originalCr?->isTransmitted() && isset($originalCr->document_plan['origin_area'])) {
                        throw ValidationException::withMessages(['document' => 'Undo the signed Original CR transmittal to CNC before undoing this signed return.']);
                    }
                    if ($record->hasLaterPreparedTransmittal($current->stepNumber(), $current)) {
                        throw ValidationException::withMessages(['document' => 'This transmittal has a later created step and cannot be undone.']);
                    }
                    $stage = $stages->stageForForm($record, $current);
                    if (($current->isCncDestination() && $record->hasBankTransmittalCompleted())
                        || ($stage !== null && ($stages->saved($record, $stage) || $stages->documents($record, $stage)->isNotEmpty()))) {
                        throw ValidationException::withMessages(['document' => 'Undo the receiving confirmation and receipt documents for this transmittal before undoing its signed scan.']);
                    }
                }
            } elseif ($current->isPhysicalPlate()) {
                abort_unless($records->count() === $current->records_count
                    && $records->every(fn (LtoRecord $record) => (int) $record->physical_plate_transmittal_id === (int) $current->id), 409);

                foreach ($records as $record) {
                    if ($record->dealer_received_plate_at !== null || $record->dealer_receipt_completed_at !== null) {
                        throw ValidationException::withMessages([
                            'document' => 'Undo dealer physical plate receiving confirmation for every vehicle before undoing this Physical Plate transmittal upload.',
                        ]);
                    }
                }
            } else {
                abort_unless($records->count() === $current->records_count
                    && $records->every(fn (LtoRecord $record) => (int) $record->customer_transmittal_id === (int) $current->id), 409);

                foreach ($records as $record) {
                    if ($record->physical_plate_transmittal_id !== null) {
                        throw ValidationException::withMessages([
                            'document' => 'This transmittal already has a linked Physical Plate transmittal and cannot be undone.',
                        ]);
                    }
                    if ($record->dealerReceiptSaved() || $record->dealer_received_or_at !== null
                        || $record->dealer_received_cr_at !== null || $record->dealer_received_plate_at !== null
                        || $record->dealer_receipt_completed_at !== null || $record->dealerReceiptDocuments()->exists()) {
                        throw ValidationException::withMessages([
                            'document' => 'Undo dealer receiving confirmations and uploaded receipt documents for every vehicle before undoing this transmittal upload.',
                        ]);
                    }
                }
            }

            $file = $current->only(['disk', 'path']);
            $current->update([
                'status' => 'Pending', 'disk' => null, 'path' => null, 'original_name' => null,
                'mime_type' => null, 'size' => null, 'uploaded_by' => null, 'transmitted_at' => null,
            ]);
            DB::afterCommit(fn () => app(ImportedRegistrationWorkflow::class)->cleanup([$file]));
        }, 3);
    }

    public function canAccessBankTransmittal(User $user, CustomerTransmittal $transmittal): bool
    {
        if (! $user->can('confirm-bank-transmittal') || ! $transmittal->isCncDestination()) {
            return false;
        }

        $allowedAreas = $user->cncAreas();
        if ($allowedAreas === []) {
            return false;
        }

        $records = $transmittal->linkedRecords();
        if ($records->isEmpty()) {
            return false;
        }

        $originArea = $transmittal->document_plan['origin_area'] ?? null;

        return $records->every(function (LtoRecord $record) use ($allowedAreas, $originArea): bool {
            $area = RfpRates::canonicalArea((string) ($originArea ?: $record->region));

            return $area !== '' && in_array($area, $allowedAreas, true);
        });
    }

    public function canUploadBankReceipt(User $user, CustomerTransmittal $transmittal): bool
    {
        return $this->canAccessBankTransmittal($user, $transmittal)
            && $transmittal->isTransmitted()
            && ! $transmittal->hasBankReceipt();
    }

    public function canUndoBankReceipt(User $user, CustomerTransmittal $transmittal): bool
    {
        if (! $this->canAccessBankTransmittal($user, $transmittal) || ! $transmittal->hasBankReceipt()) {
            return false;
        }

        return ! $this->bankReceiptUndoIsLocked($transmittal, $transmittal->linkedRecords());
    }

    public function uploadBankReceipt(CustomerTransmittal $transmittal, User $user, UploadedFile $file): void
    {
        abort_unless($user->can('confirm-bank-transmittal'), 403);
        $newFiles = [];

        try {
            DB::transaction(function () use ($transmittal, $user, $file, &$newFiles) {
                $recordIds = $transmittal->vehicles ? array_column($transmittal->vehicles, 'id') : [];
                $records = $this->lockRegistrationRecords($recordIds);
                $records->load(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal']);
                $current = CustomerTransmittal::query()->lockForUpdate()->findOrFail($transmittal->id);

                abort_unless($this->visibleTransmittals($user)->whereKey($current->id)->exists(), 404);
                abort_unless($this->canAccessBankTransmittal($user, $current), 403, 'Bank/Company Transmittal Receipt is restricted to CNC users with access to this area.');
                abort_if($current->hasBankReceipt() || filled($current->bank_receipt_path), 409, 'The Bank/Company Transmittal Receipt has already been uploaded.');

                if (! $current->isTransmitted()) {
                    throw ValidationException::withMessages([
                        'bank_receipt' => 'Bank/Company Transmittal Receipt upload is locked. LTO must upload the signed transmittal file first.',
                    ]);
                }

                $link = CustomerTransmittal::recordLinks()[$current->recordLink()];
                abort_unless(
                    $records->count() === $current->records_count
                    && $records->every(fn (LtoRecord $record) => (int) $record->{$link} === (int) $current->id),
                    409,
                    'The vehicles in this transmittal have changed.'
                );

                foreach ($records as $record) {
                    if (! (bool) $record->has_original_cr) {
                        throw ValidationException::withMessages([
                            'bank_receipt' => "Vehicle {$record->cs_no}: Original CR copy must be confirmed by LTO before completing Bank/Company Transmittal.",
                        ]);
                    }
                    if (! $record->canConfirmCncTransmittalReceipt()) {
                        throw ValidationException::withMessages([
                            'bank_receipt' => "Vehicle {$record->cs_no}: Original CR must be transmitted to CNC with a signed transmittal file uploaded by LTO before uploading the Bank/Company Transmittal Receipt.",
                        ]);
                    }
                }

                $disk = (string) config('registration-documents.disk', 'registration_documents');
                $path = $file->store('customer-transmittals/'.$current->id.'/bank-receipt', $disk);
                if (! is_string($path) || $path === '') {
                    throw new \RuntimeException('The Bank/Company Transmittal Receipt could not be saved.');
                }
                $newFiles[] = ['disk' => $disk, 'path' => $path];
                app(EmergencyUploadBackup::class)->capture($file, 'customer-transmittals', $disk, $path);

                $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
                $name = mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?: 'bank-transmittal-receipt.'.$file->extension(), 0, 255);
                $now = now();

                $current->update([
                    'bank_receipt_disk' => $disk,
                    'bank_receipt_path' => $path,
                    'bank_receipt_original_name' => $name,
                    'bank_receipt_mime_type' => $file->getMimeType(),
                    'bank_receipt_size' => $file->getSize(),
                    'bank_receipt_uploaded_by' => $user->id,
                    'bank_receipt_uploaded_at' => $now,
                ]);

                foreach ($records as $record) {
                    if (! $record->hasBankTransmittalCompleted()) {
                        $record->update([
                            'bank_transmittal_completed_at' => $now,
                            'bank_transmittal_completed_by' => $user->id,
                            'updated_by' => $user->id,
                        ]);
                    }
                }
            }, 3);
        } catch (Throwable $exception) {
            app(ImportedRegistrationWorkflow::class)->cleanup($newFiles);
            throw $exception;
        }
    }

    public function undoBankReceipt(CustomerTransmittal $transmittal, User $user): void
    {
        abort_unless($user->can('confirm-bank-transmittal'), 403);

        DB::transaction(function () use ($transmittal, $user) {
            $recordIds = $transmittal->vehicles ? array_column($transmittal->vehicles, 'id') : [];
            $records = $this->lockRegistrationRecords($recordIds);
            $records->load(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal']);
            $current = CustomerTransmittal::query()->lockForUpdate()->findOrFail($transmittal->id);

            abort_unless($this->visibleTransmittals($user)->whereKey($current->id)->exists(), 404);
            abort_unless($this->canAccessBankTransmittal($user, $current), 403, 'Bank/Company Transmittal Receipt is restricted to CNC users with access to this area.');
            abort_unless($current->hasBankReceipt(), 409, 'There is no Bank/Company Transmittal Receipt upload to undo.');

            if ($this->bankReceiptUndoIsLocked($current, $records)) {
                throw ValidationException::withMessages([
                    'bank_receipt' => 'Bank/Company Transmittal Receipt cannot be undone after a later transmittal has been created.',
                ]);
            }

            $file = [
                'disk' => $current->bank_receipt_disk,
                'path' => $current->bank_receipt_path,
            ];

            $current->update([
                'bank_receipt_disk' => null,
                'bank_receipt_path' => null,
                'bank_receipt_original_name' => null,
                'bank_receipt_mime_type' => null,
                'bank_receipt_size' => null,
                'bank_receipt_uploaded_by' => null,
                'bank_receipt_uploaded_at' => null,
            ]);

            foreach ($records as $record) {
                if ($record->bank_transmittal_completed_at !== null || $record->bank_transmittal_completed_by !== null) {
                    $record->update([
                        'bank_transmittal_completed_at' => null,
                        'bank_transmittal_completed_by' => null,
                        'updated_by' => $user->id,
                    ]);
                }
            }

            DB::afterCommit(fn () => app(ImportedRegistrationWorkflow::class)->cleanup([$file]));
        }, 3);
    }

    /**
     * Store a copy of the uploaded Bank Transmittal Receipt on a locked CNC transmittal form.
     *
     * @param  array<int, array{disk: string, path: string}>  $newFiles
     * @param  array<int, array{disk: string, path: string}>  $replacedFiles
     */
    public function storeBankReceiptOnForm(
        CustomerTransmittal $lockedForm,
        User $user,
        UploadedFile $file,
        \DateTimeInterface $now,
        array &$newFiles,
        array &$replacedFiles = [],
    ): void {
        $disk = (string) config('registration-documents.disk', 'registration_documents');
        $extension = strtolower($file->extension() ?: pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION) ?: 'pdf');
        $path = 'customer-transmittals/'.$lockedForm->id.'/bank-receipt/'.Str::random(40).'.'.$extension;
        $contents = file_get_contents($file->getRealPath());
        if ($contents === false || ! Storage::disk($disk)->put($path, $contents)) {
            throw new \RuntimeException('The Bank/Company Transmittal Receipt could not be saved.');
        }

        $newFiles[] = ['disk' => $disk, 'path' => $path];
        app(EmergencyUploadBackup::class)->capture($file, 'customer-transmittals', $disk, $path);

        if (filled($lockedForm->bank_receipt_disk) && filled($lockedForm->bank_receipt_path)) {
            $replacedFiles[] = [
                'disk' => $lockedForm->bank_receipt_disk,
                'path' => $lockedForm->bank_receipt_path,
            ];
        }

        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $name = mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?: 'bank-transmittal-receipt.'.$extension, 0, 255);

        $lockedForm->update([
            'bank_receipt_disk' => $disk,
            'bank_receipt_path' => $path,
            'bank_receipt_original_name' => $name,
            'bank_receipt_mime_type' => $file->getMimeType(),
            'bank_receipt_size' => $file->getSize(),
            'bank_receipt_uploaded_by' => $user->id,
            'bank_receipt_uploaded_at' => $now,
        ]);
    }

    /**
     * Clear the Bank Transmittal Receipt on a locked CNC transmittal form once none of its linked records remain completed.
     *
     * @param  array<int, array{disk: string, path: string}>  $removedFiles
     */
    public function clearBankReceiptIfUnconfirmed(CustomerTransmittal $lockedForm, array &$removedFiles): void
    {
        if (! $lockedForm->hasBankReceipt()) {
            return;
        }

        $stillCompleted = $lockedForm->linkedRecordsQuery()
            ->where('has_original_cr', true)
            ->whereNotNull('bank_transmittal_completed_at')
            ->exists();

        if ($stillCompleted) {
            return;
        }

        if (filled($lockedForm->bank_receipt_disk) && filled($lockedForm->bank_receipt_path)) {
            $removedFiles[] = [
                'disk' => $lockedForm->bank_receipt_disk,
                'path' => $lockedForm->bank_receipt_path,
            ];
        }

        $lockedForm->update([
            'bank_receipt_disk' => null,
            'bank_receipt_path' => null,
            'bank_receipt_original_name' => null,
            'bank_receipt_mime_type' => null,
            'bank_receipt_size' => null,
            'bank_receipt_uploaded_by' => null,
            'bank_receipt_uploaded_at' => null,
        ]);
    }

    private function bankReceiptUndoIsLocked(CustomerTransmittal $transmittal, Collection $records): bool
    {
        if ($transmittal->isIndependentCnc()) {
            return false;
        }

        if (! $transmittal->isDocumentScoped()) {
            return ! $transmittal->isPhysicalPlate()
                && $records->contains(fn (LtoRecord $record) => $record->physical_plate_transmittal_id !== null);
        }

        return $records->contains(fn (LtoRecord $record) => $record->hasLaterPreparedTransmittal($transmittal->stepNumber(), $transmittal));
    }

    /** Refresh a pending printed form after vehicle corrections; it must be printed and signed again. */
    public function refresh(CustomerTransmittal $transmittal, User $user, ?array $include = null): void
    {
        abort_unless($this->canManage($user), 403);
        DB::transaction(function () use ($transmittal, $user, $include) {
            $records = $this->lockRegistrationRecords(array_column($transmittal->vehicles ?? [], 'id'));
            $records->load(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal']);
            $current = CustomerTransmittal::query()->lockForUpdate()->findOrFail($transmittal->id);
            abort_unless($this->visibleTransmittals($user)->whereKey($current->id)->exists(), 404);
            abort_unless($this->canMutateForm($user, $current), 403);
            abort_if($current->isTransmitted() || filled($current->path), 409, 'A form with a completed transmittal cannot be refreshed.');

            if ($current->isTransferred()) {
                foreach ($records as $record) {
                    $this->assertDocumentsStored($record);
                }
                $current->document_plan = $this->transferredPlan($records, $user, 'transmittal');
                $this->validatePreparedPlan($current, $records, $user, 'transmittal');
            } elseif ($include !== null) {
                if ($current->recordLink() !== 'records' || $current->isMixedFollowUp() || $records->contains(fn (LtoRecord $record) => $record->or_cr_transmittal_id
                    || $record->physical_plate_transmittal_id
                    || ($record->original_cr_transmittal_id && ! ($record->originalCrTransmittal?->isIndependentCnc() ?? false))
                    || $record->dealerReceiptSaved())) {
                    throw ValidationException::withMessages(['transmittal' => 'Only an unsigned Step 1 form without follow-ups or receiving confirmations can change its included documents.']);
                }

                [$type, $plan] = $this->primaryPlan($records, $include);
                $current->fill(['type' => $type, 'document_plan' => $plan]);
                $this->validatePreparedPlan($current, $records, $user, 'transmittal');
                foreach ($records as $record) {
                    $record->update(['customer_transmittal_includes_plate' => $current->includesDocument('physical_plate'), 'updated_by' => $user->id]);
                }
            } elseif ($current->isDocumentScoped()) {
                $this->validatePreparedPlan($current, $records, $user, 'transmittal');
            } elseif ($current->isPhysicalPlate()) {
                if ($records->contains(fn (LtoRecord $record) => ! $record->step1TransmittalConfirmed())) {
                    $prerequisite = $current->isCncDestination()
                        ? 'CNC confirms Bank/Company Transmittal'
                        : 'the dealer saves received items';
                    throw ValidationException::withMessages(['transmittal' => "Step 2 is locked until {$prerequisite} for the first transmittal of every vehicle."]);
                }
                $readyCount = $this->readyUnits(LtoRecord::query(), $user)
                    ->where('lto_records.physical_plate_transmittal_id', $current->id)
                    ->where('lto_records.has_physical_plate', true)
                    ->where('lto_records.customer_transmittal_includes_plate', false)
                    ->whereHas('customerTransmittal', fn (Builder $t) => $t
                        ->where('status', 'Transmitted')->whereNotNull('transmitted_at')->whereNotNull('path')->where('path', '!=', ''))
                    ->count();
                if ($records->count() !== $current->records_count || $readyCount !== $current->records_count) {
                    throw ValidationException::withMessages(['transmittal' => 'Confirm physical plate availability and restore OR and CR documents before refreshing this Physical Plate transmittal.']);
                }
                foreach ($records as $record) {
                    $this->assertDocumentsStored($record);
                }
            } else {
                if ($records->count() !== $current->records_count
                    || $this->readyUnits(LtoRecord::query(), $user)->where('customer_transmittal_id', $current->id)->count() !== $current->records_count) {
                    throw ValidationException::withMessages(['transmittal' => 'Restore the OR and CR documents and resolve pending transfers or short payments before refreshing this form. Physical plate availability is optional.']);
                }
                if ($current->isFinancing() && $records->contains(fn (LtoRecord $record) => ! (bool) $record->has_original_cr)) {
                    throw ValidationException::withMessages(['transmittal' => 'CR Original Copy must be confirmed for every vehicle before refreshing a CNC transmittal.']);
                }
                foreach ($records as $record) {
                    $this->assertDocumentsStored($record);
                    if ($this->primaryTypeFor($record) !== $current->type) {
                        throw ValidationException::withMessages(['transmittal' => 'The vehicle transmittal type has changed. Restore the Cash or Financing type used for this form before refreshing it.']);
                    }
                    $record->update([
                        'customer_transmittal_includes_plate' => (bool) $record->has_physical_plate,
                        'updated_by' => $user->id,
                    ]);
                }
            }
            $current->update([
                'vehicles' => $records->map(fn (LtoRecord $record) => $this->snapshot($record, $current->type, $current->document_plan))->all(),
                'prepared_by' => $user->id, 'prepared_by_name' => $user->name,
            ]);
        }, 3);
    }

    private function validatePreparedPlan(CustomerTransmittal $form, Collection $records, User $user, string $field): void
    {
        $link = CustomerTransmittal::recordLinks()[$form->recordLink()];
        $origin = $form->isIndependentCnc() ? $this->cncPreparationArea($form) : null;
        $ready = $origin !== null
            ? $this->readyUnits($this->incomingTransferCustomerUnits($user), null)
            : $this->readyUnits(LtoRecord::query(), $user);
        $linkedReadyCount = $form->isMixedFollowUp()
            ? $ready->where(fn (Builder $linked) => $linked
                ->where('lto_records.or_cr_transmittal_id', $form->id)
                ->orWhere('lto_records.physical_plate_transmittal_id', $form->id)
                ->orWhere('lto_records.original_cr_transmittal_id', $form->id))->count()
            : $ready->where('lto_records.'.$link, $form->id)->count();
        if ($records->count() !== $form->records_count || $linkedReadyCount !== $form->records_count) {
            throw ValidationException::withMessages([$field => 'Every vehicle must still have OR and CR with no pending transfer or unpaid short payments.']);
        }

        if ($form->isTransferred()) {
            if ($this->transferredPlan($records, $user, $field) != $form->document_plan) {
                throw ValidationException::withMessages([$field => 'The transfer or its document requirements changed. Refresh the form before uploading the signed scan.']);
            }

            return;
        }

        if ($form->isIndependentCnc()) {
            foreach ($records as $record) {
                if (! $record->has_original_cr) {
                    throw ValidationException::withMessages([$field => 'Confirm Original CR for every vehicle before transmitting this CNC form.']);
                }
                if ((float) ($record->outstanding_balance ?? 0) <= 0) {
                    throw ValidationException::withMessages([$field => 'Original CR can be sent to CNC only while the vehicle has an outstanding balance.']);
                }
            }
            if ($origin !== null) {
                $form->document_plan = $form->document_plan + ['origin_area' => $origin];
            }

            return;
        }

        if ($form->stepNumber() === 1) {
            $this->primaryPlan($records, [
                'destination' => $form->isCncDestination() ? 'cnc' : 'dealer',
                'original_cr' => $form->includesDocument('original_cr'),
                'physical_plate' => $form->includesDocument('physical_plate'),
            ]);

            return;
        }

        foreach ($records as $record) {
            $primary = $record->customerTransmittal;
            if (! $primary?->isDocumentScoped()
                || ($form->includesDocumentFor('original_cr', $record) && ! $record->has_original_cr)
                || ($form->includesDocumentFor('physical_plate', $record) && ! $record->has_physical_plate)) {
                throw ValidationException::withMessages([$field => 'Confirm the required document before transmitting this form.']);
            }
            if ($form->includesDocumentFor('original_cr', $record) && ! $form->isCncDestination() && (float) ($record->outstanding_balance ?? 0) > 0) {
                throw ValidationException::withMessages([$field => 'Original CR can be sent to Dealer only while the vehicle has no outstanding balance.']);
            }
            if ($form->includesDocument('original_cr') && $form->isCncDestination() && (float) ($record->outstanding_balance ?? 0) <= 0) {
                throw ValidationException::withMessages([$field => 'Original CR can be sent to CNC only while the vehicle has an outstanding balance.']);
            }
        }
    }

    public function typeFor(LtoRecord $record): string
    {
        if ($record->isReadyForPhysicalPlateTransmittal()
            || ($record->physical_plate_transmittal_id !== null && $record->hasPartialStep1Transmittal())) {
            return CustomerTransmittal::TYPE_PHYSICAL_PLATE;
        }

        return $this->primaryTypeFor($record);
    }

    private function primaryTypeFor(LtoRecord $record): string
    {
        $type = strtolower(trim((string) $record->transmittal_type));
        if (! in_array($type, [CustomerTransmittal::TYPE_CASH, CustomerTransmittal::TYPE_FINANCING], true)) {
            throw ValidationException::withMessages(['record_ids' => 'Every selected vehicle must have a Cash or Financing transmittal type.']);
        }

        return $type;
    }

    private function applyPhysicalPlateEligibility(Builder $query): Builder
    {
        $signed = fn (Builder $transmittal) => $transmittal->where('status', 'Transmitted')->whereNotNull('transmitted_at')
            ->whereNotNull('path')->where('path', '!=', '');

        return $query
            ->whereNotNull('lto_records.customer_transmittal_id')
            ->whereNull('lto_records.physical_plate_transmittal_id')
            ->where('lto_records.has_physical_plate', true)
            ->where('lto_records.customer_transmittal_includes_plate', false)
            ->where(function (Builder $eligible) use ($signed) {
                // Document-scoped transmittals are independent: Physical Plate can be prepared whenever confirmed.
                $eligible->where(fn (Builder $planned) => $planned
                    ->whereHas('customerTransmittal', fn (Builder $form) => $form->whereNotNull('document_plan')))
                    ->orWhere(fn (Builder $legacy) => $legacy
                        ->whereHas('customerTransmittal', fn (Builder $form) => $signed($form)->whereNull('document_plan'))
                        ->where(function (Builder $step1Confirmed) {
                            $step1Confirmed->where(fn (Builder $cnc) => $cnc
                                ->whereHas('customerTransmittal', fn (Builder $form) => $form->where('type', CustomerTransmittal::TYPE_FINANCING))
                                ->where('lto_records.has_original_cr', true)->whereNotNull('lto_records.bank_transmittal_completed_at'))
                                ->orWhere(fn (Builder $dealer) => $dealer
                                    ->whereHas('customerTransmittal', fn (Builder $form) => $form->where('type', '!=', CustomerTransmittal::TYPE_FINANCING))
                                    ->whereNotNull('lto_records.dealer_receipt_saved_at'));
                        }));
            });
    }

    private function applyOriginalCrEligibility(Builder $query): Builder
    {
        return $query
            ->whereNull('lto_records.original_cr_transmittal_id')
            ->where('lto_records.has_original_cr', true)
            ->where(function (Builder $eligibility) {
                // Independent CNC track: financing vehicles can transmit Original CR to CNC anytime regardless of Dealer transmittals.
                $eligibility->where(fn (Builder $independentCnc) => $independentCnc
                    ->whereRaw('COALESCE(lto_records.outstanding_balance, 0) > 0')
                    ->whereDoesntHave('latestAcceptedTransferRequest')
                    ->where(fn (Builder $notLegacyCnc) => $notLegacyCnc
                        ->whereNull('lto_records.customer_transmittal_id')
                        ->orWhereHas('customerTransmittal', fn (Builder $form) => $form
                            ->where('customer_transmittals.type', '!=', CustomerTransmittal::TYPE_FINANCING))))
                    // Cash / zero-balance Dealer Original CR (independent once confirmed).
                    ->orWhere(fn (Builder $dealerOriginalCr) => $dealerOriginalCr
                        ->whereRaw('COALESCE(lto_records.outstanding_balance, 0) <= 0')
                        ->whereNotNull('lto_records.customer_transmittal_id')
                        ->whereHas('customerTransmittal', fn (Builder $form) => $form
                            ->whereNotNull('customer_transmittals.document_plan')
                            ->where('customer_transmittals.type', CustomerTransmittal::TYPE_CASH)
                            ->where('customer_transmittals.document_plan', 'not like', '%"original_cr"%')));
            });
    }

    private function applyOrCrEligibility(Builder $query): Builder
    {
        $signed = fn (Builder $transmittal) => $transmittal->where('status', 'Transmitted')->whereNotNull('transmitted_at')
            ->whereNotNull('path')->where('path', '!=', '');

        return $query
            ->whereNotNull('lto_records.customer_transmittal_id')
            ->whereNull('lto_records.or_cr_transmittal_id')
            ->whereNull('lto_records.physical_plate_transmittal_id')
            ->where('lto_records.has_original_cr', true)
            ->whereNotNull('lto_records.bank_transmittal_completed_at')
            ->whereHas('customerTransmittal', fn (Builder $form) => $signed($form)
                ->whereNotNull('customer_transmittals.document_plan')
                ->where('customer_transmittals.type', CustomerTransmittal::TYPE_FINANCING));
    }

    private function readyUnits(Builder $query, ?User $user): Builder
    {
        if ($user) {
            $query->whereIn('lto_records.id', $this->workflow->visibleRecords($user)->select('lto_records.id'));
        }

        return $this->workflow->transmittalReadyUnits($query);
    }

    private function selectionRecords(User $user): Builder
    {
        return LtoRecord::query()->where(fn (Builder $records) => $records
            ->whereIn('lto_records.id', $this->workflow->visibleRecords($user)->select('lto_records.id'))
            ->orWhereIn('lto_records.id', $this->incomingTransferCustomerUnits($user)->select('lto_records.id')));
    }

    private function assertDocumentsStored(LtoRecord $record): void
    {
        if ($record->wasImportedClosed()) {
            $documents = $record->importedRegistrationDocuments;
        } else {
            $registration = $record->paymentRequests()->where('request_type', LtoRequestWorkflow::REGISTRATION)
                ->whereNotIn('payment_requests.status', ['Cancelled', 'Rejected'])->latest('payment_requests.id')
                ->with(['items' => fn ($items) => $items->where('lto_record_id', $record->id)->with('registrationDocuments')])->first();
            $documents = $registration?->items->first()?->registrationDocuments ?? collect();
        }
        if ($documents->count() !== 2) {
            throw ValidationException::withMessages(['record_ids' => 'Both OR and CR are required for every vehicle in a transmittal.']);
        }
        foreach ($documents as $document) {
            if (! Storage::disk($document->disk)->exists($document->path)) {
                throw ValidationException::withMessages(['record_ids' => 'A registration document is missing from storage. Restore it before transmitting this vehicle.']);
            }
        }
    }

    /** Lock registration parents and lines before vehicles, as registration undo and reset do. */
    private function lockRegistrationRecords(array $ids, ?User $user = null): Collection
    {
        $visibleIds = $user
            ? $this->selectionRecords($user)->whereKey($ids)->orderBy('id')->pluck('lto_records.id')->all()
            : $ids;
        if ($visibleIds === []) {
            return (new LtoRecord)->newCollection();
        }
        $requests = PaymentRequest::query()->whereHas('items', fn (Builder $items) => $items->whereIn('lto_record_id', $visibleIds))
            ->orderBy('id')->lockForUpdate()->get(['id']);
        PaymentRequestItem::query()->whereIn('payment_request_id', $requests->modelKeys())
            ->orderBy('id')->lockForUpdate()->get(['id']);

        $recordsQuery = $user ? $this->selectionRecords($user) : LtoRecord::query();

        return $recordsQuery->whereKey($visibleIds)->orderBy('id')->lockForUpdate()->get();
    }

    private function assertSnapshotUnchanged(CustomerTransmittal $transmittal, Collection $records): void
    {
        $snapshots = collect($transmittal->vehicles ?? [])->keyBy('id');
        foreach ($records as $record) {
            // Legacy forms did not record Original CR confirmation.
            $stored = $snapshots->get($record->id, []) + ['has_original_cr' => false];
            $current = $this->snapshot($record, $transmittal->type, $transmittal->document_plan);
            if ($transmittal->isTransferred() && ! array_key_exists('original_cr_for_cnc', $stored)) {
                unset($current['original_cr_for_cnc']);
            }
            if (! $transmittal->isDocumentScoped() && ! $transmittal->isFinancing()) {
                unset($stored['has_original_cr'], $current['has_original_cr']);
            }
            // JSON object key ordering differs between database engines; compare by keys and values.
            if ($current != $stored) {
                throw ValidationException::withMessages(['document' => 'Vehicle information changed after this form was created. Refresh the form, then print and sign the refreshed copy before uploading its scan.']);
            }
        }
    }

    private function previewSnapshot(LtoRecord $record, string $type, ?array $plan): array
    {
        $vehicle = $this->snapshot($record, $type, $plan);
        $vehicle['original_cr_confirmed'] = (bool) $record->has_original_cr;
        if ($plan === null) {
            return $vehicle;
        }

        $isCncPlan = ($plan['destination'] ?? null) === 'cnc'
            || (($plan['destination'] ?? null) === null && in_array($type, [CustomerTransmittal::TYPE_FINANCING, CustomerTransmittal::TYPE_ORIGINAL_CR], true));
        if ($isCncPlan) {
            $vehicle['preview_documents'] = array_intersect($plan['documents'], ['original_cr']);

            return $vehicle;
        }

        $priorDocuments = $plan['step'] > 1
            ? $record->documentScopedForms()
                ->filter(fn (CustomerTransmittal $form) => $form->stepNumber() < $plan['step'] && $form->isTransmitted() && ! $form->isCncDestination())
                ->flatMap(fn (CustomerTransmittal $form) => $form->documentsForRecord($record))
                ->all()
            : [];
        $vehicle['preview_documents'] = array_values(array_unique([...$priorDocuments, ...($vehicle['transmitted_documents'] ?? $plan['documents'])]));

        return $vehicle;
    }

    private function snapshot(LtoRecord $record, ?string $type = null, ?array $plan = null): array
    {
        $resolvedType = $type ?? $this->typeFor($record);
        $vehicle = ['id' => $record->id, 'brand' => $record->brand, 'has_original_cr' => (bool) $record->has_original_cr];
        foreach (array_keys(VehicleFields::definitions()) as $field) {
            $value = $record->getAttribute($field);
            $vehicle[$field] = $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
        }

        if ($plan !== null) {
            $documents = isset($plan['record_documents'][$record->id]) && is_array($plan['record_documents'][$record->id])
                ? $plan['record_documents'][$record->id]
                : $plan['documents'];
            $isCncPlan = ($plan['destination'] ?? null) === 'cnc'
                || (($plan['destination'] ?? null) === null && in_array($resolvedType, [CustomerTransmittal::TYPE_FINANCING, CustomerTransmittal::TYPE_ORIGINAL_CR], true));
            if (! $isCncPlan && in_array('original_cr', $documents, true)
                && ((float) ($record->outstanding_balance ?? 0) > 0 || ! (bool) $record->has_original_cr)) {
                $documents = array_values(array_diff($documents, ['original_cr']));
            }
            if ($plan['step'] > 1) {
                $vehicle['initial_transmittal_ref'] = $record->customerTransmittal?->reference();
            }
            if ($resolvedType === CustomerTransmittal::TYPE_TRANSFERRED) {
                $vehicle['original_cr_for_cnc'] = (float) ($record->outstanding_balance ?? 0) > 0
                    && ! $record->hasOriginalCrTransmittedToCnc();
            }

            return array_replace($vehicle, [
                'transmittal_type' => CustomerTransmittal::TYPES[$resolvedType],
                'transmitted_documents' => $documents,
                'official_receipt' => in_array('or', $documents, true),
                'certificate_of_registration' => in_array('cr_copy', $documents, true),
                'has_original_cr' => in_array('original_cr', $documents, true),
                'has_physical_plate' => in_array('physical_plate', $documents, true),
            ]);
        }

        if ($resolvedType === CustomerTransmittal::TYPE_PHYSICAL_PLATE) {
            return $vehicle + [
                'transmittal_type' => 'Physical Plate',
                'initial_transmittal_ref' => $record->customerTransmittal?->reference(),
                'official_receipt' => $record->hasOfficialReceipt(),
                'certificate_of_registration' => $record->hasCertificateOfRegistration(),
                'has_physical_plate' => (bool) $record->has_physical_plate,
            ];
        }

        $vehicleTransmittalType = (float) ($record->outstanding_balance ?? 0) > 0 ? 'Financing' : 'Cash';

        return $vehicle + [
            'transmittal_type' => $vehicleTransmittalType,
            'official_receipt' => $record->hasOfficialReceipt(),
            'certificate_of_registration' => $record->hasCertificateOfRegistration(),
            'has_physical_plate' => (bool) $record->has_physical_plate,
        ];
    }
}
