<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Mail;

use KramKit\EmailTemplates\Model\AssetStorage;
use KramKit\EmailTemplates\Model\PublicationLookup;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Mail\EmailMessageInterface;
use Magento\Sales\Api\CreditmemoRepositoryInterface;
use Magento\Sales\Api\Data\CreditmemoInterface;
use Magento\Sales\Api\Data\InvoiceInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\ShipmentInterface;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Api\ShipmentRepositoryInterface;
use Magento\Sales\Model\Order\Pdf\CreditmemoFactory;
use Magento\Sales\Model\Order\Pdf\InvoiceFactory;
use Magento\Sales\Model\Order\Pdf\ShipmentFactory;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\TextPart;

class Enhancer
{
    public function __construct(
        private readonly PublicationLookup $lookup,
        private readonly AssetStorage $assets,
        private readonly InvoiceRepositoryInterface $invoices,
        private readonly ShipmentRepositoryInterface $shipments,
        private readonly CreditmemoRepositoryInterface $creditmemos,
        private readonly InvoiceFactory $invoicePdf,
        private readonly ShipmentFactory $shipmentPdf,
        private readonly CreditmemoFactory $creditmemoPdf,
        private readonly MimeComposer $composer,
        private readonly AttachmentRules $rules,
        private readonly ScopeConfigInterface $config
    ) {
    }

    public function apply($message, array $state): void
    {
        $id = $state['id'] ?? null;
        $store = $state['options']['store'] ?? null;
        if ($store instanceof StoreInterface) {
            $store = $store->getId();
        }
        if (
            !$message instanceof EmailMessageInterface
            || $this->positiveId($id) === null || $this->positiveId($store) === null
        ) {
            return;
        }
        $publication = $this->lookup->find((int)$id);
        if (!$publication || ((int)$publication['store_id'] !== 0 && (int)$publication['store_id'] !== (int)$store)) {
            return;
        }
        $mime = Message::fromMagento($message);
        $body = $mime?->body();
        if (!$body instanceof TextPart || $body->getMediaSubtype() !== 'html') {
            return;
        }
        $attachments = $this->attachments($publication, $state['vars'] ?? [], (int)$store);
        if ($attachments || !empty($publication['plain'])) {
            $mime->replaceBody($this->composer->compose($body, !empty($publication['plain']), $attachments));
        }
    }

    private function attachments(array $publication, mixed $vars, int $store): array
    {
        if (!$this->config->isSetFlag(AttachmentFormats::CONFIG_ENABLED)) {
            return [];
        }
        $formats = explode(',', (string)$this->config->getValue(
            AttachmentFormats::CONFIG_FORMATS,
            ScopeInterface::SCOPE_STORE,
            $store
        ));

        $source = $publication['source'];
        $mail = $this->rules->normalize($publication, $source, false);
        if ($mail['attachments'] === []) {
            return [];
        }
        $vars = is_array($vars) ? $vars : [];
        $order = $this->matchingOrder($vars, $store);
        $type = AttachmentRules::salesType($source);
        if ($order && $type !== null && $this->matchingEntityId($type, $vars, $order, $store) === null) {
            $order = null;
        }
        $attachments = [];
        $bytes = 0;
        $sales = null;

        foreach ($mail['attachments'] as $rule) {
            $filename = $rule['filename'];
            $format = $rule['type'] === 'sales' ? 'pdf' : AttachmentFormats::format($filename);
            if (!$rule['enabled'] || !in_array($format, $formats, true) || !AttachmentRules::matches($rule, $order)) {
                continue;
            }
            if ($rule['type'] === 'sales') {
                if ($order === null || $type === null) {
                    continue;
                }
                $sales ??= $this->salesPdf($type, $vars, $order, $store);
                if ($sales === []) {
                    continue;
                }
                [$data, $incrementId, $orderIncrementId] = $sales;
                $filename = AttachmentRules::salesFilename($filename, $incrementId, $orderIncrementId);
            } else {
                $data = $this->assets->attachment($rule['file'], $filename);
            }
            $bytes += strlen($data);
            if ($bytes > AttachmentFormats::MAX_MESSAGE_BYTES) {
                throw new LocalizedException(__('Keep the combined attachments within 8 MB.'));
            }
            $attachments[] = new DataPart($data, $filename, AttachmentFormats::mime($filename));
        }
        return $attachments;
    }

    private function matchingOrder(array $vars, int $store): ?OrderInterface
    {
        $order = $vars['order'] ?? null;
        if (!$order instanceof OrderInterface || $this->positiveId($order->getStoreId()) !== $store) {
            return null;
        }
        $orderId = $this->positiveId($order->getEntityId());
        return $orderId !== null && $this->matchesOptionalId($vars, 'order_id', $orderId) ? $order : null;
    }

    private function matchingEntityId(string $type, array $vars, OrderInterface $order, int $store): ?int
    {
        $candidate = $vars[$type] ?? null;
        $expectedType = match ($type) {
            'invoice' => InvoiceInterface::class,
            'shipment' => ShipmentInterface::class,
            'creditmemo' => CreditmemoInterface::class,
        };
        if (
            !$candidate instanceof $expectedType
            || $this->positiveId($candidate->getOrderId()) !== (int)$order->getEntityId()
            || $this->positiveId($candidate->getStoreId()) !== $store
        ) {
            return null;
        }
        $id = $this->positiveId($candidate->getEntityId());
        return $id !== null && $this->matchesOptionalId($vars, $type . '_id', $id) ? $id : null;
    }

    private function salesPdf(string $type, array $vars, OrderInterface $order, int $store): array
    {
        $id = $this->matchingEntityId($type, $vars, $order, $store);
        if ($id === null) {
            return [];
        }
        try {
            $repository = match ($type) {
                'invoice' => $this->invoices,
                'shipment' => $this->shipments,
                'creditmemo' => $this->creditmemos,
            };
            $entity = $repository->get($id);
            if (
                !method_exists($entity, 'getOrder') || $this->positiveId($entity->getEntityId()) !== $id
                || $this->positiveId($entity->getOrderId()) !== (int)$order->getEntityId()
                || $this->positiveId($entity->getStoreId()) !== $store
            ) {
                return [];
            }
            $persistedOrder = $entity->getOrder();
            if (
                !$persistedOrder instanceof OrderInterface
                || $this->positiveId($persistedOrder->getEntityId()) !== (int)$order->getEntityId()
                || $this->positiveId($persistedOrder->getStoreId()) !== $store
            ) {
                return [];
            }

            $generator = match ($type) {
                'invoice' => $this->invoicePdf,
                'shipment' => $this->shipmentPdf,
                'creditmemo' => $this->creditmemoPdf,
            };
            $data = $generator->create()->getPdf([$entity])->render();
            if (!str_starts_with($data, '%PDF-')) {
                throw new LocalizedException(__('Magento could not generate a valid sales PDF.'));
            }
            return [$data, (string)$entity->getIncrementId(), (string)$persistedOrder->getIncrementId()];
        } catch (NoSuchEntityException) {
            return [];
        }
    }

    private function positiveId(mixed $value): ?int
    {
        if ((!is_int($value) && !is_string($value)) || !ctype_digit((string)$value)) {
            return null;
        }
        $id = (int)$value;
        return $id > 0 && (string)$id === ltrim((string)$value, '0') ? $id : null;
    }

    private function matchesOptionalId(array $vars, string $key, int $id): bool
    {
        return !array_key_exists($key, $vars) || $this->positiveId($vars[$key]) === $id;
    }
}
