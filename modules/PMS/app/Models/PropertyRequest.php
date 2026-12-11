<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;

class PropertyRequest extends Model
{
    use HasFactory;

    public const VISMIN_AREAS = ['Visayas', 'Mindanao', 'VISMIN'];

    public const NCR_AREAS = ['Metro Manila', 'NCR'];

    /**
     * Areas handled by the Property Management account assigned to NCR.
     * VisMin remains a separate management region.
     */
    public const NCR_MANAGER_AREAS = ['Metro Manila', 'NCR', 'North Luzon', 'South Luzon'];

    protected $fillable = [
        'reference_no', 'dealer_id', 'dealer_name', 'submitted_by', 'assigned_support_id', 'assigned_manager_id',
        'submitter_name', 'designation', 'branch', 'area', 'request_type',
        'priority', 'priority_remarks', 'description', 'request_date', 'due_date', 'approved_date', 'inspection_date', 'inspection_end_date',
        'inspection_start_time', 'inspection_end_time',
        'representative_1', 'representative_2', 'representative_3', 'inspection_completed_at', 'inspection_remarks',
        'work_order_start_date', 'work_order_end_date', 'work_order_start_time', 'work_order_end_time', 'work_order_representatives', 'work_order_completed_at', 'work_order_remarks',
        'service_report_date', 'service_report_completed_at', 'service_report_remarks', 'completion_notified_at', 'status', 'completed_at',
        'assignment_type', 'assignment_type_other', 'assignment_by_id', 'assignment_by_name', 'assignment_by_role', 'assigned_at',
        'in_house_inspection_by_id', 'in_house_inspection_by_name', 'in_house_inspection_by_role', 'in_house_requested_at',
        'in_house_personnel', 'in_house_inspection_start_date', 'in_house_inspection_end_date', 'in_house_inspection_completed_at', 'in_house_inspection_remarks', 'in_house_inspection_equipment',
        'in_house_work_order', 'in_house_work_order_by_id', 'in_house_work_order_by_name', 'in_house_work_order_by_role', 'in_house_work_order_at',
        'in_house_work_order_start_date', 'in_house_work_order_end_date', 'in_house_work_order_completed_at', 'in_house_work_order_remarks', 'in_house_work_order_equipment',
        'in_house_completion_by_id', 'in_house_completion_by_name', 'in_house_completion_by_role', 'in_house_completed_at',
        'in_house_completion_start_date', 'in_house_completion_end_date',
        'dial_a_status', 'dial_a_completed_at',
        'pm_reviewed_at', 'pm_reviewed_by_id', 'pm_reviewed_by_name', 'pm_reviewed_by_role',
        'assignment_phase', 'assignment_proceeded_at',
        'has_been_interacted', 'previous_assignment_type', 'previous_priority_remarks', 'previous_inspection_remarks',
        'previous_inspection_type', 'previous_inspection_start_date', 'previous_inspection_end_date',
        'previous_inspection_start_time', 'previous_inspection_end_time', 'previous_inspection_personnel',
        'previous_inspection_completed_at', 'previous_inspection_equipment',
    ];

    protected $attributes = ['assignment_type' => 'dial_a', 'assignment_phase' => 'proceeded'];

    public function isAwaitingPmReview(): bool
    {
        return $this->assignment_type === 'pending_review' || $this->assignment_phase === 'unassigned';
    }

    public function hasProceeded(): bool
    {
        return ! $this->isAwaitingPmReview() && $this->assignment_phase === 'proceeded';
    }

    public function isAssignmentStaged(): bool
    {
        return $this->assignment_phase === 'assigned';
    }

    public function getPriorityLabelAttribute(): string
    {
        return ucfirst($this->priority);
    }

    public function getPmReviewerLabelAttribute(): ?string
    {
        return $this->actorLabel('pm_reviewed');
    }

    public function isInHouse(): bool
    {
        return in_array($this->assignment_type, ['in_house', 'others'], true);
    }

    public function isOthers(): bool
    {
        return $this->assignment_type === 'others';
    }

    public function getAssignmentLabelAttribute(): string
    {
        if ($this->assignment_type === 'others') {
            return $this->assignment_type_other ? "Others ({$this->assignment_type_other})" : 'Others';
        }
        if ($this->assignment_type === 'in_house') {
            return 'In house';
        }
        if ($this->assignment_type === 'dial_a') {
            return 'Dial-A';
        }
        if ($this->assignment_type === 'pending_review') {
            return 'Awaiting PM Review';
        }

        return $this->assignment_type ? ucwords(str_replace('_', ' ', $this->assignment_type)) : 'Unassigned';
    }

    public function getWorkflowTermAttribute(): string
    {
        if ($this->isOthers()) {
            return filled($this->assignment_type_other) ? trim($this->assignment_type_other) : 'Others';
        }

        return 'In-house';
    }

    public function getWorkflowScheduleTitleAttribute(): string
    {
        if ($this->isOthers()) {
            return (filled($this->assignment_type_other) ? trim($this->assignment_type_other) : 'Others') . ' Schedule';
        }

        return 'In-house schedule';
    }

    public function getScheduleKickerAttribute(): string
    {
        $personnel = implode(', ', $this->in_house_personnel_list);
        if ($this->isOthers()) {
            $base = (filled($this->assignment_type_other) ? trim($this->assignment_type_other) : 'Others') . ' Schedule';
            return $personnel !== '' ? "{$base} ({$personnel})" : $base;
        }

        $base = 'In-house schedule';
        return $personnel !== '' ? "{$base} ({$personnel})" : $base;
    }

