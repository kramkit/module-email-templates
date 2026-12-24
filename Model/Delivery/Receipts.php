<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Delivery;

use Magento\Framework\App\Request\Http;

/** Authenticate provider-specific envelopes before resolving delivery references. */
class Receipts
{
    public function __construct(
        private readonly Policy $policy,
        private readonly Repository $repository,
        private readonly Sns $sns
    ) {
    }

    public function receive(string $provider, Http $request, string $body): int
    {
        if ($provider === 'sendgrid' && !$this->verifySendGrid($request, $body)) {
            return 403;
        }
        $payload = json_decode($body, true, 16);
        if (!is_array($payload)) {
            return 400;
        }
        return match ($provider) {
            'sendgrid' => $this->sendGrid($payload),
            'mailgun' => $this->mailgun($payload),
            'ses' => $this->ses($payload),
            default => 404,
        };
    }

    private function verifySendGrid(Http $request, string $body): bool
    {
        $key = $this->policy->setting('sendgrid_public_key');
        $timestamp = $request->getHeader('X-Twilio-Email-Event-Webhook-Timestamp');
        $encoded = $request->getHeader('X-Twilio-Email-Event-Webhook-Signature');
        if (!$this->fresh($timestamp) || !is_string($encoded) || strlen($encoded) > 1024
            || ($signature = base64_decode($encoded, true)) === false || $key === '' || strlen($key) > 1024
        ) {
            return false;
        }
        if (preg_match('/^[a-zA-Z0-9+\/=\s]+$/D', $key)) {
            $der = preg_replace('/\s+/', '', $key);
            $key = "-----BEGIN PUBLIC KEY-----\n" . chunk_split($der, 64, "\n") . "-----END PUBLIC KEY-----\n";
        }
        $public = openssl_pkey_get_public($key);
        if ($public === false || (openssl_pkey_get_details($public)['type'] ?? null) !== OPENSSL_KEYTYPE_EC) {
            return false;
        }
        return openssl_verify($timestamp . $body, $signature, $public, OPENSSL_ALGO_SHA256) === 1;
    }

    private function sendGrid(array $payload): int
    {
        if (!array_is_list($payload)) {
            return 400;
        }
        foreach ($payload as $event) {
            if (!is_array($event)) {
                continue;
            }
            $status = match ($event['event'] ?? '') {
                'delivered' => 'delivered',
                'bounce', 'dropped' => 'bounced',
                default => null,
            };
            $this->save('sendgrid', $event[Providers::HEADER] ?? null, $event['email'] ?? null, $status);
        }
        return 200;
    }

    private function mailgun(array $payload): int
    {
        $signature = $payload['signature'] ?? [];
        $timestamp = $signature['timestamp'] ?? null;
        $token = $signature['token'] ?? null;
        $digest = $signature['signature'] ?? null;
        $key = $this->policy->providerSecret('mailgun_signing_key');
        if (!$this->fresh($timestamp) || !Policy::validToken($digest)
            || !is_string($token) || !preg_match('/^[a-zA-Z0-9]{50}$/D', $token)
            || $key === '' || !hash_equals(hash_hmac('sha256', $timestamp . $token, $key), $digest)
        ) {
            return 403;
        }
        $event = $payload['event-data'] ?? [];
        $status = match ($event['event'] ?? '') {
            'delivered' => (int)($event['delivery-status']['code'] ?? 0) === 650 ? null : 'delivered',
            'failed' => ($event['severity'] ?? null) === 'permanent' ? 'bounced' : null,
            default => null,
        };
        $ref = $event['user-variables'][Providers::HEADER] ?? null;
        $email = $event['recipient'] ?? null;
        if ($status !== null && Policy::validToken($ref) && is_string($email) && Policy::validEmail($email)) {
            $this->repository->mailgunReceipt($token, (int)$timestamp + 3 * 86400,
                fn() => $this->save('mailgun', $ref, $email, $status));
        }
        return 200;
    }

    private function ses(array $payload): int
    {
        $topic = $this->policy->setting('ses_topic');
        if (!$this->sns->verify($payload, $topic)) {
            return 403;
        }
        if ($payload['Type'] === 'SubscriptionConfirmation') {
            return $this->sns->confirm($payload, $topic) ? 200 : 503;
        }
        $event = json_decode($payload['Message'], true, 16);
        if (!is_array($event)) {
            return 400;
        }
        $token = $event['mail']['tags'][Providers::HEADER][0] ?? null;
        if (($event['eventType'] ?? null) === 'Delivery') {
            foreach ((array)($event['delivery']['recipients'] ?? []) as $email) {
                $this->save('ses', $token, $email, 'delivered');
            }
        } elseif (($event['eventType'] ?? null) === 'Bounce') {
            foreach ((array)($event['bounce']['bouncedRecipients'] ?? []) as $recipient) {
                $this->save('ses', $token, $recipient['emailAddress'] ?? null, 'bounced');
            }
        }
        return 200;
    }

    private function save(string $provider, mixed $ref, mixed $email, ?string $status): void
    {
        if ($status !== null && Policy::validToken($ref) && is_string($email) && Policy::validEmail($email)) {
            $this->repository->provider($ref, $email, $status, $provider);
        }
    }

    private function fresh(mixed $timestamp): bool
    {
        return (is_string($timestamp) || is_int($timestamp)) && preg_match('/^[0-9]{10}$/D', (string)$timestamp)
            && (int)$timestamp >= time() - 3 * 86400 && (int)$timestamp <= time() + 300;
    }
}
