<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Delivery;

use KramKit\EmailTemplates\Model\Mail\Message;
use Magento\Framework\Mail\Address;
use Magento\Framework\Mail\EmailMessageInterface;
use Magento\Framework\Mail\TransportInterface;
use Psr\Log\LoggerInterface;

class Recorder
{
    private \WeakMap $contexts;
    public const PROVIDER_HEADER = 'X-PM-Metadata-kramkit-delivery';

    public function __construct(
        private readonly Policy $policy,
        private readonly SalesContext $sales,
        private readonly Repository $repository,
        private readonly Tracking $tracking,
        private readonly LoggerInterface $logger,
        private readonly Providers $providers
    ) {
        $this->contexts = new \WeakMap();
    }

    public function register(mixed $transport, array $state): void
    {
        if ($transport instanceof TransportInterface && isset($state['id'])) {
            $this->contexts[$transport] = $state;
        }
    }

    public function send(TransportInterface $transport, callable $send): mixed
    {
        $state = $this->contexts[$transport] ?? null;
        if ($state === null) {
            return $send();
        }
        try {
            [$ids, $message, $body, $replacement, $headers] = $this->prepare($transport, $state);
        } catch (\Throwable $error) {
            $this->logger->warning('Email delivery logging unavailable.', ['error_type' => $error::class]);
            return $send();
        }
        if ($ids === []) {
            return $send();
        }
        $status = 'failed';
        $restore = null;
        $addedHeaders = [];
        try {
            try {
                if ($replacement !== $body) {
                    $restore = $message->replaceBody($replacement);
                }
                foreach ($headers as $name => $value) {
                    $message->addHeader($name, $value);
                    $addedHeaders[] = $name;
                }
            } catch (\Throwable $error) {
                $this->restore($message, $restore, $addedHeaders);
                $restore = null;
                $addedHeaders = [];
                $this->logger->warning('Email delivery instrumentation was skipped.', ['error_type' => $error::class]);
            }
            $result = $send();
            $status = 'submitted';
            return $result;
        } finally {
            $this->restore($message, $restore, $addedHeaders);
            try {
                $this->repository->finish($ids, $status);
            } catch (\Throwable $error) {
                $this->logger->warning('Email delivery status could not be saved.', ['error_type' => $error::class]);
            }
        }
    }

    private function restore(?Message $message, ?\Closure $restore, array $headers): void
    {
        try {
            $restore?->__invoke();
            foreach ($headers as $name) {
                $message->removeHeader($name);
            }
        } catch (\Throwable $error) {
            $this->logger->warning('Email transport message could not be restored.', ['error_type' => $error::class]);
        }
    }

    private function prepare(TransportInterface $transport, array $state): array
    {
        $store = $this->sales->store($state);
        $template = $state['id'];
        $empty = [[], null, null, null, []];
        if (!$this->policy->enabled($store) || $this->policy->smtpDisabled($store)
            || (!is_string($template) && !is_int($template)) || !preg_match('/^[a-zA-Z0-9_.-]{1,120}$/D', (string)$template)
        ) {
            return $empty;
        }
        $message = $transport->getMessage();
        if (!$message instanceof EmailMessageInterface) {
            return $empty;
        }
        $recipients = [];
        $addresses = [...$message->getTo(), ...($message->getCc() ?? []), ...($message->getBcc() ?? [])];
        foreach ($addresses as $address) {
            if ($address instanceof Address && ($email = $address->getEmail()) && strlen($email) <= 320) {
                $recipients[$this->policy->recipientHash($email)] = $this->policy->mask($email);
            }
        }
        if ($recipients === []) {
            return $empty;
        }
        $context = $this->sales->describe($state, (string)$template, $store);
        $eligible = $context['email'] !== '' && $context['order_number'] !== null && count($addresses) === 1
            && isset($recipients[$this->policy->recipientHash($context['email'])]) && count($message->getTo()) === 1;
        $mime = Message::fromMagento($message);
        $body = $replacement = $mime?->body();
        $open = null;
        $links = [];
        if ($body && $context['published'] && count($addresses) === 1
            && ($eligible || $context['source'] === 'newsletter_subscription_success_email_template')
        ) {
            [$replacement, $open, $links] = $this->tracking->prepare($body, $store);
        }
        [$provider, $reference, $headers] = $mime
            ? $this->providers->headers($mime, $store) : [null, null, []];
        $row = [
            'store_id' => $store,
            'template_code' => (string)($state['rendered_template'] ?? $template), 'source' => $context['source'],
            'revision' => $state['rendered_revision'] ?? $context['revision'] ?? null,
            'experiment_id' => $state['experiment_id'] ?? null,
            'experiment_arm' => $state['experiment_arm'] ?? null,
            'order_id' => $context['order_id'], 'order_number' => $context['order_number'],
            'entity_id' => $context['entity_id'],
            'resendable' => (int)$eligible, 'status' => 'pending',
            'created_at' => time(), 'expires_at' => time() + $this->policy->retention(),
            'open_token' => $open, 'provider' => $provider,
            'provider_ref' => $reference === null ? null : $this->policy->reference($reference),
        ];
        $rows = [];
        foreach ($recipients as $hash => $mask) {
            $rows[] = $row + ['recipient_hash' => $hash, 'recipient_mask' => $mask];
        }
        return [$this->repository->start($rows, $links), $mime, $body, $replacement, $headers];
    }
}