    public function hasActiveWorkflowSteps(): bool
    {
        return $this->nextWorkflowStepToUndoForAssignment() !== null;
    }

    public function canUndoAssignment(): bool
    {
        return ! $this->hasActiveWorkflowSteps();
    }

    public function nextWorkflowStepToUndoForAssignment(): ?string
    {
        if ($this->isInHouse()) {
            if ($this->in_house_completed_at || $this->completed_at) {
                return 'Service Report';
            }
            if ($this->in_house_work_order_completed_at || $this->in_house_work_order_at) {
                return 'Work Order';
            }
            if ($this->in_house_work_order_start_date) {
                return 'Work Order Schedule';
            }
            if ($this->in_house_inspection_completed_at) {
                return 'Inspection';
            }
            if ($this->in_house_inspection_start_date) {
                return 'Inspection Schedule';
            }

            return null;
        }

        if ($this->completed_at || $this->status === 'completed') {
            return 'Request Completion';
        }
        if ($this->service_report_completed_at) {
            return 'Service Report';
        }
        if ($this->work_order_completed_at) {
            return 'Work Order';
        }
        if ($this->work_order_start_date) {
            return 'Work Order Schedule';
        }
        if ($this->inspection_completed_at) {
            return 'Inspection';
        }
        if ($this->inspection_date) {
            return 'Inspection Schedule';
        }

        return null;
    }

    public function getAssignmentByLabelAttribute(): ?string
    {
        return $this->actorLabel('assignment');
    }

    public function getInHouseInspectionByLabelAttribute(): ?string
    {
        return $this->actorLabel('in_house_inspection');
    }

    public function getInHouseWorkOrderByLabelAttribute(): ?string
    {
        return $this->actorLabel('in_house_work_order');
    }

    public function getInHouseCompletionByLabelAttribute(): ?string
    {
        return $this->actorLabel('in_house_completion');
    }

    /** @return array<int, string> */
    public function getInHousePersonnelListAttribute(): array
    {
        return collect(preg_split('/\s*\|\s*/', (string) $this->in_house_personnel))
            ->map(fn ($name) => trim((string) $name))
            ->filter()
            ->unique(fn ($name) => mb_strtolower($name))
            ->values()
            ->all();
    }

    /** @return array<int, string> */
    public function getInHouseInspectionEquipmentListAttribute(): array
    {
        return collect(preg_split('/\s*\|\s*/', (string) $this->in_house_inspection_equipment))
            ->map(fn ($item) => trim((string) $item))
            ->filter(fn ($item) => $item !== '')
            ->unique(fn ($item) => mb_strtolower($item))
            ->values()
            ->all();
    }

    /** @return array<int, string> */
    public function getInHouseWorkOrderEquipmentListAttribute(): array
    {
        return collect(preg_split('/\s*\|\s*/', (string) $this->in_house_work_order_equipment))
            ->map(fn ($item) => trim((string) $item))
            ->filter(fn ($item) => $item !== '')
            ->unique(fn ($item) => mb_strtolower($item))
            ->values()
            ->all();
    }

    /** @return array<int, string> */
    public function getWorkOrderEffectiveEquipmentListAttribute(): array
    {
        if ($this->in_house_work_order_start_date || $this->in_house_work_order_equipment !== null) {
            return $this->in_house_work_order_equipment_list;
        }

        return $this->in_house_inspection_equipment_list;
    }

    private function actorLabel(string $prefix): ?string
    {
        $role = $this->getAttribute($prefix.'_by_role');
        $name = $this->getAttribute($prefix.'_by_name');

        return $role ? (User::ROLES[$role] ?? $role).($name ? ' — '.$name : '') : null;
    }

    public function getDisplayDealerNameAttribute(): string
    {
        return $this->dealer_name ?: ($this->dealer?->brand ?: ($this->dealer?->name ?: 'Dealer'));
    }

    public function getDisplayBranchAttribute(): string
    {
        return $this->branch ?: ($this->dealer?->city ?: ($this->dealer?->name ?: ''));
    }

    public function getInspectionStartTimeLabelAttribute(): ?string
    {
        return $this->inspection_start_time
            ? Carbon::parse($this->inspection_start_time)->format('h:i A')
            : null;
    }

    public function getInspectionEndTimeLabelAttribute(): ?string
    {
        return $this->inspection_end_time
            ? Carbon::parse($this->inspection_end_time)->format('h:i A')
            : null;
    }

    public function getWorkOrderStartTimeLabelAttribute(): ?string
    {
        return $this->work_order_start_time
            ? Carbon::parse($this->work_order_start_time)->format('h:i A')
            : null;
    }

    public function getWorkOrderEndTimeLabelAttribute(): ?string
    {
        return $this->work_order_end_time
            ? Carbon::parse($this->work_order_end_time)->format('h:i A')
            : null;
    }

    protected function casts(): array
    {
        return [
            'request_date' => 'date',
            'due_date' => 'date',
            'approved_date' => 'date',
            'inspection_date' => 'date',
            'inspection_end_date' => 'date',
            'inspection_completed_at' => 'datetime',
            'work_order_start_date' => 'date',
            'work_order_end_date' => 'date',
            'work_order_representatives' => 'array',
            'work_order_completed_at' => 'datetime',
            'service_report_completed_at' => 'datetime',
            'service_report_date' => 'date',
            'completion_notified_at' => 'datetime',
            'completed_at' => 'datetime',
            'assigned_at' => 'datetime',
            'in_house_requested_at' => 'datetime',
            'in_house_inspection_start_date' => 'date',
            'in_house_inspection_end_date' => 'date',
            'in_house_inspection_completed_at' => 'datetime',
            'in_house_work_order_at' => 'datetime',
            'in_house_work_order_start_date' => 'date',
            'in_house_work_order_end_date' => 'date',
            'in_house_work_order_completed_at' => 'datetime',
            'in_house_completed_at' => 'datetime',
            'in_house_completion_start_date' => 'date',
            'in_house_completion_end_date' => 'date',
            'dial_a_completed_at' => 'datetime',
            'pm_reviewed_at' => 'datetime',
            'assignment_proceeded_at' => 'datetime',
            'has_been_interacted' => 'boolean',
            'previous_inspection_start_date' => 'date',
            'previous_inspection_end_date' => 'date',
            'previous_inspection_completed_at' => 'datetime',
        ];
    }

