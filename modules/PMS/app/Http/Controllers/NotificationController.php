<?php

namespace App\Http\Controllers;

use App\Models\PropertyRequest;
use App\Services\RequestNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class NotificationController extends Controller
{
    public function index(Request $request)
    {
        // Keep reminders current on XAMPP even when the console scheduler is not running.
        if (Cache::add('pms:notification-reminders', true, now()->addMinute())) {
            try {
                app(RequestNotificationService::class)->reminders();
            } catch (\Throwable $error) {
                Cache::forget('pms:notification-reminders');
                throw $error;
            }
        }
        $user = $request->user();
        $items = $user->notifications()->orderByRaw('CASE WHEN read_at IS NULL THEN 0 ELSE 1 END')
            ->latest()->paginate(20);

        return response()->json([
            'user_id' => $user->id,
            'unread_count' => $user->unreadNotifications()->count(),
            'notifications' => $items->getCollection()->map(fn ($item) => [
                'id' => $item->id,
                'title' => $item->data['title'],
                'message' => $item->data['message'],
                'kind' => $item->data['kind'],
                'stage' => $item->data['stage'] ?? null,
                'remarks' => $item->data['remarks'] ?? null,
                'old_priority' => $item->data['old_priority'] ?? null,
                'new_priority' => $item->data['new_priority'] ?? null,
                'reference_no' => $item->data['reference_no'] ?? null,
                'read' => $item->read_at !== null,
                'time' => $item->created_at->diffForHumans(),
                'url' => route('notifications.open', $item->id),
            ]),
            'next_page' => $items->hasMorePages() ? $items->currentPage() + 1 : null,
        ]);
    }

    public function read(Request $request, string $notification)
    {
        $request->user()->notifications()->findOrFail($notification)->markAsRead();

        return response()->json(['ok' => true]);
    }

    public function readAll(Request $request)
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function open(Request $request, string $notification)
    {
        $record = $request->user()->notifications()->findOrFail($notification);
        $propertyRequest = PropertyRequest::findOrFail($record->property_request_id);
        if ($request->user()->isDealer()) {
            $user = $request->user();
            $sameDealership = $user->dealer_id && $propertyRequest->dealer_id === $user->dealer_id;
            abort_if(! $sameDealership && $propertyRequest->submitted_by !== $user->id, 403);
        }
        $record->markAsRead();

        if (($record->data['kind'] ?? null) === 'priority_changed') {
            return redirect()->route('requests.show', ['propertyRequest' => $propertyRequest, 'priority_notification' => $record->id]);
        }

        $stage = $record->data['stage'] ?? null;
        $fragment = match ($stage) {
            'inspection' => 'step-inspection',
            'work_order' => 'step-work-order',
            'service_report' => 'step-service-report',
            'completion', 'completion_report' => 'step-completion',
            default => null,
        };
        if (! $fragment) {
            $fragment = match ($record->data['kind'] ?? null) {
                'request_completed' => 'step-completion',
                'assignment_changed', 'assignment_proceeded' => 'request-assignment',
                default => null,
            };
        }

        if ($fragment) {
            return redirect()->to(route('requests.show', ['propertyRequest' => $propertyRequest, 'highlight_stage' => $fragment]) . '#' . $fragment);
        }

        return redirect()->route('requests.show', $propertyRequest);
    }
}
