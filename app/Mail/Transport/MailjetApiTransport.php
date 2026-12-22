<?php

namespace App\Mail\Transport;

use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class MailjetApiTransport extends AbstractTransport
{
    private const ENDPOINT = 'https://api.mailjet.com/v3.1/send';

    public function __construct(
        private readonly string $apiKey,
        private readonly string $secretKey,
        private readonly int $timeout = 10,
    ) {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $email = $message->getOriginalMessage();
        if (! $email instanceof Email) {
            throw new MailjetApiException('unsupported_message', 'Mailjet API transport only supports standard email messages.');
        }

        if ($this->apiKey === '' || $this->secretKey === '') {
            throw new MailjetApiException('credentials_missing', 'Mailjet API credentials are not configured.');
        }

        $from = $email->getFrom()[0] ?? null;
        if (! $from) {
            throw new MailjetApiException('sender_missing', 'A sender address is required for Mailjet API delivery.');
        }

        $notificationEventId = $this->notificationEventId($email);

        $payloadMessage = [
            'From' => $this->formatAddress($from),
            'To' => $this->formatAddresses($email->getTo()),
            'Subject' => $email->getSubject() ?? '',
        ];

        if ($email->getCc() !== []) $payloadMessage['Cc'] = $this->formatAddresses($email->getCc());
        if ($email->getBcc() !== []) $payloadMessage['Bcc'] = $this->formatAddresses($email->getBcc());
        if ($email->getReplyTo() !== []) $payloadMessage['ReplyTo'] = $this->formatAddress($email->getReplyTo()[0]);
        if ($email->getTextBody() !== null) $payloadMessage['TextPart'] = (string) $email->getTextBody();
        if ($email->getHtmlBody() !== null) $payloadMessage['HTMLPart'] = (string) $email->getHtmlBody();

        try {
            $response = Http::withBasicAuth($this->apiKey, $this->secretKey)
                ->acceptJson()
                ->asJson()
                ->timeout($this->timeout)
                ->beforeSending(function () use ($notificationEventId): void {
                    Log::info('Mailjet HTTPS API request starting.', ['notification_event_id' => $notificationEventId]);
                })
                ->retry(3, static fn (int $attempt, mixed $exception): int => match ($attempt) {
                    1 => 250,
                    2 => 1000,
                    default => 2000,
                }, function ($exception) use ($notificationEventId): bool {
                    if ($exception instanceof RequestException) {
                        $status = $exception->response->status();
                        $retry = $exception->response->serverError() || $status === 429;
                        Log::warning('Mailjet HTTP response received during request retry handling.', [
                            'notification_event_id' => $notificationEventId,
                            'http_status' => $status,
                            'retrying' => $retry,
                            'error_category' => 'http_error',
                        ]);

                        return $retry;
                    }

                    if ($exception instanceof ConnectionException) {
                        Log::warning('Mailjet HTTPS request encountered a network error.', [
                            'notification_event_id' => $notificationEventId,
                            'http_status' => null,
                            'retrying' => true,
                            'error_category' => 'network_error',
                        ]);

                        return true;
                    }

                    return false;
                })
                ->post(self::ENDPOINT, ['Messages' => [$payloadMessage]]);
        } catch (RequestException $exception) {
            $status = $exception->response->status();
            Log::error('Mailjet API request failed.', [
                'notification_event_id' => $notificationEventId,
                'error_category' => 'http_error',
                'http_status' => $status,
            ]);
            throw new MailjetApiException('http_error', 'Mailjet email API returned HTTP '.$status.'.', $status, $exception);
        } catch (\Throwable $exception) {
            $category = $exception instanceof ConnectionException ? 'network_error' : 'request_error';
            Log::error('Mailjet API request failed.', [
                'notification_event_id' => $notificationEventId,
                'error_category' => $category,
                'http_status' => null,
            ]);
            throw new MailjetApiException($category, 'Mailjet email API request failed after retrying. Check network access and Mailjet configuration.', null, $exception);
        }

        Log::info('Mailjet HTTP response received.', [
            'notification_event_id' => $notificationEventId,
            'http_status' => $response->status(),
        ]);

        if (! $response->successful()) {
            $status = $response->status();
            Log::error('Mailjet API request failed.', [
                'notification_event_id' => $notificationEventId,
                'error_category' => 'http_error',
                'http_status' => $status,
            ]);
            throw new MailjetApiException('http_error', 'Mailjet email API returned HTTP '.$status.'.', $status);
        }

        $apiMessage = $response->json('Messages.0');
        if (! is_array($apiMessage) || strtolower((string) ($apiMessage['Status'] ?? '')) !== 'success') {
            Log::error('Mailjet HTTP request completed but Mailjet did not accept the message.', [
                'notification_event_id' => $notificationEventId,
                'error_category' => 'api_rejected',
                'http_status' => $response->status(),
            ]);
            throw new MailjetApiException('api_rejected', 'Mailjet email API did not accept the message.', $response->status());
        }

        Log::info('Mailjet API accepted the message.', [
            'notification_event_id' => $notificationEventId,
            'http_status' => $response->status(),
        ]);

        if (is_array($apiMessage) && isset($apiMessage['To'][0]['MessageUUID'])) {
            $message->setMessageId((string) $apiMessage['To'][0]['MessageUUID']);
        }
    }

    private function formatAddresses(array $addresses): array
    {
        return array_map(fn (Address $address) => $this->formatAddress($address), $addresses);
    }

    private function formatAddress(Address $address): array
    {
        $formatted = ['Email' => $address->getAddress()];
        if ($address->getName() !== '') $formatted['Name'] = $address->getName();

        return $formatted;
    }

    private function notificationEventId(Email $email): ?int
    {
        $headerName = 'X-Orion-Notification-Event-ID';
        if (! $email->getHeaders()->has($headerName)) {
            return null;
        }

        $value = trim($email->getHeaders()->get($headerName)->getBodyAsString());

        return ctype_digit($value) ? (int) $value : null;
    }

    public function __toString(): string
    {
        return 'mailjet-api';
    }
}