    public function dealer()
    {
        return $this->belongsTo(Dealer::class);
    }

    public function submitter()
    {
        return $this->belongsTo(User::class, 'submitted_by')->withTrashed();
    }

    public function assignedSupport()
    {
        return $this->belongsTo(User::class, 'assigned_support_id')->withTrashed();
    }

    public function assignedManager()
    {
        return $this->belongsTo(User::class, 'assigned_manager_id')->withTrashed();
    }

    public function attachments()
    {
        return $this->hasMany(RequestAttachment::class);
    }

    public function requestFiles()
    {
        return $this->hasMany(RequestAttachment::class)->where('category', 'request');
    }

    public function inspectionFiles()
    {
        return $this->hasMany(RequestAttachment::class)->where('category', 'inspection');
    }

    public function workOrderFiles()
    {
        return $this->hasMany(RequestAttachment::class)->where('category', 'work_order');
    }

    public function serviceReportFiles()
    {
        return $this->hasMany(RequestAttachment::class)->where('category', 'service_report');
    }

    public function inHouseCompletionFiles()
    {
        return $this->hasMany(RequestAttachment::class)->where('category', 'in_house_completion');
    }

    public function inHouseInspectionFiles()
    {
        return $this->hasMany(RequestAttachment::class)->where('category', 'in_house_inspection');
    }

    public function inHouseWorkOrderFiles()
    {
        return $this->hasMany(RequestAttachment::class)->where('category', 'in_house_work_order');
    }

    public function notifications()
    {
        return $this->hasMany(DatabaseNotification::class, 'property_request_id');
    }

    public function isAssignedTo(User $user): bool
    {
        // Dial-A is a shared team assignment. The recorded support contact does not restrict access.
        return $this->hasProceeded() && $this->assignment_type === 'dial_a' && $user->isDialA();
    }

    public function isVismin(): bool
    {
        return in_array($this->area, self::VISMIN_AREAS, true)
            || in_array($this->dealer?->area, self::VISMIN_AREAS, true);
    }

    public function isNcr(): bool
    {
        return in_array($this->area, self::NCR_AREAS, true)
            || in_array($this->dealer?->area, self::NCR_AREAS, true);
    }

    public function isNcrManagerArea(): bool
    {
        return in_array($this->area, self::NCR_MANAGER_AREAS, true)
            || in_array($this->dealer?->area, self::NCR_MANAGER_AREAS, true);
    }

    public function scopeForVismin(Builder $query): void
    {
        $query->where(function (Builder $sub) {
            $sub->whereIn('area', self::VISMIN_AREAS)
                ->orWhereHas('dealer', fn (Builder $d) => $d->whereIn('area', self::VISMIN_AREAS));
        });
    }

    public function scopeForNcr(Builder $query): void
    {
        $query->where(function (Builder $sub) {
            $sub->whereIn('area', self::NCR_MANAGER_AREAS)
                ->orWhereHas('dealer', fn (Builder $d) => $d->whereIn('area', self::NCR_MANAGER_AREAS));
        });
    }

    public function scopeForLuzon(Builder $query): void
    {
        $query->where(function (Builder $sub) {
            $sub->where(function (Builder $nested) {
                $nested->whereNotIn('area', [...self::VISMIN_AREAS, ...self::NCR_AREAS])->orWhereNull('area');
            })->whereDoesntHave('dealer', fn (Builder $d) => $d->whereIn('area', [...self::VISMIN_AREAS, ...self::NCR_AREAS]));
        });
    }

    public function scopeForDialA(Builder $query): void
    {
        $query->where('assignment_type', 'dial_a')->where('assignment_phase', 'proceeded');
    }

    public function getIsOverdueAttribute(): bool
    {
        return $this->status !== 'completed' && ! $this->completed_at && $this->ageing_due_date->isBefore(today());
    }

    public function getAgeingDueDateAttribute(): Carbon
    {
        return $this->request_date->copy()->addDays(4);
    }

    public function scopeOverdue(Builder $query): void
    {
        $query->where('status', '!=', 'completed')->whereNull('completed_at')
            ->whereDate('request_date', '<', today()->subDays(4));
    }

    public function scopeIncomplete(Builder $query): void
    {
        $query->where('status', '!=', 'completed')->whereNull('completed_at');
    }

    public function scopeForAckDialA(Builder $query): void
    {
        $query->incomplete()
            ->where('status', 'pending')
            ->where('assignment_type', 'dial_a')
            ->where('assignment_phase', '!=', 'unassigned')
            ->whereNull('inspection_date')
            ->whereNull('inspection_completed_at')
            ->whereNull('work_order_completed_at')
            ->whereNull('service_report_completed_at')
            ->whereDoesntHave('notifications', fn (Builder $notification) => $this->currentDialAAcknowledgement($notification));
    }

