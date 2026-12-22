<?php

namespace App\Http\Controllers;

use App\Services\CustomerEmailNotifications;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NotificationRecoveryController extends Controller
{
    public function index(Request $request)
    {
        $this->ensureAdmin($request);

        $columns = [
            'notifications.id',
            'notifications.notification_type',
            'notifications.delivery_status',
            'notifications.attempt_count',
            'notifications.last_attempted_at',
            'notifications.accepted_at',
            'notifications.created_at',
            'notifications.updated_at',
            'notifications.last_failure_category',
        ];
        $base = DB::table('customer_email_notifications as notifications');

        $failedNotifications = (clone $base)
            ->where('notifications.delivery_status', 'failed')
            ->orderByDesc('notifications.updated_at')
            ->select($columns)
            ->paginate(20, ['*'], 'failed_page');

        $stalePendingNotifications = (clone $base)
            ->where('notifications.delivery_status', 'pending')
            ->where('notifications.updated_at', '<=', now()->subMinutes(CustomerEmailNotifications::STALE_PENDING_MINUTES))
            ->orderBy('notifications.updated_at')
            ->select($columns)
            ->paginate(20, ['*'], 'pending_page');

        $staleSendingNotifications = (clone $base)
            ->where('notifications.delivery_status', 'sending')
            ->where('notifications.updated_at', '<=', now()->subMinutes(CustomerEmailNotifications::STALE_SENDING_MINUTES))
            ->orderBy('notifications.updated_at')
            ->select($columns)
            ->paginate(20, ['*'], 'sending_page');

        return view('admin.notifications.failed', compact(
            'failedNotifications',
            'stalePendingNotifications',
            'staleSendingNotifications',
        ));
    }

    public function retry(Request $request, int $notificationId, CustomerEmailNotifications $notifications)
    {
        $this->ensureAdmin($request);
        $status = $notifications->retryFailed($notificationId);

        if ($status === 'accepted') {
            return redirect()->route('notifications.failed')->with('success', 'Mailjet accepted the retry. This does not confirm inbox delivery.');
        }
        if ($status === 'attempt_limit') {
            return redirect()->route('notifications.failed')->with('error', 'This event reached the maximum of 5 sending attempts and cannot be retried.');
        }
        if ($status === 'failed') {
            return redirect()->route('notifications.failed')->with('error', 'The retry could not be prepared or sent. Review the sanitized failure category.');
        }
        if ($status === 'pending' || $status === 'sending') {
            return redirect()->route('notifications.failed')->with('success', 'The notification retry was queued.');
        }

        return redirect()->route('notifications.failed')->with('error', 'This notification is no longer eligible for retry.');
    }

    public function resumePending(Request $request, int $notificationId, CustomerEmailNotifications $notifications)
    {
        $this->ensureAdmin($request);
        $status = $notifications->resumeStalePending($notificationId);

        if ($status === 'accepted') {
            return redirect()->route('notifications.failed')->with('success', 'Mailjet accepted the resumed notification. This does not confirm inbox delivery.');
        }
        if ($status === 'attempt_limit') {
            return redirect()->route('notifications.failed')->with('error', 'This event reached the maximum of 5 sending attempts and cannot be resumed.');
        }
        if ($status === 'failed') {
            return redirect()->route('notifications.failed')->with('error', 'The pending event could not be prepared or sent. Review its sanitized failure category.');
        }

        return redirect()->route('notifications.failed')->with('error', 'This pending event is no longer eligible for recovery.');
    }

    private function ensureAdmin(Request $request): void
    {
        abort_unless($request->user()?->role === 'admin', 403);
    }
}
