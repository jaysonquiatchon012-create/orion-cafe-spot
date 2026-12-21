<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Mail\SentMessage;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use App\Mail\Transport\MailjetApiException;
use Throwable;

class CustomerLifecycleMail extends Mailable implements ShouldQueueAfterCommit
{
    use Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [30, 120, 300];

    public function __construct(
        public string $notificationType,
        public string $firstName,
        public ?int $stampCount = null,
        public ?string $rewardName = null,
        public ?int $notificationEventId = null,
    ) {}

    public function send($mailer): ?SentMessage
    {
        try {
            $resolvedMailer = $mailer instanceof MailFactory ? $mailer->mailer($this->mailer) : $mailer;
            $transport = method_exists($resolvedMailer, 'getSymfonyTransport') ? $resolvedMailer->getSymfonyTransport() : null;

            Log::info('Customer lifecycle email processing started after transaction commit.', [
                'notification_event_id' => $this->notificationEventId,
                'notification_type' => $this->notificationType,
                'mail_default' => config('mail.default'),
                'queue_default' => config('queue.default'),
                'transport_class' => $transport ? $transport::class : 'unresolved',
            ]);

            return parent::send($mailer);
        } catch (Throwable $exception) {
            $context = [
                'notification_event_id' => $this->notificationEventId,
                'notification_type' => $this->notificationType,
                'error_category' => $exception instanceof MailjetApiException ? $exception->errorCategory : 'unexpected_transport_error',
                'http_status' => $exception instanceof MailjetApiException ? $exception->httpStatus : null,
                'exception' => $exception::class,
            ];

            if (config('app.env') !== 'production' || config('queue.default') !== 'sync') {
                Log::error('Customer lifecycle email processing failed.', $context);
                throw $exception;
            }

            Log::error('Customer lifecycle email processing failed.', $context);

            return null;
        }
    }

    public function headers(): Headers
    {
        return new Headers(text: $this->notificationEventId === null
            ? []
            : ['X-Orion-Notification-Event-ID' => (string) $this->notificationEventId]);
    }

    public function envelope(): Envelope
    {
        $subject = match ($this->notificationType) {
            'welcome' => 'Welcome to ORION CAFE SPOT',
            'stamp_updated' => 'Your ORION loyalty card was updated',
            'reward_unlocked' => 'You unlocked a reward at ORION CAFE SPOT',
            'reward_redeemed' => 'Your ORION CAFE SPOT reward was redeemed',
            default => 'An update from ORION CAFE SPOT',
        };

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        [$heading, $message, $detail] = match ($this->notificationType) {
            'welcome' => ['Welcome to ORION CAFE SPOT!', 'Your loyalty card is ready. We are glad to have you with us.', 'Show your personal QR code to our team when you make a purchase to collect stamps.'],
            'stamp_updated' => ['A stamp was added to your card', 'Thanks for stopping by ORION CAFE SPOT.', 'Your current balance is ' . $this->stampCount . ' of 10 stamps.'],
            'reward_unlocked' => ['A reward is waiting for you', 'You have reached a reward milestone at ORION CAFE SPOT.', (string) $this->rewardName . ' is now available on your loyalty card.'],
            'reward_redeemed' => ['Enjoy your reward', 'Your ORION CAFE SPOT reward has been redeemed.', 'Redeemed reward: ' . $this->rewardName . '.'],
            default => ['An update from ORION CAFE SPOT', 'There is an update to your loyalty card.', 'Please show your card to our cafe team if you have questions.'],
        };

        return new Content(
            view: 'emails.customer-lifecycle',
            text: 'emails.customer-lifecycle-text',
            with: [
                'firstName' => $this->firstName,
                'heading' => $heading,
                'bodyText' => $message,
                'detail' => $detail,
            ],
        );
    }
}