    private function currentDialAAcknowledgement(Builder $notification): void
    {
        $notification->whereIn('data->kind', ['new_request', 'assignment_changed', 'assignment_proceeded'])
            ->whereNull('data->superseded_assignment_at')
            ->whereNotNull('read_at')
            ->where(fn (Builder $current) => $current->whereNull('property_requests.assigned_at')
                ->orWhereColumn('notifications.created_at', '>=', 'property_requests.assigned_at'))
            ->whereHasMorph('notifiable', [User::class], fn (Builder $user) => $user
                ->whereIn('role', ['dial_a', 'pm_support', 'dial_lead']));
    }

    public function scopeForAckInHouse(Builder $query): void
    {
        // A current In-House or Others assignment needs acknowledgement until it is scheduled,
        // even when an earlier schedule or assignment was undone.
        $query->incomplete()
            ->whereIn('assignment_type', ['in_house', 'others'])
            ->where('assignment_phase', '!=', 'unassigned')
            ->whereNull('in_house_inspection_start_date')
            ->whereNull('in_house_inspection_completed_at');
    }

    public function scopeForAckPmManager(Builder $query): void
    {
        $query->incomplete()
            ->where('status', 'pending')
            ->where('has_been_interacted', false)
            ->whereNull('pm_reviewed_at')
            ->where(fn (Builder $review) => $review->where('assignment_type', 'pending_review')
                ->orWhere('assignment_phase', 'unassigned'));
    }

    public function scopeNotAcknowledged(Builder $query): void
    {
        $query->where(fn (Builder $acknowledgement) => $acknowledgement
            ->where(fn (Builder $dialA) => $dialA->forAckDialA())
            ->orWhere(fn (Builder $inHouse) => $inHouse->forAckInHouse())
            ->orWhere(fn (Builder $pm) => $pm->forAckPmManager()));
    }

    public function scopePendingRequest(Builder $query): void
    {
        $query->incomplete()->where('assignment_type', '!=', 'pending_review')->where(function (Builder $pending) {
            $pending->where('status', '!=', 'pending')
                ->orWhereNotNull('inspection_completed_at')
                ->orWhereNotNull('work_order_completed_at')
                ->orWhereNotNull('service_report_completed_at')
                ->orWhereHas('notifications', fn (Builder $notification) => $this->currentDialAAcknowledgement($notification));
        });
    }

    public function scopeAtWorkflowStage(Builder $query, string $stage): void
    {
        $query->pendingRequest();
        $query->where(function (Builder $routes) use ($stage) {
            foreach ([false, true] as $inHouse) {
                $routes->orWhere(function (Builder $route) use ($stage, $inHouse) {
                    if ($inHouse) {
                        $route->whereIn('assignment_type', ['in_house', 'others']);
                    } else {
                        $route->where('assignment_type', 'dial_a');
                    }
                    $inspection = $inHouse ? 'in_house_inspection_completed_at' : 'inspection_completed_at';
                    $workOrder = $inHouse ? 'in_house_work_order_completed_at' : 'work_order_completed_at';
                    $report = $inHouse ? 'in_house_completed_at' : 'service_report_completed_at';
                    match ($stage) {
                        'inspection' => $route->whereNull($inspection)->whereNull($workOrder)->whereNull($report),
                        'work_order' => $route->whereNotNull($inspection)->whereNull($workOrder)->whereNull($report),
                        'service_report' => $route->whereNotNull($workOrder)->whereNull($report),
                        default => $route->whereRaw('1 = 0'),
                    };
                });
            }
        });
    }

    public function isAwaitingDialLeadCompletion(): bool
    {
        return $this->isAwaitingDialACompletion();
    }

    public function isAwaitingDialACompletion(): bool
    {
        if (! $this->hasProceeded() || $this->isInHouse()) {
            return false;
        }

        $hasServiceReport = ! empty($this->service_report_completed_at)
            || ($this->relationLoaded('serviceReportFiles') ? $this->serviceReportFiles->isNotEmpty() : $this->serviceReportFiles()->exists());

        return $hasServiceReport && empty($this->completed_at);
    }

    public function getStatusLabelAttribute(): string
    {
        if ($this->isAwaitingPmReview()) {
            return 'Awaiting PM Review';
        }
        if ($this->isAssignmentStaged()) {
            return 'Assigned — Awaiting Proceed';
        }
        if ($this->isAwaitingDialACompletion()) {
            return 'Awaiting Dial-A Confirmation';
        }

        return match ($this->status) {
            'on_going', 'in_progress' => 'On-going',
            'awaiting_dealer' => 'Awaiting Dealer',
            'completed' => 'Completed',
            default => 'Pending',
        };
    }

    public function getEffectiveInspectionCompletedAtAttribute(): ?Carbon
    {
        return $this->isInHouse()
            ? $this->in_house_inspection_completed_at
            : $this->inspection_completed_at;
    }

    public function getEffectiveWorkOrderCompletedAtAttribute(): ?Carbon
    {
        return $this->isInHouse()
            ? $this->in_house_work_order_completed_at
            : $this->work_order_completed_at;
    }

    public function getEffectiveServiceReportCompletedAtAttribute(): ?Carbon
    {
        return $this->isInHouse()
            ? $this->in_house_completed_at
            : ($this->service_report_completed_at ?? ($this->status === 'completed' ? $this->completed_at : null));
    }

