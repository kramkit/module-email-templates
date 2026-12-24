<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Delivery;

use KramKit\EmailTemplates\Model\Mail\Message;

use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Mail\Address;
use Magento\Framework\Mail\EmailMessageInterfaceFactory;
use Magento\Framework\Mail\MimeMessageInterfaceFactory;
use Magento\Framework\Mail\MimePartInterfaceFactory;
use Magento\Framework\Mail\Template\SenderResolverInterface;
use Magento\Framework\Mail\TransportInterfaceFactory;
use Magento\Sales\Api\CreditmemoRepositoryInterface;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\ShipmentRepositoryInterface;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

class Resend
{
    public function __construct(
        private readonly Repository $repository,
        private readonly Policy $policy,
        private readonly ScopeConfigInterface $config,
        private readonly AuthorizationInterface $access,
        private readonly OrderRepositoryInterface $orders,
        private readonly InvoiceRepositoryInterface $invoices,
        private readonly ShipmentRepositoryInterface $shipments,
        private readonly CreditmemoRepositoryInterface $creditmemos,
        private readonly SenderResolverInterface $sender,
        private readonly MimePartInterfaceFactory $parts,
        private readonly MimeMessageInterfaceFactory $bodies,
        private readonly EmailMessageInterfaceFactory $messages,
        private readonly TransportInterfaceFactory $transports,
        private readonly Emulation $emulation,
        private readonly Reissue $reissue,
        private readonly \KramKit\EmailTemplates\Model\Mail\MimeComposer $composer,
        private readonly LoggerInterface $logger,
        private readonly Providers $providers
    ) {
    }

    public function allowed(string $source): bool
    {
        $type = SalesContext::type($source);
        return $type !== null && $this->access->isAllowed('KramKit_EmailTemplates::resend')
            && $this->access->isAllowed('Magento_Sales::actions_view')
            && $this->access->isAllowed($type === 'order' ? 'Magento_Sales::email' : 'Magento_Sales::emails')
            && match ($type) {
                'invoice' => $this->access->isAllowed('Magento_Sales::sales_invoice'),
                'shipment' => $this->access->isAllowed('Magento_Sales::shipment'),
                'creditmemo' => $this->access->isAllowed('Magento_Sales::sales_creditmemo'),
                default => true,
            };
    }

