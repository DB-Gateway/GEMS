<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\UserActivityLog;
use App\Services\AdminActivityUndoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** IT-Admin-only activity log viewer and universal action undo endpoint. */
class AdminActivityLogController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('administer-processing-records');

        $search = trim((string) $request->query('search', ''));
        $module = trim((string) $request->query('module', ''));
        $role = trim((string) $request->query('role', ''));
        $userId = $request->filled('user_id') ? (int) $request->query('user_id') : null;
        $status = trim((string) $request->query('status', 'all'));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

        $query = UserActivityLog::query()->latest('id');

        if ($search !== '') {
            $term = '%'.$search.'%';
            $query->where(function ($q) use ($term) {
                $q->where('description', 'like', $term)
                    ->orWhere('action', 'like', $term)
                    ->orWhere('subject_label', 'like', $term)
                    ->orWhere('user_name', 'like', $term)
                    ->orWhere('route_name', 'like', $term)
                    ->orWhere('ip_address', 'like', $term);
            });
        }

        if ($module !== '') {
            $query->where('module', $module);
        }

        if ($role !== '') {
            $query->where('user_role', $role);
        }

        if ($userId) {
            $query->where('user_id', $userId);
        }

        if ($status === 'undoable') {
            $query->where('is_undoable', true)->whereNull('undone_at');
        } elseif ($status === 'undone') {
            $query->whereNotNull('undone_at');
        } elseif ($status === 'active') {
            $query->whereNull('undone_at');
        }

        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $query->whereDate('created_at', '>=', $dateFrom);
        }

        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        $logs = $query->paginate(25)->withQueryString();

        $modules = UserActivityLog::query()
            ->select('module')
            ->distinct()
            ->orderBy('module')
            ->pluck('module');

        $roles = UserActivityLog::query()
            ->select('user_role')
            ->whereNotNull('user_role')
            ->where('user_role', '!=', '')
            ->distinct()
            ->orderBy('user_role')
            ->pluck('user_role');

        $users = User::query()
            ->orderBy('name')
            ->get(['id', 'name', 'role']);

        $stats = [
            'total' => UserActivityLog::query()->count(),
            'undoable' => UserActivityLog::query()->where('is_undoable', true)->whereNull('undone_at')->count(),
            'undone' => UserActivityLog::query()->whereNotNull('undone_at')->count(),
        ];

        return view('admin.activity-logs', compact(
            'logs',
            'modules',
            'roles',
            'users',
            'stats',
            'search',
            'module',
            'role',
            'userId',
            'status',
            'dateFrom',
            'dateTo',
        ));
    }

    public function undo(Request $request, UserActivityLog $log, AdminActivityUndoService $undoService)
    {
        Gate::authorize('administer-processing-records');

        $validated = $request->validate([
            'password' => ['required', 'string', 'current_password'],
            'undo_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $summary = $undoService->undo($log, $request->user(), $validated['undo_notes'] ?? null);

        return back()->with('success', "Action undone: {$summary}");
    }
}