    /** @return array<int, array{name: string, status: string, label: string, completed_at: ?Carbon, age: array}> */
    public function getActivityProgressAttribute(): array
    {
        $submissionDate = $this->created_at ? $this->created_at->copy() : ($this->request_date ? Carbon::parse($this->request_date) : now());

        if ($this->isAwaitingPmReview()) {
            return [
                $this->progressStep('PM Review', false, true, null, $submissionDate),
                $this->progressStep('Inspection', false, false, null, null),
                $this->progressStep('Work Order', false, false, null, null),
                $this->progressStep('Service Report', false, false, null, null),
            ];
        }
        if ($this->isAssignmentStaged()) {
            return [
                $this->progressStep('Assigned', true, true, $this->assigned_at, $submissionDate),
                $this->progressStep('Proceed', false, true, null, $this->assigned_at),
                $this->progressStep('Work Order', $this->isInHouse() && (bool) $this->in_house_work_order_at, false, $this->in_house_work_order_at, null),
                $this->progressStep('Service Report', false, false, null, null),
            ];
        }
        if ($this->isInHouse()) {
            $isCompleted = $this->status === 'completed';
            $inspectionDone = (bool) $this->in_house_inspection_completed_at || $isCompleted;
            $workOrderDone = (bool) $this->in_house_work_order_completed_at || $isCompleted;

            $woStart = $this->in_house_inspection_completed_at;
            $woEnd = $this->in_house_work_order_completed_at ?? $this->in_house_work_order_at;
            $compStart = $woEnd;
            $compEnd = $this->in_house_completed_at ?? ($isCompleted ? $this->completed_at : null);

            return [
                $this->progressStep('Inspection Request', $inspectionDone, true, $this->in_house_inspection_completed_at, $submissionDate),
                $this->progressStep('Work Order', $workOrderDone, $inspectionDone, $woEnd, $submissionDate),
                $this->progressStep('Service Report', $isCompleted, $workOrderDone, $compEnd, $submissionDate),
                $this->progressStep('Completed', $isCompleted, $isCompleted, $this->completed_at ?? $this->in_house_completed_at, $submissionDate),
            ];
        }

        $inspectionDone = (bool) $this->inspection_completed_at || $this->status === 'completed';
        $workOrderDone = (bool) $this->work_order_completed_at || $this->status === 'completed';
        $serviceReportDone = (bool) $this->service_report_completed_at || $this->status === 'completed';
        $isCompleted = $this->status === 'completed';
        $inspectionStarted = $this->status !== 'pending';

        $woEnd = $this->work_order_completed_at;
        $srEnd = $this->service_report_completed_at ?? ($isCompleted ? $this->completed_at : null);
        $finalCompEnd = $this->completed_at;

        return [
            $this->progressStep('Inspection', $inspectionDone, $inspectionStarted, $this->inspection_completed_at, $submissionDate, $this->inspection_remarks),
            $this->progressStep('Work Order', $workOrderDone, $inspectionDone, $woEnd, $submissionDate, $this->work_order_remarks),
            $this->progressStep('Service Report', $serviceReportDone, $workOrderDone, $srEnd, $submissionDate, $this->service_report_remarks),
            $this->progressStep('Completed', $isCompleted, $serviceReportDone, $finalCompEnd, $submissionDate),
        ];
    }

    /**
     * Calculate the age in days for an activity step.
     * When completed, age stops incrementing (frozen at completion date).
     * Reaching 1 day triggers warning (yellow). 2 days and above triggers danger (red).
     *
     * @return array{days: int, label: string, level: string, color: string, is_completed: bool, is_started: bool, start_date: ?Carbon, completed_at: ?Carbon}
     */
    public function calculateActivityAge(?Carbon $startDate, ?Carbon $completedDate, bool $isStarted = true, bool $isCompleted = false): array
    {
        if (! $isStarted || $startDate === null) {
            return [
                'days' => 0,
                'label' => 'Pending',
                'level' => 'pending',
                'color' => 'gray',
                'is_completed' => false,
                'is_started' => false,
                'start_date' => null,
                'completed_at' => null,
            ];
        }

        $start = $startDate->copy()->startOfDay();
        $end = (($isCompleted && $completedDate) ? $completedDate->copy() : now())->startOfDay();
        $days = $end->greaterThan($start) ? (int) $start->diffInDays($end) : 0;

        $level = 'normal';
        $color = 'green';
        if ($days === 1) {
            $level = 'warning';
            $color = 'yellow';
        } elseif ($days >= 2) {
            $level = 'danger';
            $color = 'red';
        }

        $label = $days === 1 ? '1 day' : "{$days} days";

        return [
            'days' => $days,
            'label' => $label,
            'level' => $level,
            'color' => $color,
            'is_completed' => $isCompleted,
            'is_started' => true,
            'start_date' => $startDate->copy(),
            'completed_at' => $isCompleted ? $completedDate : null,
        ];
    }

