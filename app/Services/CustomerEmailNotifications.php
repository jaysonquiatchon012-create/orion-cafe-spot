<?php

namespace App\Services;

use App\Mail\CustomerLifecycleMail;
use App\Mail\Transport\MailjetApiException;
use App\Models\Customer;
use App\Models\Reward;
use App\Models\RewardRedemption;
use App\Models\StampCycle;
use App\Models\StampTransaction;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class CustomerEmailNotifications
{
    public const MAX_TOTAL_ATTEMPTS = 5;
    public const STALE_PENDING_MINUTES = 5;
    public const STALE_SENDING_MINUTES = 5;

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
            'delivery_status' => 'pending',
            'attempt_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($inserted !== 1) {
            return false;
        }

        $eventId = (int) DB::table('customer_email_notifications')
            ->where('event_key', $eventKey)
            ->value('id');

        $this->dispatchMailable(
            $customer,
            new CustomerLifecycleMail($type, (string) $customer->first_name, $stampCount, $rewardName, $eventId),
            $eventId,
        );

        return true;
    }

    /** Queue one retry of an existing failed event, without inserting another event row. */
    public function retryFailed(int $eventId): string
    {
        $prepared = $this->prepareEvent($eventId, ['failed']);
        if ($prepared['status'] === 'not_retryable') {
            return 'not_retryable';
        }
        if ($prepared['status'] === 'attempt_limit') {
            return 'attempt_limit';
        }
        if ($prepared['status'] !== 'ready') {
            return $prepared['status'];
        }

        $claimed = DB::transaction(function () use ($eventId): int {
            $event = DB::table('customer_email_notifications')->where('id', $eventId)->lockForUpdate()->first();
            if (! $event || $event->delivery_status !== 'failed') {
                return 0;
            }
            if ((int) $event->attempt_count >= self::MAX_TOTAL_ATTEMPTS) {
                DB::table('customer_email_notifications')->where('id', $eventId)->where('delivery_status', 'failed')->update([
                    'last_failure_category' => 'attempt_limit_reached',
                    'updated_at' => now(),
                ]);

                return -1;
            }

            return DB::table('customer_email_notifications')
                ->where('id', $eventId)
                ->where('delivery_status', 'failed')
                ->where('attempt_count', '<', self::MAX_TOTAL_ATTEMPTS)
                ->update(['delivery_status' => 'pending', 'updated_at' => now()]);
        });

        if ($claimed === -1) {
            return 'attempt_limit';
        }
        if ($claimed !== 1) {
            return 'not_retryable';
        }

        $this->dispatchMailable($prepared['customer'], $prepared['mailable'], $eventId);

        return $this->currentResult($eventId);
    }

    /** Resume a stale pending event. Delivery still requires the same atomic pending-to-sending claim. */
    public function resumeStalePending(int $eventId): string
    {
        $prepared = $this->prepareEvent($eventId, ['pending'], true);
        if ($prepared['status'] === 'not_retryable') {
            return 'not_retryable';
        }
        if ($prepared['status'] === 'attempt_limit') {
            return 'attempt_limit';
        }
        if ($prepared['status'] !== 'ready') {
            return $prepared['status'];
        }

        $this->dispatchMailable($prepared['customer'], $prepared['mailable'], $eventId);

        return $this->currentResult($eventId);
    }

    /** @param callable(): ?SentMessage $send */
    public function deliver(int $eventId, callable $send): ?SentMessage
    {
        $eventType = DB::transaction(function () use ($eventId): ?string {
            $event = DB::table('customer_email_notifications')->where('id', $eventId)->lockForUpdate()->first();
            if (! $event || $event->delivery_status !== 'pending') {
                return null;
            }

            if ((int) $event->attempt_count >= self::MAX_TOTAL_ATTEMPTS) {
                DB::table('customer_email_notifications')
                    ->where('id', $eventId)
                    ->where('delivery_status', 'pending')
                    ->where('attempt_count', '>=', self::MAX_TOTAL_ATTEMPTS)
                    ->update([
                        'delivery_status' => 'failed',
                        'last_failure_category' => 'attempt_limit_reached',
                        'updated_at' => now(),
                    ]);

                return null;
            }

            $claimed = DB::table('customer_email_notifications')
                ->where('id', $eventId)
                ->where('delivery_status', 'pending')
                ->where('attempt_count', '<', self::MAX_TOTAL_ATTEMPTS)
                ->update([
                    'delivery_status' => 'sending',
                    'attempt_count' => DB::raw('attempt_count + 1'),
                    'last_attempted_at' => now(),
                    'last_failure_category' => null,
                    'updated_at' => now(),
                ]);

            // Row locks help on PostgreSQL/MySQL, but the conditional update is the final claim.
            return $claimed === 1 ? (string) $event->notification_type : null;
        });

        if ($eventType === null) {
            return null;
        }

        try {
            $sent = $send();
            if (! $sent) {
                $this->failAttempt($eventId, $eventType, 'mailer_did_not_return_sent_message', null);

                return null;
            }
        } catch (Throwable $exception) {
            $this->failAttempt(
                $eventId,
                $eventType,
                $this->failureCategory($exception),
                $exception instanceof MailjetApiException ? $exception->httpStatus : null,
                $exception::class,
            );

            return null;
        }

        try {
            $updated = DB::table('customer_email_notifications')
                ->where('id', $eventId)
                ->where('delivery_status', 'sending')
                ->update([
                    'delivery_status' => 'accepted',
                    'accepted_at' => now(),
                    'last_failure_category' => null,
                    'updated_at' => now(),
                ]);

            if ($updated !== 1) {
                Log::error('Mailjet accepted a message but its notification status was not updated.', [
                    'notification_event_id' => $eventId,
                    'notification_type' => $eventType,
                    'error_category' => 'status_update_failed_after_acceptance',
                ]);
            }
        } catch (Throwable) {
            // Leave the event as sending: retrying an accepted API request could send a duplicate.
            Log::error('Mailjet accepted a message but its notification status was not updated.', [
                'notification_event_id' => $eventId,
                'notification_type' => $eventType,
                'error_category' => 'status_update_failed_after_acceptance',
            ]);
        }

        return $sent;
    }

    private function prepareEvent(int $eventId, array $allowedStatuses, bool $requireStale = false): array
    {
        $event = DB::table('customer_email_notifications')->where('id', $eventId)->first();
        if (! $event || ! in_array($event->delivery_status, $allowedStatuses, true)) {
            return ['status' => 'not_retryable'];
        }

        if ($requireStale && now()->subMinutes(self::STALE_PENDING_MINUTES)->lt($event->updated_at)) {
            return ['status' => 'not_retryable'];
        }
        if ((int) $event->attempt_count >= self::MAX_TOTAL_ATTEMPTS) {
            DB::table('customer_email_notifications')
                ->where('id', $eventId)
                ->where('delivery_status', $event->delivery_status)
                ->update([
                    'delivery_status' => $event->delivery_status === 'pending' ? 'failed' : $event->delivery_status,
                    'last_failure_category' => 'attempt_limit_reached',
                    'updated_at' => now(),
                ]);

            return ['status' => 'attempt_limit'];
        }

        try {
            $customer = Customer::find($event->customer_id);
            $mailable = $customer ? $this->mailableForEvent($event, $customer) : null;
        } catch (Throwable) {
            $this->markPreparationFailure($eventId, $event->delivery_status);

            return ['status' => 'failed'];
        }

        if (! $customer || blank($customer->email) || ! $mailable) {
            $this->markPreparationFailure($eventId, $event->delivery_status);

            return ['status' => 'failed'];
        }

        return ['status' => 'ready', 'event' => $event, 'customer' => $customer, 'mailable' => $mailable];
    }

    private function markPreparationFailure(int $eventId, string $expectedStatus): void
    {
        DB::table('customer_email_notifications')
            ->where('id', $eventId)
            ->where('delivery_status', $expectedStatus)
            ->update([
                'delivery_status' => 'failed',
                'last_failure_category' => 'event_preparation_failed',
                'updated_at' => now(),
            ]);
    }

    private function dispatchMailable(Customer $customer, CustomerLifecycleMail $mailable, int $eventId): void
    {
        try {
            Mail::to($customer->email)->queue($mailable);
        } catch (Throwable $exception) {
            $this->failBeforeSend($eventId, $exception instanceof MailjetApiException ? $exception->errorCategory : 'queue_dispatch_failed');
        }
    }

    private function mailableForEvent(object $event, Customer $customer): ?CustomerLifecycleMail
    {
        $firstName = (string) $customer->first_name;

        if ($event->notification_type === 'welcome' && $event->event_key === 'welcome:'.$customer->id) {
            return new CustomerLifecycleMail('welcome', $firstName, notificationEventId: (int) $event->id);
        }

        if ($event->notification_type === 'stamp_updated'
            && preg_match('/^stamp-added:([0-9]+)$/', (string) $event->event_key, $matches) === 1) {
            $transaction = StampTransaction::query()->whereKey((int) $matches[1])->where('customer_id', $customer->id)->first();
            if (! $transaction) {
                return null;
            }

            return new CustomerLifecycleMail('stamp_updated', $firstName, (int) $transaction->new_balance, notificationEventId: (int) $event->id);
        }

        if ($event->notification_type === 'reward_unlocked'
            && preg_match('/^reward-unlocked:([0-9]+):([0-9]+)$/', (string) $event->event_key, $matches) === 1) {
            $cycleExists = StampCycle::query()->whereKey((int) $matches[1])->where('customer_id', $customer->id)->exists();
            $rewardName = Reward::query()->whereKey((int) $matches[2])->value('name');
            if (! $cycleExists || ! $rewardName) {
                return null;
            }

            return new CustomerLifecycleMail('reward_unlocked', $firstName, rewardName: (string) $rewardName, notificationEventId: (int) $event->id);
        }

        if ($event->notification_type === 'reward_redeemed'
            && preg_match('/^reward-redeemed:([0-9]+)$/', (string) $event->event_key, $matches) === 1) {
            $redemption = RewardRedemption::query()->whereKey((int) $matches[1])->where('customer_id', $customer->id)->first();
            if (! $redemption) {
                return null;
            }

            return new CustomerLifecycleMail('reward_redeemed', $firstName, rewardName: (string) $redemption->reward_name, notificationEventId: (int) $event->id);
        }

        return null;
    }

    private function failAttempt(int $eventId, string $eventType, string $category, ?int $httpStatus, ?string $exceptionClass = null): void
    {
        try {
            $updated = DB::table('customer_email_notifications')->where('id', $eventId)->where('delivery_status', 'sending')->update([
                'delivery_status' => 'failed',
                'last_failure_category' => $category,
                'updated_at' => now(),
            ]);

            if ($updated !== 1) {
                Log::error('Customer notification failure state could not be saved.', [
                    'notification_event_id' => $eventId,
                    'notification_type' => $eventType,
                    'error_category' => 'status_update_failed',
                ]);
            }
        } catch (Throwable) {
            Log::error('Customer notification failure state could not be saved.', [
                'notification_event_id' => $eventId,
                'notification_type' => $eventType,
                'error_category' => 'status_update_failed',
            ]);
        }

        Log::error('Customer lifecycle email processing failed.', array_filter([
            'notification_event_id' => $eventId,
            'notification_type' => $eventType,
            'error_category' => $category,
            'http_status' => $httpStatus,
            'exception' => $exceptionClass,
        ], static fn ($value) => $value !== null));
    }

    private function failBeforeSend(int $eventId, string $category): void
    {
        DB::table('customer_email_notifications')->where('id', $eventId)->where('delivery_status', 'pending')->update([
            'delivery_status' => 'failed',
            'last_failure_category' => $category,
            'updated_at' => now(),
        ]);
    }

    private function failureCategory(Throwable $exception): string
    {
        for ($candidate = $exception; $candidate; $candidate = $candidate->getPrevious()) {
            if ($candidate instanceof MailjetApiException) {
                return $candidate->errorCategory;
            }
        }

        return 'unexpected_transport_error';
    }

    private function currentResult(int $eventId): string
    {
        $event = DB::table('customer_email_notifications')->where('id', $eventId)->first(['delivery_status', 'last_failure_category']);
        if (! $event) {
            return 'not_retryable';
        }

        return $event->last_failure_category === 'attempt_limit_reached' ? 'attempt_limit' : (string) $event->delivery_status;
    }
}
