<?php

namespace App\Services;

use App\Mail\CustomerLifecycleMail;
use App\Models\Customer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class CustomerEmailNotifications
{
    public function queueOnce(
        Customer $customer,
        string $eventKey,
        string $type,
        ?int $stampCount = null,
        ?string $rewardName = null,
    ): bool {
        if (blank($customer->email)) {
            return false;
        }

        $inserted = DB::table('customer_email_notifications')->insertOrIgnore([
            'customer_id' => $customer->id,
            'event_key' => $eventKey,
            'notification_type' => $type,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($inserted !== 1) {
            return false;
        }

        $notificationEventId = (int) DB::table('customer_email_notifications')
            ->where('event_key', $eventKey)
            ->value('id');

        Mail::to($customer->email)->queue(
            new CustomerLifecycleMail($type, (string) $customer->first_name, $stampCount, $rewardName, $notificationEventId)
        );

        return true;
    }
}