    /**
     * Get the activity age for a specific named stage.
     *
     * @return array{days: int, label: string, level: string, color: string, is_completed: bool, is_started: bool, start_date: ?Carbon, completed_at: ?Carbon}
     */
    public function getActivityAge(string $stage): array
    {
        $submissionDate = $this->created_at ? $this->created_at->copy() : ($this->request_date ? Carbon::parse($this->request_date) : now());
        $normStage = strtolower(str_replace(['-', ' '], '_', $stage));

        $isOverallCompleted = $this->status === 'completed';

        if ($this->isInHouse()) {
            return match ($normStage) {
                'inspection', 'inspection_request' => $this->calculateActivityAge(
                    $submissionDate,
                    $this->in_house_inspection_completed_at,
                    true,
                    (bool) $this->in_house_inspection_completed_at || $isOverallCompleted
                ),
                'work_order' => $this->calculateActivityAge(
                    $submissionDate,
                    $this->in_house_work_order_completed_at ?? $this->in_house_work_order_at,
                    (bool) $this->in_house_inspection_completed_at || $isOverallCompleted,
                    (bool) ($this->in_house_work_order_completed_at || $this->in_house_work_order_at) || $isOverallCompleted
                ),
                'completion', 'completion_report', 'service_report', 'service-report', 'completed' => $this->calculateActivityAge(
                    $submissionDate,
                    $this->in_house_completed_at ?? $this->completed_at,
                    (bool) ($this->in_house_work_order_completed_at || $this->in_house_work_order_at) || $isOverallCompleted,
                    (bool) $this->in_house_completed_at || $isOverallCompleted
                ),
                default => $this->calculateActivityAge(null, null, false, false),
            };
        }

        // Dial-A request
        if ($this->isAwaitingPmReview() && in_array($normStage, ['pm_review', 'review'], true)) {
            return $this->calculateActivityAge(
                $submissionDate,
                $this->pm_reviewed_at,
                true,
                (bool) $this->pm_reviewed_at || $isOverallCompleted
            );
        }

        return match ($normStage) {
            'pm_review', 'review' => $this->calculateActivityAge(
                $submissionDate,
                $this->pm_reviewed_at,
                true,
                (bool) $this->pm_reviewed_at || $isOverallCompleted
            ),
            'inspection' => $this->calculateActivityAge(
                $submissionDate,
                $this->inspection_completed_at,
                true,
                (bool) $this->inspection_completed_at || $isOverallCompleted
            ),
            'work_order' => $this->calculateActivityAge(
                $submissionDate,
                $this->work_order_completed_at,
                (bool) $this->inspection_completed_at || $isOverallCompleted,
                (bool) $this->work_order_completed_at || $isOverallCompleted
            ),
            'service_report' => $this->calculateActivityAge(
                $submissionDate,
                $this->service_report_completed_at ?? ($isOverallCompleted ? $this->completed_at : null),
                (bool) $this->work_order_completed_at || $isOverallCompleted,
                (bool) $this->service_report_completed_at || $isOverallCompleted
            ),
            'completion', 'completed' => $this->calculateActivityAge(
                $submissionDate,
                $this->completed_at,
                (bool) $this->service_report_completed_at || $isOverallCompleted,
                (bool) $this->completed_at || $isOverallCompleted
            ),
            default => $this->calculateActivityAge(null, null, false, false),
        };
    }

    /** @return array{name: string, status: string, label: string, completed_at: ?Carbon, age: array, remarks: ?string} */
    private function progressStep(string $name, bool $completed, bool $available, ?Carbon $completedAt = null, ?Carbon $startDate = null, ?string $remarks = null): array
    {
        $status = $completed ? 'completed' : ($available ? 'on_going' : 'pending');
        $isAgeStarted = ($startDate !== null);
        $age = $this->calculateActivityAge($startDate, $completedAt, $isAgeStarted, $completed);

        return [
            'name' => $name,
            'status' => $status,
            'label' => match ($status) {
                'completed' => 'Completed',
                'on_going', 'in_progress' => 'On-going',
                default => 'Pending',
            },
            'completed_at' => $completed ? $completedAt : null,
            'age' => $age,
            'remarks' => $remarks,
        ];
    }

    public function scopeStageStatus(Builder $query, string $stage, string $status): void
    {
        if (! in_array($stage, ['inspection', 'work_order', 'service_report'], true)) {
            return;
        }

        $query->where(function (Builder $routes) use ($stage, $status) {
            if ($status === 'pending') {
                $routes->orWhere(function (Builder $pm) {
                    $pm->where(function (Builder $review) {
                        $review->where('assignment_type', 'pending_review')
                            ->orWhere('assignment_phase', 'unassigned');
                    })->where('status', '!=', 'completed')->whereNull('completed_at');
                });
            }

            foreach ([false, true] as $inHouse) {
                $routes->orWhere(function (Builder $route) use ($stage, $status, $inHouse) {
                    if ($inHouse) {
                        $route->whereIn('assignment_type', ['in_house', 'others']);
                    } else {
                        $route->where('assignment_type', 'dial_a');
                    }
                    $route->where('assignment_phase', '!=', 'unassigned');
                    $this->filterStageStatus($route, $stage, $status, $inHouse);
                });
            }
        });
    }

    private function filterStageStatus(Builder $query, string $stage, string $status, bool $inHouse): void
    {
        $inspection = $inHouse ? 'in_house_requested_at' : 'inspection_completed_at';
        $workOrder = $inHouse ? 'in_house_work_order_at' : 'work_order_completed_at';
        $report = $inHouse ? 'in_house_completed_at' : 'service_report_completed_at';
        match ($stage) {
            'inspection' => match ($status) {
                'pending' => $query->where('status', 'pending')->whereNull($inspection),
                'on_going', 'in_progress' => $query->where('status', '!=', 'pending')
                    ->where('status', '!=', 'completed')
                    ->whereNull($inspection),
                'completed' => $query->where(function (Builder $completed) use ($inspection) {
                    $completed->where('status', 'completed')->orWhereNotNull($inspection);
                }),
                default => null,
            },
            'work_order' => match ($status) {
                'pending' => $query->where('status', '!=', 'completed')
                    ->whereNull($workOrder)
                    ->whereNull($inspection),
                'on_going', 'in_progress' => $query->where('status', '!=', 'completed')
                    ->whereNotNull($inspection)
                    ->whereNull($workOrder),
                'completed' => $query->where(function (Builder $completed) use ($workOrder) {
                    $completed->where('status', 'completed')->orWhereNotNull($workOrder);
                }),
                default => null,
            },
            'service_report' => match ($status) {
                'pending' => $query->where('status', '!=', 'completed')
                    ->whereNull($report)
                    ->whereNull($workOrder),
                'on_going', 'in_progress' => $query->where('status', '!=', 'completed')
                    ->whereNotNull($workOrder)
                    ->whereNull($report),
                'completed' => $query->where(function (Builder $completed) use ($report) {
                    $completed->where('status', 'completed')->orWhereNotNull($report);
                }),
                default => null,
            },
            default => null,
        };
    }

