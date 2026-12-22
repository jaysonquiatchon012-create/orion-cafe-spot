@extends('layout')

@section('title', 'Email recovery')

@section('content')
    <div class="page-head">
        <div>
            <span class="eyebrow">ADMIN TOOLS</span>
            <h1>Email recovery</h1>
            <p>Review delivery state and recover only events that are safe to resume.</p>
        </div>
    </div>

    @if (session('success'))
        <div class="flash" role="status">{{ session('success') }}</div>
    @endif
    @if (session('error'))
        <div class="flash" role="alert" style="background:#fff0ec;color:#a63e27">{{ session('error') }}</div>
    @endif

    <section class="panel">
        <div class="section-head">
            <div>
                <h2>Failed notifications</h2>
                <p>Only failed events under the five sending attempt limit can be retried.</p>
            </div>
        </div>
        @if ($failedNotifications->isEmpty())
            <div class="empty">There are no failed customer email notifications.</div>
        @else
            <div class="table-wrap">
                <table>
                    <thead><tr><th>EVENT</th><th>TYPE</th><th>STATUS</th><th>ATTEMPTS</th><th>CREATED</th><th>LAST ATTEMPT</th><th>UPDATED</th><th>FAILURE</th><th>ACTION</th></tr></thead>
                    <tbody>
                    @foreach ($failedNotifications as $notification)
                        <tr>
                            <td>{{ $notification->id }}</td>
                            <td>{{ str_replace('_', ' ', ucfirst($notification->notification_type)) }}</td>
                            <td>Failed</td>
                            <td>{{ $notification->attempt_count }} / 5</td>
                            <td>{{ \Illuminate\Support\Carbon::parse($notification->created_at)->format('M j, Y g:i A') }}</td>
                            <td>{{ $notification->last_attempted_at ? \Illuminate\Support\Carbon::parse($notification->last_attempted_at)->format('M j, Y g:i A') : 'Not attempted' }}</td>
                            <td>{{ \Illuminate\Support\Carbon::parse($notification->updated_at)->format('M j, Y g:i A') }}</td>
                            <td>{{ $notification->last_failure_category ? str_replace('_', ' ', $notification->last_failure_category) : 'Unknown' }}</td>
                            <td>
                                @if ((int) $notification->attempt_count >= \App\Services\CustomerEmailNotifications::MAX_TOTAL_ATTEMPTS)
                                    <span>Attempt limit reached</span>
                                @else
                                    <form method="post" action="{{ route('notifications.retry', $notification->id) }}">@csrf<button class="button primary" type="submit">Retry</button></form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            {{ $failedNotifications->links() }}
        @endif
    </section>

    <section class="panel">
        <div class="section-head">
            <div>
                <h2>Stale pending notifications</h2>
                <p>Pending for at least five minutes. Resume uses the same atomic sending claim and counts as a sending attempt.</p>
            </div>
        </div>
        @if ($stalePendingNotifications->isEmpty())
            <div class="empty">There are no stale pending notifications.</div>
        @else
            <div class="table-wrap">
                <table>
                    <thead><tr><th>EVENT</th><th>TYPE</th><th>STATUS</th><th>ATTEMPTS</th><th>CREATED</th><th>LAST ATTEMPT</th><th>UPDATED</th><th>ACTION</th></tr></thead>
                    <tbody>
                    @foreach ($stalePendingNotifications as $notification)
                        <tr>
                            <td>{{ $notification->id }}</td>
                            <td>{{ str_replace('_', ' ', ucfirst($notification->notification_type)) }}</td>
                            <td>Pending</td>
                            <td>{{ $notification->attempt_count }} / 5</td>
                            <td>{{ \Illuminate\Support\Carbon::parse($notification->created_at)->format('M j, Y g:i A') }}</td>
                            <td>{{ $notification->last_attempted_at ? \Illuminate\Support\Carbon::parse($notification->last_attempted_at)->format('M j, Y g:i A') : 'Not attempted' }}</td>
                            <td>{{ \Illuminate\Support\Carbon::parse($notification->updated_at)->format('M j, Y g:i A') }}</td>
                            <td>
                                @if ((int) $notification->attempt_count >= \App\Services\CustomerEmailNotifications::MAX_TOTAL_ATTEMPTS)
                                    <span>Attempt limit reached</span>
                                @else
                                    <form method="post" action="{{ route('notifications.resume', $notification->id) }}">@csrf<button class="button primary" type="submit">Resume safely</button></form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            {{ $stalePendingNotifications->links() }}
        @endif
    </section>

    <section class="panel">
        <div class="section-head">
            <div>
                <h2>Stale sending notifications — investigate only</h2>
                <p>These events may already have been accepted by Mailjet. Do not resend automatically. Reconcile the event ID with Mailjet activity and application logs before taking any action.</p>
            </div>
        </div>
        @if ($staleSendingNotifications->isEmpty())
            <div class="empty">There are no stale sending notifications.</div>
        @else
            <div class="table-wrap">
                <table>
                    <thead><tr><th>EVENT</th><th>TYPE</th><th>STATUS</th><th>ATTEMPTS</th><th>CREATED</th><th>LAST ATTEMPT</th><th>UPDATED</th></tr></thead>
                    <tbody>
                    @foreach ($staleSendingNotifications as $notification)
                        <tr>
                            <td>{{ $notification->id }}</td>
                            <td>{{ str_replace('_', ' ', ucfirst($notification->notification_type)) }}</td>
                            <td>Sending — investigate only</td>
                            <td>{{ $notification->attempt_count }} / 5</td>
                            <td>{{ \Illuminate\Support\Carbon::parse($notification->created_at)->format('M j, Y g:i A') }}</td>
                            <td>{{ $notification->last_attempted_at ? \Illuminate\Support\Carbon::parse($notification->last_attempted_at)->format('M j, Y g:i A') : 'Not recorded' }}</td>
                            <td>{{ \Illuminate\Support\Carbon::parse($notification->updated_at)->format('M j, Y g:i A') }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            {{ $staleSendingNotifications->links() }}
        @endif
    </section>

    <p class="muted">“Accepted” means Mailjet accepted the API request. It does not confirm inbox delivery. Recovery actions always use the customer email already registered on the event’s customer record.</p>
@endsection