    public function execute(int $id, int $author, bool $regenerate = false): array
    {
        $original = $this->repository->original($id);
        if (!$original || !$this->allowed($original['source']) || !$author
            || !in_array($original['status'], ['failed', 'submitted'], true)
        ) {
            throw new LocalizedException(__('This message is unavailable for safe resend.'));
        }
        $store = (int)$original['store_id'];
        $type = SalesContext::type($original['source']);
        if (!$this->policy->enabled($store) || !$this->policy->flag('resend', $store) || $this->policy->smtpDisabled($store)
            || !$this->config->isSetFlag('sales_email/' . $type . '/enabled', ScopeInterface::SCOPE_STORE, $store)
        ) {
            throw new LocalizedException(__('Email or safe resend is disabled for this store.'));
        }
        $order = $this->orders->get((int)$original['order_id']);
        $email = (string)$order->getCustomerEmail();
        $orderNumber = SalesContext::number((string)$order->getIncrementId());
        if (!Policy::validEmail($email)
            || !hash_equals($original['recipient_hash'], $this->policy->recipientHash($email))
            || (int)$order->getStoreId() !== $store || $orderNumber === null || $orderNumber !== $original['order_number']
        ) {
            throw new LocalizedException(__('The order or its original recipient no longer matches this delivery.'));
        }
        $entityId = (int)$original['entity_id'];
        $entity = match ($type) {
            'order' => $order,
            'invoice' => $this->invoices->get($entityId),
            'shipment' => $this->shipments->get($entityId),
            'creditmemo' => $this->creditmemos->get($entityId),
        };
        $entityNumber = SalesContext::number((string)$entity->getIncrementId());
        if ($entityNumber === null || (int)$entity->getEntityId() !== $entityId || (int)$entity->getStoreId() !== $store
            || ($type !== 'order' && (int)$entity->getOrderId() !== (int)$order->getEntityId())
        ) {
            throw new LocalizedException(__('The original sales record is unavailable for safe resend.'));
        }
        $identity = (string)$this->config->getValue('sales_email/' . $type . '/identity', ScopeInterface::SCOPE_STORE, $store);
        $sender = $this->sender->resolve($identity ?: 'general', $store);
        if ($regenerate) {
            if (!$this->policy->flag('regenerate', $store) || !$this->access->isAllowed('KramKit_EmailTemplates::orders')
                || !ctype_digit($original['template_code'])) {
                throw new LocalizedException(__('This role or store does not permit regenerating sales content.'));
            }
            $templateId = (int)($original['control_template_id'] ?? $original['template_code']);
            $rendered = $this->reissue->render($original['source'], $store, $templateId, $entityId);
            $subject = $rendered['subject'];
            $content = $rendered['html'];
        } else {
            $this->emulation->startEnvironmentEmulation($store, Area::AREA_FRONTEND, true);
            try {
                [$subject, $content] = $this->summary($type, $orderNumber, $entityNumber);
            } finally {
                $this->emulation->stopEnvironmentEmulation();
            }
        }
        $part = $this->parts->create(['content' => $content, 'type' => $regenerate ? 'text/html' : 'text/plain']);
        $message = $this->messages->create([
            'subject' => $subject, 'to' => [new Address($email, null)],
            'from' => [new Address($sender['email'], $sender['name'])],
            'body' => $this->bodies->create(['parts' => [$part]]), 'encoding' => 'utf-8',
        ]);
        if ($regenerate) {
            $mime = Message::fromMagento($message);
            $body = $mime?->body();
            if (!$body instanceof \Symfony\Component\Mime\Part\TextPart || $body->getMediaSubtype() !== 'html') {
                throw new LocalizedException(__('The transport does not support a regenerated sales message.'));
            }
            $mime->replaceBody($this->composer->compose($body, true, []));
        }
        $mime = Message::fromMagento($message);
        [$provider, $reference, $headers] = $mime ? $this->providers->headers($mime, $store) : [null, null, []];
        foreach ($headers as $name => $value) {
            $mime->addHeader($name, $value);
        }
        $transport = $this->transports->create(['message' => $message]);
        $row = array_intersect_key($original, array_flip([
            'store_id', 'order_id', 'order_number', 'entity_id', 'template_code', 'source', 'recipient_mask', 'recipient_hash',
        ]));
        try {
            $ids = $this->repository->start([$row + [
                'parent_id' => $id, 'author_id' => $author, 'status' => 'pending',
                'created_at' => time(), 'expires_at' => min((int)$original['expires_at'], time() + $this->policy->retention()),
                'provider' => $provider,
                'provider_ref' => $reference === null ? null : $this->policy->reference($reference),
            ]], []);
        } catch (DuplicateException) {
            throw new LocalizedException(__('A safe resend was already requested for this delivery.'));
        }
        $status = 'failed';
        try {
            $transport->sendMessage();
            $status = 'submitted';
        } catch (\Throwable $error) {
            $this->logger->warning('Email Studio safe resend failed.', ['error_type' => $error::class]);
            throw new LocalizedException(__('The mail transport could not submit the safe resend.'));
        } finally {
            try {
                $this->repository->finish($ids, $status);
            } catch (\Throwable $error) {
                $this->logger->warning('Safe resend status could not be saved.', ['error_type' => $error::class]);
            }
        }
        return ['delivery_id' => $ids[0], 'status' => $status];
    }

    private function summary(string $type, string $order, string $entity): array
    {
        [$subject, $text] = match ($type) {
            'invoice' => [__('Invoice %1', $entity), __('Invoice %1 was issued for order %2.', $entity, $order)],
            'shipment' => [__('Shipment %1', $entity), __('Shipment %1 was created for order %2.', $entity, $order)],
            'creditmemo' => [__('Credit memo %1', $entity), __('Credit memo %1 was issued for order %2.', $entity, $order)],
            default => [__('Order %1 confirmation', $order), __('We received your order %1.', $order)],
        };
        return [(string)$subject, $text . "\n\n" . __('Please contact our store if you need more information.')];
    }
}