    public function markAsInteracted(): bool
    {
        if (! $this->has_been_interacted) {
            return $this->update(['has_been_interacted' => true]);
        }

        return true;
    }

    public function previousPmAttachments()
    {
        return $this->attachments()
            ->where(function (Builder $q) {
                $q->whereIn('category', ['in_house_inspection', 'in_house_work_order', 'in_house_completion'])
                    // Older PM assessment uploads used the Dial-A inspection
                    // category. Keep PM uploads while excluding current Dial-A files.
                    ->orWhere(fn (Builder $legacy) => $legacy
                        ->where('category', 'inspection')
                        ->whereIn('uploaded_by_role', ['admin', 'pm_admin', 'pm_manager']));
            })
            ->get()
            ->unique('id');
    }

    public function getEffectivePreviousPriorityRemarksAttribute(): ?string
    {
        return $this->previous_priority_remarks;
    }

    public function getEffectivePreviousInspectionRemarksAttribute(): ?string
    {
        return $this->previous_inspection_remarks
            ?: ($this->isInHouse() ? $this->inspection_remarks : $this->in_house_inspection_remarks);
    }

    public function getEffectivePreviousAssignmentTypeLabelAttribute(): ?string
    {
        $type = $this->previous_assignment_type;
        if (! $type) {
            if ($this->assignment_type === 'dial_a' && ($this->in_house_inspection_remarks || $this->inHouseInspectionFiles->isNotEmpty())) {
                $type = 'in_house';
            } elseif ($this->isInHouse() && ($this->inspection_remarks || $this->inspectionFiles->isNotEmpty())) {
                $type = 'dial_a';
            }
        }

        return match ($type) {
            'in_house' => 'In house',
            'others' => 'Others',
            'dial_a' => 'Dial-A',
            default => $type ? ucfirst(str_replace('_', ' ', $type)) : null,
        };
    }

    public function shouldShowPreviousAssessments(): bool
    {
        return in_array($this->previous_assignment_type, ['in_house', 'others'], true)
            && $this->assignment_type === 'dial_a'
            && ($this->isAssignmentStaged() || $this->hasProceeded());
    }

    public function previousActivityAssessments(): \Illuminate\Support\Collection
    {
        $assessments = collect();
        $previousInspection = $this->previousConductedInspectionDetails();
        if ($previousInspection && $previousInspection['type'] === $this->previous_assignment_type) {
            $assessments->push(array_merge($previousInspection, ['label' => 'Previous Inspection']));
        }

        $activities = [
            ['in_house', 'Inspection', 'in_house_inspection_start_date', 'in_house_inspection_end_date', 'in_house_inspection_completed_at', 'in_house_inspection_remarks', 'inHouseInspectionFiles'],
            ['in_house', 'Work Order', 'in_house_work_order_start_date', 'in_house_work_order_end_date', 'in_house_work_order_completed_at', 'in_house_work_order_remarks', 'inHouseWorkOrderFiles'],
            ['in_house', 'Service Report', 'in_house_completion_start_date', 'in_house_completion_end_date', 'in_house_completed_at', null, 'inHouseCompletionFiles'],
            ['dial_a', 'Inspection', 'inspection_date', 'inspection_end_date', 'inspection_completed_at', 'inspection_remarks', 'inspectionFiles'],
            ['dial_a', 'Work Order', 'work_order_start_date', 'work_order_end_date', 'work_order_completed_at', 'work_order_remarks', 'workOrderFiles'],
            ['dial_a', 'Service Report', 'service_report_date', null, 'service_report_completed_at', 'service_report_remarks', 'serviceReportFiles'],
        ];

        foreach ($activities as [$type, $label, $start, $end, $completed, $remarksField, $relation]) {
            if ($type !== $this->previous_assignment_type && !($type === 'in_house' && $this->previous_assignment_type === 'others')) {
                continue;
            }

            $remarks = $remarksField ? $this->{$remarksField} : null;
            $completedAt = $this->{$completed};
            if ($type === 'in_house' && $label === 'Work Order') {
                $remarks = $remarks ?: $this->in_house_work_order;
                $completedAt = $completedAt ?: $this->in_house_work_order_at;
            }
            $files = $this->{$relation};
            $retained = $this->assignment_type !== $type || $this->isAwaitingPmReview() || ! $this->{$start};
            if (! $completedAt && ! $remarks && ! ($retained && $files->isNotEmpty())) {
                continue;
            }
            // The saved inspection snapshot already contains this assessment after Undo.
            if ($label === 'Inspection' && $previousInspection && $previousInspection['type'] === $type
                && $previousInspection['remarks'] === $remarks
                && (! $completedAt || $previousInspection['completed_at']?->equalTo($completedAt))) {
                continue;
            }

            $assessments->push([
                'label' => $label,
                // Legacy work-order drafts from another route remain internal to the PM team.
                'internal' => ($type === 'in_house' || $type === 'others') && $label === 'Work Order' && ! $this->isInHouse()
                    && ! $this->in_house_work_order_remarks && ! $this->in_house_work_order_completed_at,
                'type' => $this->previous_assignment_type === 'others' ? 'others' : $type,
                'type_label' => match ($this->previous_assignment_type === 'others' ? 'others' : $type) {
                    'in_house' => 'In house',
                    'others' => $this->assignment_type_other ?: 'Others',
                    default => 'Dial-A',
                },
                'start_date' => $this->{$start},
                'end_date' => $end ? $this->{$end} : null,
                'start_time' => $type === 'dial_a' ? match ($label) {
                    'Inspection' => $this->inspection_start_time_label,
                    'Work Order' => $this->work_order_start_time_label,
                    default => null,
                } : null,
                'end_time' => $type === 'dial_a' ? match ($label) {
                    'Inspection' => $this->inspection_end_time_label,
                    'Work Order' => $this->work_order_end_time_label,
                    default => null,
                } : null,
                'personnel' => $type === 'in_house' ? $this->in_house_personnel : match ($label) {
                    'Inspection' => collect([$this->representative_1, $this->representative_2, $this->representative_3])->filter()->implode(', '),
                    'Work Order' => collect($this->work_order_representatives ?? [])->filter()->implode(', '),
                    default => null,
                },
                'equipment' => $type === 'in_house' ? match ($label) {
                    'Inspection' => $this->in_house_inspection_equipment,
                    'Work Order' => $this->in_house_work_order_equipment,
                    default => null,
                } : null,
                'completed_at' => $completedAt,
                'remarks' => $remarks,
                'files' => $files,
            ]);
        }

        // The active assignment's workflow belongs in its own stage cards. This
        // collection contains only the assignment being retained as history.
        return $assessments;
    }

