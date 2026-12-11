<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\PropertyRequest;
use App\Models\User;
use App\Support\PmActionConfirmation;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class RequestAssignmentController extends Controller
{
    public function update(Request $request, PropertyRequest $propertyRequest)
    {
        $this->ensurePmUser($request, $propertyRequest);
        $validated = $request->validate([
            'assignment_type' => ['required', Rule::in(['dial_a', 'in_house', 'others'])],
            'assignment_type_other' => ['nullable', 'string', 'max:255', Rule::requiredIf($request->input('assignment_type') === 'others')],
            'priority' => ['required', Rule::in(['regular', 'urgent'])],
            'remarks' => ['required', 'string', 'max:1000'],
        ]);

        return DB::transaction(function () use ($request, $propertyRequest, $validated) {
            $propertyRequest = PropertyRequest::whereKey($propertyRequest->id)->lockForUpdate()->firstOrFail();
            $isReview = $propertyRequest->isAwaitingPmReview();
            if (! $isReview) {
                throw ValidationException::withMessages(['assignment' => $propertyRequest->hasProceeded()
                    ? 'This request has proceeded. Only an Administrator or PM Manager can undo its assignment.'
                    : 'Undo Assigned before editing the assignment decision.']);
            }
            $previousType = $propertyRequest->assignment_type;

            $actor = $request->user();
            abort_if(
                $validated['priority'] !== $propertyRequest->priority && ! $actor->canEditRequestPriority(),
                403,
                'Only PM Managers can edit priority status.'
            );
            $previousState = $propertyRequest->only(['status', 'completed_at', 'in_house_completed_at']);
            $updates = [
                'assignment_type' => $validated['assignment_type'],
                'assignment_type_other' => $validated['assignment_type'] === 'others' ? trim((string) ($validated['assignment_type_other'] ?? '')) : null,
                'assigned_at' => now(),
                'assignment_phase' => 'assigned',
                'assignment_proceeded_at' => null,
                ...$this->actorSnapshot('assignment', $actor),
            ];
            if (isset($validated['priority'])) {
                $updates['priority'] = $validated['priority'];
            }
            if (isset($validated['remarks'])) {
                $updates['priority_remarks'] = $validated['remarks'];
            }
            if ($isReview) {
                $updates += [
                    'pm_reviewed_at' => $propertyRequest->pm_reviewed_at ?? now(),
                    'pm_reviewed_by_id' => $actor->id,
                    'pm_reviewed_by_name' => $actor->name,
                    'pm_reviewed_by_role' => $actor->role,
                ];
            }

            if ($propertyRequest->has_been_interacted || $propertyRequest->pm_reviewed_at || $propertyRequest->assigned_at) {
                $updates['has_been_interacted'] = true;
            }

            if ($previousType && $previousType !== 'pending_review' && $previousType !== $validated['assignment_type']) {
                $updates['previous_assignment_type'] = $previousType;
                if ($propertyRequest->priority_remarks) {
                    $updates['previous_priority_remarks'] = $propertyRequest->priority_remarks;
                }
                $inspRemarks = $propertyRequest->in_house_inspection_remarks ?: $propertyRequest->inspection_remarks ?: $propertyRequest->previous_inspection_remarks;
                if ($inspRemarks) {
                    $updates['previous_inspection_remarks'] = $inspRemarks;
                }
                if ($previousType === 'in_house' || $previousType === 'others') {
                    if ($propertyRequest->in_house_inspection_start_date || $propertyRequest->in_house_inspection_completed_at || $propertyRequest->in_house_inspection_remarks || $propertyRequest->inHouseInspectionFiles()->exists() || $propertyRequest->previous_inspection_start_date || $propertyRequest->previous_inspection_type === 'in_house') {
                        $updates['previous_inspection_type'] = 'in_house';
                        $updates['previous_inspection_start_date'] = $propertyRequest->previous_inspection_start_date ?: $propertyRequest->in_house_inspection_start_date;
                        $updates['previous_inspection_end_date'] = $propertyRequest->previous_inspection_end_date ?: $propertyRequest->in_house_inspection_end_date;
                        $updates['previous_inspection_personnel'] = $propertyRequest->previous_inspection_personnel ?: $propertyRequest->in_house_personnel;
                        $updates['previous_inspection_equipment'] = $propertyRequest->previous_inspection_equipment ?: $propertyRequest->in_house_inspection_equipment;
                        $updates['previous_inspection_completed_at'] = $propertyRequest->previous_inspection_completed_at ?: $propertyRequest->in_house_inspection_completed_at;
                    }
                } elseif ($previousType === 'dial_a') {
                    if ($propertyRequest->inspection_date || $propertyRequest->inspection_completed_at || $propertyRequest->inspection_remarks || $propertyRequest->previous_inspection_start_date || $propertyRequest->previous_inspection_type === 'dial_a') {
                        $updates['previous_inspection_type'] = 'dial_a';
                        $updates['previous_inspection_start_date'] = $propertyRequest->previous_inspection_start_date ?: $propertyRequest->inspection_date;
                        $updates['previous_inspection_end_date'] = $propertyRequest->previous_inspection_end_date ?: $propertyRequest->inspection_end_date;
                        $updates['previous_inspection_start_time'] = $propertyRequest->previous_inspection_start_time ?: $propertyRequest->inspection_start_time;
                        $updates['previous_inspection_end_time'] = $propertyRequest->previous_inspection_end_time ?: $propertyRequest->inspection_end_time;
                        $reps = collect([$propertyRequest->representative_1, $propertyRequest->representative_2, $propertyRequest->representative_3])->filter()->values()->implode(', ');
                        $updates['previous_inspection_personnel'] = $propertyRequest->previous_inspection_personnel ?: ($reps ?: null);
                        $updates['previous_inspection_completed_at'] = $propertyRequest->previous_inspection_completed_at ?: $propertyRequest->inspection_completed_at;
                    }
                }
                $updates['has_been_interacted'] = true;
            }

            if (in_array($validated['assignment_type'], ['in_house', 'others'], true) && ! in_array($previousType, ['in_house', 'others'], true)) {
                $updates += [
                    'dial_a_status' => $propertyRequest->status,
                    'dial_a_completed_at' => $propertyRequest->completed_at,
                    'in_house_requested_at' => now(),
                    ...$this->actorSnapshot('in_house_inspection', $actor),
                    // A resumed assignment requires a fresh, explicit completion.
                    'in_house_completed_at' => null,
                    'status' => 'on_going',
                    'completed_at' => null,
                ];
            } elseif ($validated['assignment_type'] === 'dial_a' && $previousType !== 'dial_a') {
                $updates += $this->dialAState($propertyRequest);
                if (! $propertyRequest->assigned_support_id) {
                    $updates['assigned_support_id'] = User::whereIn('role', ['dial_a', 'pm_support', 'dial_lead'])
                        ->where('is_active', true)->orderBy('id')->value('id');
                }
            }

            // Keep old alerts readable without letting them acknowledge the new assignment.
            $propertyRequest->notifications()
                ->whereIn('data->kind', ['new_request', 'assignment_changed', 'assignment_proceeded'])
                ->whereNull('data->superseded_assignment_at')
                ->update(['data->superseded_assignment_at' => now()->toDateTimeString()]);

            $propertyRequest->update($updates);
            $label = $propertyRequest->assignment_label;
            AuditLog::record(
                $isReview ? 'request_pm_reviewed' : 'request_assignment_changed',
                "{$propertyRequest->reference_no} was assigned to {$label} by {$actor->role_label} {$actor->name}.",
                $propertyRequest,
                [
                    'previous_assignment_type' => $previousType,
                    'assignment_type' => $propertyRequest->assignment_type,
                    'assignment_type_other' => $propertyRequest->assignment_type_other,
                    'previous_state' => $previousState,
                    'actor' => $this->actorSnapshot('assignment', $actor),
                    'saved_workflow_and_files_retained' => true,
                    'priority' => $propertyRequest->priority,
                    'remarks' => $propertyRequest->priority_remarks,
                ]
            );

            return $this->redirect($propertyRequest, "Request assigned to {$label}. Select Proceed to confirm, or Undo Assigned to edit the decision.");
        });
    }

    public function proceed(Request $request, PropertyRequest $propertyRequest)
    {
        $this->ensurePmUser($request, $propertyRequest);

        return DB::transaction(function () use ($request, $propertyRequest) {
            $propertyRequest = PropertyRequest::whereKey($propertyRequest->id)->lockForUpdate()->firstOrFail();
            if (! $propertyRequest->isAssignmentStaged()) {
                throw ValidationException::withMessages(['assignment' => 'Assign this request before proceeding. Refresh if it was already confirmed.']);
            }
            $propertyRequest->update(['assignment_phase' => 'proceeded', 'assignment_proceeded_at' => now()]);
            AuditLog::record('request_assignment_proceeded', "{$propertyRequest->reference_no} assignment was confirmed by {$request->user()->role_label} {$request->user()->name}.", $propertyRequest);

            return $this->redirect($propertyRequest, 'Assignment confirmed. Only an Administrator or PM Manager can undo it now.');
        });
    }

    public function undo(Request $request, PropertyRequest $propertyRequest)
    {
        abort_unless($request->user()->isManager() || $request->user()->isAdmin(), 403);

        return DB::transaction(function () use ($request, $propertyRequest) {
            $propertyRequest = PropertyRequest::whereKey($propertyRequest->id)->lockForUpdate()->firstOrFail();
            abort_if($propertyRequest->hasProceeded() && ! $request->user()->canUndoWorkflow(), 403, 'Only an Administrator or PM Manager can undo an assignment after Proceed.');
            if ($propertyRequest->isAwaitingPmReview()) {
                throw ValidationException::withMessages(['assignment' => 'The assignment is already open for editing.']);
            }
            if ($propertyRequest->hasProceeded() || $request->user()->isAdmin()) {
                PmActionConfirmation::validate($request);
            }
            if ($step = $propertyRequest->nextWorkflowStepToUndoForAssignment()) {
                throw ValidationException::withMessages([
                    'assignment' => "Undo {$step} before undoing the assignment.",
                ]);
            }
            $before = $propertyRequest->only(['assignment_type', 'assignment_phase', 'priority', 'priority_remarks', 'assigned_at', 'assignment_proceeded_at']);
            $undoUpdates = [
                'assignment_phase' => 'unassigned',
                'assignment_proceeded_at' => null,
                'has_been_interacted' => true,
            ];
            if ($propertyRequest->assignment_type && $propertyRequest->assignment_type !== 'pending_review') {
                $undoUpdates['previous_assignment_type'] = $propertyRequest->assignment_type;
            }
            if ($propertyRequest->priority_remarks) {
                $undoUpdates['previous_priority_remarks'] = $propertyRequest->priority_remarks;
            }
            $inspRemarks = $propertyRequest->in_house_inspection_remarks ?: $propertyRequest->inspection_remarks ?: $propertyRequest->previous_inspection_remarks;
            if ($inspRemarks) {
                $undoUpdates['previous_inspection_remarks'] = $inspRemarks;
            }
            if (in_array($propertyRequest->assignment_type, ['in_house', 'others'], true)) {
                if ($propertyRequest->in_house_inspection_start_date || $propertyRequest->in_house_inspection_completed_at || $propertyRequest->in_house_inspection_remarks || $propertyRequest->inHouseInspectionFiles()->exists() || $propertyRequest->previous_inspection_start_date) {
                    $undoUpdates['previous_inspection_type'] = 'in_house';
                    $undoUpdates['previous_inspection_start_date'] = $propertyRequest->previous_inspection_start_date ?: $propertyRequest->in_house_inspection_start_date;
                    $undoUpdates['previous_inspection_end_date'] = $propertyRequest->previous_inspection_end_date ?: $propertyRequest->in_house_inspection_end_date;
                    $undoUpdates['previous_inspection_personnel'] = $propertyRequest->previous_inspection_personnel ?: $propertyRequest->in_house_personnel;
                    $undoUpdates['previous_inspection_equipment'] = $propertyRequest->previous_inspection_equipment ?: $propertyRequest->in_house_inspection_equipment;
                    $undoUpdates['previous_inspection_completed_at'] = $propertyRequest->previous_inspection_completed_at ?: $propertyRequest->in_house_inspection_completed_at;
                }
            } elseif ($propertyRequest->assignment_type === 'dial_a') {
                if ($propertyRequest->inspection_date || $propertyRequest->inspection_completed_at || $propertyRequest->inspection_remarks || $propertyRequest->previous_inspection_start_date) {
                    $undoUpdates['previous_inspection_type'] = 'dial_a';
                    $undoUpdates['previous_inspection_start_date'] = $propertyRequest->previous_inspection_start_date ?: $propertyRequest->inspection_date;
                    $undoUpdates['previous_inspection_end_date'] = $propertyRequest->previous_inspection_end_date ?: $propertyRequest->inspection_end_date;
                    $undoUpdates['previous_inspection_start_time'] = $propertyRequest->previous_inspection_start_time ?: $propertyRequest->inspection_start_time;
                    $undoUpdates['previous_inspection_end_time'] = $propertyRequest->previous_inspection_end_time ?: $propertyRequest->inspection_end_time;
                    $reps = collect([$propertyRequest->representative_1, $propertyRequest->representative_2, $propertyRequest->representative_3])->filter()->values()->implode(', ');
                    $undoUpdates['previous_inspection_personnel'] = $propertyRequest->previous_inspection_personnel ?: ($reps ?: null);
                    $undoUpdates['previous_inspection_completed_at'] = $propertyRequest->previous_inspection_completed_at ?: $propertyRequest->inspection_completed_at;
                }
            }
            $propertyRequest->update($undoUpdates);
            AuditLog::record('request_assignment_undone', "{$propertyRequest->reference_no} assignment was reopened by {$request->user()->role_label} {$request->user()->name}.", $propertyRequest, ['before' => $before, 'workflow_and_files_retained' => true]);

            return $this->redirect($propertyRequest, 'Assignment undone. The PM team can edit priority, remarks, and assignment again.');
        });
    }

    public function workOrder(Request $request, PropertyRequest $propertyRequest)
    {
        $this->ensurePmUser($request, $propertyRequest);
        if (is_string($request->input('in_house_work_order'))) {
            $request->merge(['in_house_work_order' => trim($request->input('in_house_work_order'))]);
        }
        $validated = $request->validate([
            'in_house_work_order' => ['required', 'string', 'max:20000'],
        ]);

        return DB::transaction(function () use ($request, $propertyRequest, $validated) {
            $propertyRequest = PropertyRequest::whereKey($propertyRequest->id)->lockForUpdate()->firstOrFail();
            $this->ensureInHouse($propertyRequest);
            if ($propertyRequest->in_house_completed_at || $propertyRequest->completed_at) {
                throw ValidationException::withMessages(['in_house_work_order' => 'This In house request is already completed. Reassign it before changing the Work Order.']);
            }
            if ($propertyRequest->in_house_work_order === $validated['in_house_work_order'] && $propertyRequest->in_house_work_order_at) {
                return $this->redirect($propertyRequest, 'Work Order is unchanged.', 'step-work-order');
            }

            $previousWorkOrder = $propertyRequest->in_house_work_order;
            $propertyRequest->update([
                'in_house_work_order' => $validated['in_house_work_order'],
                'in_house_work_order_at' => now(),
                ...$this->actorSnapshot('in_house_work_order', $request->user()),
                'status' => 'on_going',
            ]);
            AuditLog::record(
                'in_house_work_order_saved',
                "{$propertyRequest->reference_no} In house Work Order was saved by {$request->user()->role_label} {$request->user()->name}.",
                $propertyRequest,
                ['previous_work_order' => $previousWorkOrder, 'work_order' => $validated['in_house_work_order'], 'actor' => $this->actorSnapshot('in_house_work_order', $request->user())]
            );

            return $this->redirect($propertyRequest, 'In house Work Order saved. A Completion Report can now be uploaded.', 'step-work-order');
        });
    }

    public function schedule(Request $request, PropertyRequest $propertyRequest, string $stage)
    {
        $this->ensureStrictPmManager($request, $propertyRequest);
        $this->normalizePersonnelInput($request);
        $this->normalizeEquipmentInput($request);
        if (! $request->filled('schedule_start_date')) {
            $request->merge(['schedule_start_date' => now()->toDateString()]);
        }
        $stages = [
            'inspection' => ['Inspection', 'in_house_inspection_start_date', 'in_house_inspection_end_date', 'in_house_inspection_equipment'],
            'work-order' => ['Work Order', 'in_house_work_order_start_date', 'in_house_work_order_end_date', 'in_house_work_order_equipment'],
            'completion' => ['Completion Report', 'in_house_completion_start_date', 'in_house_completion_end_date', null],
        ];
        abort_unless(isset($stages[$stage]), 404);

        $validated = $request->validate([
            'in_house_personnel' => ['required', 'array', 'min:1', 'max:5'],
            'in_house_personnel.*' => ['required', 'string', 'max:100', 'distinct:ignore_case'],
            'in_house_equipment' => ['nullable', 'array', 'max:10'],
            'in_house_equipment.*' => ['nullable', 'string', 'max:100'],
            'schedule_start_date' => ['required', 'date'],
            'schedule_end_date' => ['required', 'date', 'after_or_equal:schedule_start_date'],
        ], [
            'in_house_personnel.required' => 'Enter the in-house personnel or team that will receive this schedule.',
            'schedule_start_date.required' => 'Choose a schedule start date.',
            'schedule_end_date.required' => 'Choose a schedule end date.',
            'schedule_end_date.after_or_equal' => 'The schedule end date must be on or after the start date.',
        ]);

        return DB::transaction(function () use ($request, $propertyRequest, $validated, $stages, $stage) {
            $propertyRequest = PropertyRequest::whereKey($propertyRequest->id)->lockForUpdate()->firstOrFail();
            $this->ensureInHouse($propertyRequest);
            if ($stage === 'work-order' && ! $propertyRequest->in_house_inspection_completed_at) {
                throw ValidationException::withMessages(['schedule_start_date' => 'Complete the Inspection Request before scheduling the Work Order.']);
            }
            if ($stage === 'completion' && ! ($propertyRequest->in_house_work_order_completed_at || $propertyRequest->in_house_work_order_at)) {
                throw ValidationException::withMessages(['schedule_start_date' => 'Complete the Work Order before scheduling the Completion Report.']);
            }
            [$label, $startField, $endField, $equipmentField] = $stages[$stage];
            $beforeFields = array_filter(['in_house_personnel', $startField, $endField, $equipmentField]);
            $before = $propertyRequest->only($beforeFields);

            $updatePayload = [
                'has_been_interacted' => true,
                'in_house_personnel' => $this->personnelString($validated['in_house_personnel']),
                $startField => $validated['schedule_start_date'],
                $endField => $validated['schedule_end_date'],
            ];

            if ($equipmentField) {
                $updatePayload[$equipmentField] = $this->equipmentString($validated['in_house_equipment'] ?? []);
            }

            $propertyRequest->update($updatePayload);

            AuditLog::record(
                'in_house_schedule_saved',
                "{$propertyRequest->reference_no} {$label} schedule was saved for ".implode(', ', $propertyRequest->in_house_personnel_list)." by {$request->user()->role_label} {$request->user()->name}.",
                $propertyRequest,
                [
                    'stage' => $stage,
                    'previous_schedule' => $before,
                    'start_date' => $propertyRequest->$startField?->format('Y-m-d'),
                    'end_date' => $propertyRequest->$endField?->format('Y-m-d'),
                    'in_house_personnel' => $propertyRequest->in_house_personnel,
                    'equipment' => $equipmentField ? $propertyRequest->$equipmentField : null,
                ]
            );

            return $this->redirect($propertyRequest, "{$label} schedule saved. The in-house schedule report is ready to print or save as PDF.", "step-{$stage}");
        });
    }

    public function completeInspection(Request $request, PropertyRequest $propertyRequest)
    {
        $this->ensurePmUser($request, $propertyRequest);
        $isSaveDraft = $request->input('action_type') === 'save_draft' || $request->filled('save_draft');

        $storedPaths = [];
        try {
            return DB::transaction(function () use ($request, $propertyRequest, &$storedPaths, $isSaveDraft) {
                $propertyRequest = PropertyRequest::whereKey($propertyRequest->id)->lockForUpdate()->firstOrFail();
                $this->ensureInHouse($propertyRequest);

                // For save_draft, attachments and remarks are optional; for complete, validate normally
                $hasRetainedFiles = $propertyRequest->inHouseInspectionFiles()->exists();
                if ($isSaveDraft) {
                    $validated = $request->validate([
                        'inspection_files' => [
                            'nullable',
                            'array',
                            'max:5',
                            function ($attribute, $value, $fail) {
                                if (is_array($value)) {
                                    $totalBytes = array_reduce($value, fn ($sum, $file) => $sum + ($file instanceof UploadedFile ? $file->getSize() : 0), 0);
                                    if ($totalBytes > 10 * 1024 * 1024) {
                                        $fail('The total size of uploaded Inspection files cannot exceed 10 MB.');
                                    }
                                }
                            },
                        ],
                        'inspection_files.*' => ['file', 'max:10240', 'mimes:jpg,jpeg,png,webp,pdf,doc,docx,xls,xlsx,csv'],
                        'remarks' => ['nullable', 'string', 'max:1000'],
                    ]);
                } else {
                    $validated = $this->validateAttachmentFiles($request, 'inspection_files', 'Inspection', $hasRetainedFiles);
                }

                if (! $isSaveDraft) {
                    if (! $propertyRequest->in_house_inspection_start_date) {
                        throw ValidationException::withMessages(['inspection_files' => 'Submit the Inspection schedule before completing the inspection.']);
                    }
                    if ($propertyRequest->in_house_inspection_completed_at) {
                        throw ValidationException::withMessages(['inspection_files' => 'Inspection has already been completed.']);
                    }
                }

                $attachmentIds = [];
                foreach (($validated['inspection_files'] ?? []) as $file) {
                    $path = $file->store('request-attachments/in_house_inspection');
                    if ($path === false) {
                        throw ValidationException::withMessages(['inspection_files' => 'The Inspection attachment could not be saved. Please try again.']);
                    }
                    $storedPaths[] = $path;
                    $attachmentIds[] = $propertyRequest->attachments()->create([
                        'category' => 'in_house_inspection',
                        'path' => $path,
                        'original_name' => $file->getClientOriginalName(),
                        'mime_type' => $file->getMimeType(),
                        'size' => $file->getSize(),
                        'uploaded_by_id' => $request->user()->id,
                        'uploaded_by_name' => $request->user()->name,
                        'uploaded_by_role' => $request->user()->role,
                    ])->id;
                }

                if ($isSaveDraft) {
                    // Save remarks and attachments only — do NOT set completed_at
                    $updates = ['has_been_interacted' => true];
                    if ($request->has('remarks')) {
                        $updates['in_house_inspection_remarks'] = $validated['remarks'] ?? null;
                        $updates['previous_inspection_remarks'] = $validated['remarks'] ?? null;
                    }
                    $updates['previous_inspection_type'] = 'in_house';
                    $propertyRequest->update($updates);

                    AuditLog::record(
                        'in_house_inspection_draft_saved',
                        "{$propertyRequest->reference_no} In house Inspection remarks/attachments saved by {$request->user()->role_label} {$request->user()->name}.",
                        $propertyRequest,
                        ['attachment_ids' => $attachmentIds, 'remarks' => $validated['remarks'] ?? null, 'actor' => $this->actorSnapshot('in_house_inspection', $request->user())]
                    );

                    if ($request->expectsJson()) {
                        $uploadedFiles = $propertyRequest->attachments()
                            ->whereIn('id', $attachmentIds)
                            ->get()
                            ->map(fn ($f) => [
                                'id' => $f->id,
                                'original_name' => $f->original_name,
                                'size' => number_format($f->size / 1024, 1).' KB',
                                'url' => route('attachments.show', $f),
                            ]);

                        return response()->json([
                            'success' => true,
                            'message' => 'Inspection remarks and attachments saved.',
                            'retained_files_count' => $propertyRequest->inHouseInspectionFiles()->count(),
                            'uploaded_files' => $uploadedFiles,
                        ]);
                    }

                    return $this->redirect($propertyRequest, 'Inspection remarks and attachments saved.', 'step-inspection');
                }

                $completedAt = now();
                if ($request->filled('device_timestamp')) {
                    try {
                        $completedAt = \Illuminate\Support\Carbon::parse($request->input('device_timestamp'));
                    } catch (\Throwable) {
                        $completedAt = now();
                    }
                } elseif ($request->filled('device_date') && $request->filled('device_time')) {
                    try {
                        $completedAt = \Illuminate\Support\Carbon::parse($request->input('device_date').' '.$request->input('device_time'));
                    } catch (\Throwable) {
                        $completedAt = now();
                    }
                } elseif ($request->filled('device_date')) {
                    try {
                        $completedAt = \Illuminate\Support\Carbon::parse($request->input('device_date'));
                    } catch (\Throwable) {
                        $completedAt = now();
                    }
                }

                $propertyRequest->update([
                    'has_been_interacted' => true,
                    'in_house_inspection_completed_at' => $completedAt,
                    'in_house_inspection_end_date' => $completedAt->toDateString(),
                    'in_house_inspection_remarks' => $validated['remarks'] ?? null,
                    ...$this->actorSnapshot('in_house_inspection', $request->user()),
                    'status' => 'on_going',
                ]);

                AuditLog::record(
                    'in_house_inspection_completed',
                    "{$propertyRequest->reference_no} In house Inspection was completed by {$request->user()->role_label} {$request->user()->name}.",
                    $propertyRequest,
                    ['attachment_ids' => $attachmentIds, 'remarks' => $validated['remarks'] ?? null, 'actor' => $this->actorSnapshot('in_house_inspection', $request->user())]
                );

                return $this->redirect($propertyRequest, 'Inspection marked as Completed. Work Order is now unlocked.', 'step-inspection');
            });
        } catch (Throwable $exception) {
            if ($storedPaths !== []) {
                Storage::delete($storedPaths);
            }
            throw $exception;
        }
    }

    public function completeWorkOrder(Request $request, PropertyRequest $propertyRequest)
    {
        $this->ensurePmUser($request, $propertyRequest);

        $storedPaths = [];
        try {
            return DB::transaction(function () use ($request, $propertyRequest, &$storedPaths) {
                $propertyRequest = PropertyRequest::whereKey($propertyRequest->id)->lockForUpdate()->firstOrFail();
                $this->ensureInHouse($propertyRequest);
                $validated = $this->validateAttachmentFiles($request, 'work_order_files', 'Work Order', $propertyRequest->inHouseWorkOrderFiles()->exists());
                if (! $propertyRequest->in_house_inspection_completed_at) {
                    throw ValidationException::withMessages(['work_order_files' => 'Complete the Inspection Request before completing the Work Order.']);
                }
                if (! $propertyRequest->in_house_work_order_start_date) {
                    throw ValidationException::withMessages(['work_order_files' => 'Submit the Work Order schedule before completing the Work Order.']);
                }
                if ($propertyRequest->in_house_work_order_completed_at) {
                    throw ValidationException::withMessages(['work_order_files' => 'Work Order has already been completed.']);
                }

                $attachmentIds = [];
                foreach (($validated['work_order_files'] ?? []) as $file) {
                    $path = $file->store('request-attachments/in_house_work_order');
                    if ($path === false) {
                        throw ValidationException::withMessages(['work_order_files' => 'The Work Order attachment could not be saved. Please try again.']);
                    }
                    $storedPaths[] = $path;
                    $attachmentIds[] = $propertyRequest->attachments()->create([
                        'category' => 'in_house_work_order',
                        'path' => $path,
                        'original_name' => $file->getClientOriginalName(),
                        'mime_type' => $file->getMimeType(),
                        'size' => $file->getSize(),
                        'uploaded_by_id' => $request->user()->id,
                        'uploaded_by_name' => $request->user()->name,
                        'uploaded_by_role' => $request->user()->role,
                    ])->id;
                }

                $completedAt = now();
                if ($request->filled('device_timestamp')) {
                    try {
                        $completedAt = \Illuminate\Support\Carbon::parse($request->input('device_timestamp'));
                    } catch (\Throwable) {
                        $completedAt = now();
                    }
                } elseif ($request->filled('device_date') && $request->filled('device_time')) {
                    try {
                        $completedAt = \Illuminate\Support\Carbon::parse($request->input('device_date').' '.$request->input('device_time'));
                    } catch (\Throwable) {
                        $completedAt = now();
                    }
                } elseif ($request->filled('device_date')) {
                    try {
                        $completedAt = \Illuminate\Support\Carbon::parse($request->input('device_date'));
                    } catch (\Throwable) {
                        $completedAt = now();
                    }
                }

                $propertyRequest->update([
                    'in_house_work_order_completed_at' => $completedAt,
                    'in_house_work_order_end_date' => $completedAt->toDateString(),
                    'in_house_work_order_at' => $completedAt,
                    'in_house_work_order_remarks' => $validated['remarks'] ?? null,
                    'in_house_work_order' => $propertyRequest->in_house_work_order ?: ($validated['remarks'] ?? 'In-house work order completed.'),
                    ...$this->actorSnapshot('in_house_work_order', $request->user()),
                    'status' => 'on_going',
                ]);

                AuditLog::record(
                    'in_house_work_order_completed',
                    "{$propertyRequest->reference_no} In house Work Order was completed by {$request->user()->role_label} {$request->user()->name}.",
                    $propertyRequest,
                    ['attachment_ids' => $attachmentIds, 'remarks' => $validated['remarks'] ?? null, 'actor' => $this->actorSnapshot('in_house_work_order', $request->user())]
                );

                return $this->redirect($propertyRequest, 'Work Order marked as Completed. Service Report stage is now unlocked.', 'step-work-order');
            });
        } catch (Throwable $exception) {
            if ($storedPaths !== []) {
                Storage::delete($storedPaths);
            }
            throw $exception;
        }
    }

    public function workCompleted(Request $request, PropertyRequest $propertyRequest)
    {
        return $this->completeWorkOrder($request, $propertyRequest);
    }

    public function scheduleReport(Request $request, PropertyRequest $propertyRequest)
    {
        $viewer = $request->user();
        $dealerCanView = $viewer->isDealer() && (
            ($viewer->dealer_id && $propertyRequest->dealer_id === $viewer->dealer_id)
            || $propertyRequest->submitted_by === $viewer->id
        );
        abort_unless($viewer->role === 'pm_manager' || $dealerCanView, 403);
        abort_unless($propertyRequest->isInHouse(), 404);

        $stage = $request->query('stage');

        return view('requests.in-house-schedule-report', compact('propertyRequest', 'stage'));
    }

    public function undoInHouseStage(Request $request, PropertyRequest $propertyRequest, string $stage)
    {
        abort_unless(
            $request->user()->isAdmin() || $request->user()->role === 'pm_manager',
            403,
            'Only an Administrator or PM Manager may undo in-house workflow steps.'
        );

        if ($request->user()->isAdmin() || $request->filled('current_password')) {
            PmActionConfirmation::validate($request);
        }

        $stages = [
            'inspection-schedule' => [
                'label' => 'Inspection Schedule',
                'completed' => fn (PropertyRequest $item) => (bool) $item->in_house_inspection_start_date,
                'updates' => [
                    'in_house_inspection_start_date' => null,
                    'in_house_inspection_end_date' => null,
                    'in_house_inspection_completed_at' => null,
                    'in_house_inspection_equipment' => null,
                    'in_house_work_order_completed_at' => null,
                    'in_house_work_order_at' => null,
                    'in_house_work_order_start_date' => null,
                    'in_house_work_order_end_date' => null,
                    'in_house_work_order_equipment' => null,
                    'in_house_completion_start_date' => null,
                    'in_house_completion_end_date' => null,
                    'in_house_completed_at' => null,
                    'completed_at' => null,
                    'status' => 'on_going',
                ],
            ],
            'inspection' => [
                'label' => 'Inspection',
                'completed' => fn (PropertyRequest $item) => (bool) $item->in_house_inspection_completed_at,
                'updates' => [
                    'in_house_inspection_completed_at' => null,
                    'in_house_work_order_completed_at' => null,
                    'in_house_work_order_at' => null,
                    'in_house_work_order_start_date' => null,
                    'in_house_work_order_end_date' => null,
                    'in_house_work_order_equipment' => null,
                    'in_house_completion_start_date' => null,
                    'in_house_completion_end_date' => null,
                    'in_house_completed_at' => null,
                    'completed_at' => null,
                    'status' => 'on_going',
                ],
            ],
            'work-order-schedule' => [
                'label' => 'Work Order Schedule',
                'completed' => fn (PropertyRequest $item) => (bool) $item->in_house_work_order_start_date,
                'updates' => [
                    'in_house_work_order_start_date' => null,
                    'in_house_work_order_end_date' => null,
                    'in_house_work_order_completed_at' => null,
                    'in_house_work_order_at' => null,
                    'in_house_work_order_equipment' => null,
                    'in_house_completion_start_date' => null,
                    'in_house_completion_end_date' => null,
                    'in_house_completed_at' => null,
                    'completed_at' => null,
                    'status' => 'on_going',
                ],
            ],
            'work-order' => [
                'label' => 'Work Order',
                'completed' => fn (PropertyRequest $item) => (bool) ($item->in_house_work_order_completed_at || $item->in_house_work_order_at),
                'updates' => [
                    'in_house_work_order_completed_at' => null,
                    'in_house_work_order_at' => null,
                    'in_house_work_order_start_date' => null,
                    'in_house_work_order_end_date' => null,
                    'in_house_work_order_equipment' => null,
                    'in_house_completion_start_date' => null,
                    'in_house_completion_end_date' => null,
                    'in_house_completed_at' => null,
                    'completed_at' => null,
                    'status' => 'on_going',
                ],
            ],
            'service-report' => [
                'label' => 'Service Report',
                'completed' => fn (PropertyRequest $item) => (bool) ($item->in_house_completed_at || $item->completed_at),
                'updates' => [
                    'in_house_completed_at' => null,
                    'completed_at' => null,
                    'status' => 'on_going',
                ],
            ],
            'completion' => [
                'label' => 'Service Report',
                'completed' => fn (PropertyRequest $item) => (bool) ($item->in_house_completed_at || $item->completed_at),
                'updates' => [
                    'in_house_completed_at' => null,
                    'completed_at' => null,
                    'status' => 'on_going',
                ],
            ],
        ];
        abort_unless(isset($stages[$stage]), 404);

        return DB::transaction(function () use ($request, $propertyRequest, $stage, $stages) {
            $propertyRequest = PropertyRequest::whereKey($propertyRequest->id)->lockForUpdate()->firstOrFail();
            $this->ensureInHouse($propertyRequest);
            $selected = $stages[$stage];
            if (! $selected['completed']($propertyRequest)) {
                throw ValidationException::withMessages(['workflow' => "The {$selected['label']} step is not complete and cannot be undone."]);
            }

            $before = $propertyRequest->only(array_keys($selected['updates']));
            $updatesToApply = $selected['updates'];
            $updatesToApply['has_been_interacted'] = true;
            if (in_array($stage, ['inspection', 'inspection-schedule'], true)) {
                $updatesToApply['previous_inspection_type'] = 'in_house';
                if ($propertyRequest->in_house_inspection_start_date) {
                    $updatesToApply['previous_inspection_start_date'] = $propertyRequest->in_house_inspection_start_date;
                }
                if ($propertyRequest->in_house_inspection_end_date) {
                    $updatesToApply['previous_inspection_end_date'] = $propertyRequest->in_house_inspection_end_date;
                }
                if ($propertyRequest->in_house_personnel) {
                    $updatesToApply['previous_inspection_personnel'] = $propertyRequest->in_house_personnel;
                }
                if ($propertyRequest->in_house_inspection_equipment) {
                    $updatesToApply['previous_inspection_equipment'] = $propertyRequest->in_house_inspection_equipment;
                }
                if ($propertyRequest->in_house_inspection_completed_at) {
                    $updatesToApply['previous_inspection_completed_at'] = $propertyRequest->in_house_inspection_completed_at;
                }
                if ($propertyRequest->in_house_inspection_remarks) {
                    $updatesToApply['previous_inspection_remarks'] = $propertyRequest->in_house_inspection_remarks;
                }
            }
            $propertyRequest->update($updatesToApply);
            $actorRoleLabel = $request->user()->role_label;
            AuditLog::record(
                'in_house_workflow_step_undone',
                "{$propertyRequest->reference_no} in-house {$selected['label']} was undone by {$actorRoleLabel} {$request->user()->name}.",
                $propertyRequest,
                ['stage' => $stage, 'previous_state' => $before, 'files_and_details_retained' => true]
            );

            $fragment = match ($stage) {
                'inspection', 'inspection-schedule' => 'step-inspection',
                'work-order', 'work-order-schedule' => 'step-work-order',
                default => 'step-completion',
            };

            return $this->redirect($propertyRequest, "{$selected['label']} was undone. Saved files and entered details were retained.", $fragment);
        });
    }

    public function serviceReport(Request $request, PropertyRequest $propertyRequest)
    {
        $this->ensurePmUser($request, $propertyRequest);
        $storedPaths = [];
        try {
            return DB::transaction(function () use ($request, $propertyRequest, &$storedPaths) {
                $propertyRequest = PropertyRequest::whereKey($propertyRequest->id)->lockForUpdate()->firstOrFail();
                $this->ensureInHouse($propertyRequest);
                $validated = $this->validateAttachmentFiles($request, 'completion_files', 'Service Report', $propertyRequest->inHouseCompletionFiles()->exists());
                if (! $propertyRequest->in_house_work_order_completed_at && ! $propertyRequest->in_house_work_order_at) {
                    throw ValidationException::withMessages(['completion_files' => 'Complete the Work Order before uploading the Service Report.']);
                }
                if ($propertyRequest->in_house_completed_at || $propertyRequest->completed_at) {
                    throw ValidationException::withMessages(['completion_files' => 'This In house request has already been completed.']);
                }

                $attachmentIds = [];
                foreach (($validated['completion_files'] ?? []) as $file) {
                    $path = $file->store('request-attachments/in_house_completion');
                    if ($path === false) {
                        throw ValidationException::withMessages(['completion_files' => 'The Service Report could not be saved. Please try again.']);
                    }
                    $storedPaths[] = $path;
                    $attachmentIds[] = $propertyRequest->attachments()->create([
                        'category' => 'in_house_completion',
                        'path' => $path,
                        'original_name' => $file->getClientOriginalName(),
                        'mime_type' => $file->getMimeType(),
                        'size' => $file->getSize(),
                        'uploaded_by_id' => $request->user()->id,
                        'uploaded_by_name' => $request->user()->name,
                        'uploaded_by_role' => $request->user()->role,
                    ])->id;
                }
                $completedAt = now();
                $propertyRequest->update([
                    'in_house_completed_at' => $completedAt,
                    ...$this->actorSnapshot('in_house_completion', $request->user()),
                    'status' => 'completed',
                    'completed_at' => $completedAt,
                ]);
                AuditLog::record(
                    'in_house_request_completed',
                    "{$propertyRequest->reference_no} In house Service Report was uploaded and the request completed by {$request->user()->role_label} {$request->user()->name}.",
                    $propertyRequest,
                    ['attachment_ids' => $attachmentIds, 'actor' => $this->actorSnapshot('in_house_completion', $request->user())]
                );

                return $this->redirect($propertyRequest, 'Service Report uploaded. In house request marked as Completed.', 'step-completion');
            });
        } catch (Throwable $exception) {
            if ($storedPaths !== []) {
                Storage::delete($storedPaths);
            }
            throw $exception;
        }
    }

    public function completion(Request $request, PropertyRequest $propertyRequest)
    {
        return $this->serviceReport($request, $propertyRequest);
    }

    private function ensurePmUser(Request $request, ?PropertyRequest $propertyRequest = null): void
    {
        abort_unless($request->user()->isManager(), 403, 'Only PM Manager and PM Admin may manage request assignments and the In house workflow.');
        if ($propertyRequest) {
            $user = $request->user();
            if ($user && $user->isVisminManager() && ! $propertyRequest->isVismin()) {
                abort(403, 'This request is outside your managed area.');
            }
            if ($user && $user->isNcrManager() && ! $propertyRequest->isNcrManagerArea()) {
                abort(403, 'This request is outside your managed area.');
            }
            if ($user && $user->isLuzonManager() && ($propertyRequest->isVismin() || $propertyRequest->isNcr())) {
                abort(403, 'This request is outside your managed area.');
            }
        }
    }

    private function ensureStrictPmManager(Request $request, ?PropertyRequest $propertyRequest = null): void
    {
        abort_unless($request->user()->role === 'pm_manager', 403, 'Only the PM Manager may manage in-house schedules and workflow undo actions.');
        if ($propertyRequest) {
            $user = $request->user();
            if ($user && $user->isVisminManager() && ! $propertyRequest->isVismin()) {
                abort(403, 'This request is outside your managed area.');
            }
            if ($user && $user->isNcrManager() && ! $propertyRequest->isNcrManagerArea()) {
                abort(403, 'This request is outside your managed area.');
            }
            if ($user && $user->isLuzonManager() && ($propertyRequest->isVismin() || $propertyRequest->isNcr())) {
                abort(403, 'This request is outside your managed area.');
            }
        }
    }

    private function normalizePersonnelInput(Request $request): void
    {
        if (is_string($request->input('in_house_personnel'))) {
            $request->merge(['in_house_personnel' => [$request->input('in_house_personnel')]]);
        }
    }

    /** @param array<int, string> $personnel */
    private function personnelString(array $personnel): string
    {
        $names = collect($personnel)
            ->map(fn ($name) => trim((string) $name))
            ->filter()
            ->unique(fn ($name) => mb_strtolower($name))
            ->take(5)
            ->values();

        if ($names->isEmpty()) {
            throw ValidationException::withMessages(['in_house_personnel' => 'Enter the in-house personnel or team that will receive this schedule.']);
        }

        $serialized = $names->implode(' | ');
        if (mb_strlen($serialized) > 255) {
            throw ValidationException::withMessages(['in_house_personnel' => 'The combined personnel names may not exceed 255 characters.']);
        }

        return $serialized;
    }

    private function normalizeEquipmentInput(Request $request): void
    {
        if (is_string($request->input('in_house_equipment'))) {
            $request->merge(['in_house_equipment' => [$request->input('in_house_equipment')]]);
        }
    }

    /** @param array<int, mixed>|null $equipment */
    private function equipmentString(?array $equipment): ?string
    {
        if (! $equipment) {
            return null;
        }

        $items = collect($equipment)
            ->map(fn ($item) => trim((string) $item))
            ->filter(fn ($item) => $item !== '')
            ->unique(fn ($item) => mb_strtolower($item))
            ->take(10)
            ->values();

        if ($items->isEmpty()) {
            return null;
        }

        $serialized = $items->implode(' | ');
        if (mb_strlen($serialized) > 1000) {
            throw ValidationException::withMessages(['in_house_equipment' => 'The combined equipment list may not exceed 1000 characters.']);
        }

        return $serialized;
    }

    private function ensureInHouse(PropertyRequest $propertyRequest): void
    {
        $this->ensureInHouseAssigned($propertyRequest);
        if (! $propertyRequest->hasProceeded()) {
            throw ValidationException::withMessages(['assignment' => 'Select Proceed before accessing the in-house workflow.']);
        }
    }

    private function ensureInHouseAssigned(PropertyRequest $propertyRequest): void
    {
        if (! $propertyRequest->isInHouse() || $propertyRequest->isAwaitingPmReview()) {
            throw ValidationException::withMessages(['assignment_type' => 'This request is assigned to Dial-A. Refresh the page before continuing.']);
        }
    }

    private function actorSnapshot(string $prefix, User $actor): array
    {
        return [
            $prefix.'_by_id' => $actor->id,
            $prefix.'_by_name' => $actor->name,
            $prefix.'_by_role' => $actor->role,
        ];
    }

    private function dialAState(PropertyRequest $propertyRequest): array
    {
        if ($propertyRequest->dial_a_completed_at) {
            return ['status' => 'completed', 'completed_at' => $propertyRequest->dial_a_completed_at];
        }

        $hasProgress = $propertyRequest->inspection_completed_at || $propertyRequest->work_order_completed_at
            || $propertyRequest->service_report_completed_at || $propertyRequest->inspection_date
            || $propertyRequest->work_order_start_date || $propertyRequest->service_report_date;
        $savedStatus = $propertyRequest->dial_a_status;
        $status = in_array($savedStatus, ['on_going', 'in_progress', 'awaiting_dealer'], true)
            ? $savedStatus : ($hasProgress ? 'on_going' : 'pending');

        return ['status' => $status, 'completed_at' => null];
    }

    private function validateAttachmentFiles(Request $request, string $fieldKey, string $label, bool $hasRetainedFiles = false): array
    {
        return $request->validate([
            $fieldKey => [
                $hasRetainedFiles ? 'nullable' : 'required',
                'array',
                'min:1',
                'max:5',
                function ($attribute, $value, $fail) use ($label) {
                    if (is_array($value)) {
                        $totalBytes = array_reduce($value, fn ($sum, $file) => $sum + ($file instanceof UploadedFile ? $file->getSize() : 0), 0);
                        if ($totalBytes > 10 * 1024 * 1024) {
                            $fail("The total size of uploaded {$label} files cannot exceed 10 MB.");
                        }
                    }
                },
            ],
            $fieldKey.'.*' => [
                'required', 'file', 'max:10240',
                'extensions:jpeg,jpg,png,webp,pdf,doc,docx,xls,xlsx,csv',
                function ($attribute, $file, $fail) use ($label) {
                    if (! $file instanceof UploadedFile || ! $file->isValid()) {
                        return;
                    }
                    $allowedMimes = [
                        'jpeg' => ['image/jpeg'], 'jpg' => ['image/jpeg'],
                        'png' => ['image/png'], 'webp' => ['image/webp'], 'pdf' => ['application/pdf'],
                        'doc' => ['application/msword', 'application/vnd.ms-office', 'application/x-ole-storage'],
                        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
                        'xls' => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/x-ole-storage'],
                        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
                        'csv' => ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel'],
                    ];
                    $extension = strtolower($file->getClientOriginalExtension());
                    if (! in_array($file->getMimeType(), $allowedMimes[$extension] ?? [], true)) {
                        $fail("The {$label} file contents must match its image, PDF, Word, or Excel file extension.");
                    }
                },
            ],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ], [
            $fieldKey.'.required' => "Upload at least one {$label} file.",
            $fieldKey.'.*.max' => "Each {$label} attachment may not exceed 10 MB.",
        ]);
    }

    private function redirect(PropertyRequest $propertyRequest, string $message, string $fragment = 'request-assignment')
    {
        session()->flash('status', $message);

        $params = ['propertyRequest' => $propertyRequest];
        if ($fragment !== 'request-assignment') {
            $params['highlight_stage'] = $fragment;
        }

        $url = route('requests.show', $params).'#'.$fragment;

        if (request()->expectsJson()) {
            return response()->json(['success' => true, 'message' => $message, 'redirect' => $url]);
        }

        return redirect()->to($url)->with('status', $message);
    }
}
