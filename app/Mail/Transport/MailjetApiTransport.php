<?php

namespace App\Mail\Transport;

use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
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
            throw new \Symfony\Component\Mailer\Exception\TransportException('Mailjet API transport only supports standard email messages.');
        }

        if ($this->apiKey === '' || $this->secretKey === '') {
            throw new \Symfony\Component\Mailer\Exception\TransportException('Mailjet API credentials are not configured.');
        }

        $from = $email->getFrom()[0] ?? null;
        if (! $from) {
            throw new \Symfony\Component\Mailer\Exception\TransportException('A sender address is required for Mailjet API delivery.');
        }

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
                ->retry(3, 250, fn ($exception) => $exception instanceof ConnectionException
                    || ($exception instanceof RequestException && ($exception->response->serverError() || $exception->response->status() === 429)))
                ->post(self::ENDPOINT, ['Messages' => [$payloadMessage]]);
        } catch (RequestException $exception) {
            throw new \Symfony\Component\Mailer\Exception\TransportException('Mailjet email API returned HTTP '.$exception->response->status().'.');
        } catch (\Throwable) {
            throw new \Symfony\Component\Mailer\Exception\TransportException('Mailjet email API request failed after retrying. Check network access and Mailjet configuration.');
        }

        if (! $response->successful()) {
            throw new \Symfony\Component\Mailer\Exception\TransportException('Mailjet email API returned HTTP '.$response->status().'.');
        }

        $apiMessage = $response->json('Messages.0');
        if (! is_array($apiMessage) || strtolower((string) ($apiMessage['Status'] ?? '')) !== 'success') {
            throw new \Symfony\Component\Mailer\Exception\TransportException('Mailjet email API did not accept the message.');
        }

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

    public function __toString(): string
    {
        return 'mailjet-api';
    }
}