    public function hasPreviousPmDetails(): bool
    {
        return (bool) (
            $this->effective_previous_assignment_type_label
            || $this->effective_previous_priority_remarks
            || $this->effective_previous_inspection_remarks
            || $this->previousPmAttachments()->isNotEmpty()
        );
    }

    public function previousConductedInspectionDetails(): ?array
    {
        $type = $this->previous_inspection_type;
        $startDate = $this->previous_inspection_start_date;
        $endDate = $this->previous_inspection_end_date;
        $startTime = $this->previous_inspection_start_time;
        $endTime = $this->previous_inspection_end_time;
        $personnel = $this->previous_inspection_personnel;
        $equipment = $this->previous_inspection_equipment;
        $completedAt = $this->previous_inspection_completed_at;
        $remarks = $this->previous_inspection_remarks;

        // Fallback detection if previous inspection fields were not explicitly set
        if (! $type) {
            if (in_array($this->previous_assignment_type, ['in_house', 'others'], true) || ($this->assignment_type === 'dial_a' && ($this->in_house_inspection_remarks || $this->inHouseInspectionFiles->isNotEmpty() || $this->in_house_inspection_start_date))) {
                $type = 'in_house';
                $startDate = $startDate ?: $this->in_house_inspection_start_date;
                $endDate = $endDate ?: $this->in_house_inspection_end_date;
                $personnel = $personnel ?: $this->in_house_personnel;
                $equipment = $equipment ?: $this->in_house_inspection_equipment;
                $completedAt = $completedAt ?: $this->in_house_inspection_completed_at;
                $remarks = $remarks ?: $this->in_house_inspection_remarks;
            } elseif ($this->previous_assignment_type === 'dial_a' || ($this->isInHouse() && ($this->inspection_remarks || $this->inspectionFiles->isNotEmpty() || $this->inspection_date))) {
                $type = 'dial_a';
                $startDate = $startDate ?: $this->inspection_date;
                $endDate = $endDate ?: $this->inspection_end_date;
                $startTime = $startTime ?: $this->inspection_start_time;
                $endTime = $endTime ?: $this->inspection_end_time;
                $reps = collect([$this->representative_1, $this->representative_2, $this->representative_3])->filter()->values()->implode(', ');
                $personnel = $personnel ?: ($reps ?: null);
                $completedAt = $completedAt ?: $this->inspection_completed_at;
                $remarks = $remarks ?: $this->inspection_remarks;
            }
        }

        // Attachments
        $files = collect();
        if (in_array($type, ['in_house', 'others'], true)) {
            $files = $this->inHouseInspectionFiles;
            if ($files->isEmpty()) {
                $files = $this->attachments()->where('category', 'in_house_inspection')->get();
            }
        } elseif ($type === 'dial_a') {
            $files = $this->inspectionFiles;
            if ($files->isEmpty()) {
                $files = $this->attachments()->where('category', 'inspection')->get();
            }
        }

        if ($type && $files->isEmpty()) {
            $files = $this->previousPmAttachments()->filter(fn ($f) => in_array($f->category, ['in_house_inspection', 'inspection'], true));
        }

        $hasConducted = (bool) (
            $type
            || $startDate
            || $completedAt
            || $remarks
            || $files->isNotEmpty()
        );

        if (! $hasConducted) {
            return null;
        }

        $typeLabel = match ($type) {
            'in_house' => 'In house',
            'others' => $this->assignment_type_other ?: 'Others',
            'dial_a' => 'Dial-A',
            default => $type ? ucfirst(str_replace('_', ' ', $type)) : 'Inspection',
        };

        return [
            'type' => $type,
            'type_label' => $typeLabel,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'personnel' => $personnel,
            'equipment' => $equipment,
            'completed_at' => $completedAt,
            'remarks' => $remarks ?: $this->effective_previous_inspection_remarks,
            'files' => $files->unique('id'),
        ];
    }

    public function hasPreviousConductedInspection(): bool
    {
        return $this->previousConductedInspectionDetails() !== null;
    }

    public function getPreviousConductedInspectionAttribute(): ?array
    {
        return $this->previousConductedInspectionDetails();
    }
}
