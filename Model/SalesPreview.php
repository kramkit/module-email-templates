<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model;

use Magento\Email\Model\TemplateFactory;
use Magento\Framework\App\Area;
use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Api\ShipmentRepositoryInterface;
use Magento\Sales\Api\CreditmemoRepositoryInterface;
use Magento\Sales\Model\Order\Address\Renderer as AddressRenderer;

/** Renders an explicitly selected sales document without sending an email. */
class SalesPreview
{
    public function __construct(
        private readonly OrderRepositoryInterface $orders,
        private readonly InvoiceRepositoryInterface $invoices,
        private readonly ShipmentRepositoryInterface $shipments,
        private readonly CreditmemoRepositoryInterface $creditmemos,
        private readonly AddressRenderer $addresses,
        private readonly PaymentHelper $payments,
        private readonly TemplateFactory $templates
    ) {
    }

    public function render(string $source, int $storeId, int $entityId, string $html, string $subject, bool $preview = true): array
    {
        if (
            $storeId <= 0 || $entityId <= 0 || !preg_match(
                '/^sales_email_(order|invoice|shipment|creditmemo)_(guest_)?template$/D',
                $source,
                $match
            )
        ) {
            throw new LocalizedException(__('The selected sales document cannot be previewed.'));
        }
        try {
            $kind = $match[1];
            $document = match ($kind) {
                'order' => $this->orders->get($entityId),
                'invoice' => $this->invoices->get($entityId),
                'shipment' => $this->shipments->get($entityId),
                'creditmemo' => $this->creditmemos->get($entityId),
            };
            $order = $kind === 'order' ? $document : $this->orders->get((int) $document->getOrderId());
            if (
                !$order instanceof \Magento\Sales\Model\Order || (int) $order->getEntityId() <= 0 || (int) $order->getStoreId() !== $storeId
                || (bool) $order->getCustomerIsGuest() !== !empty($match[2])
                || ($kind !== 'order' && (int) $document->getOrderId() !== (int) $order->getEntityId())
                || ($kind !== 'order' && (int) $document->getStoreId() !== $storeId)
            ) {
                throw new \RuntimeException();
            }
            $billing = $order->getBillingAddress();
            $shipping = $order->getShippingAddress();
            $vars = [
                'kk_sales_preview' => $preview,
                'order' => $order,
                'order_id' => $order->getEntityId(),
                'billing' => $billing,
                'payment_html' => $this->payments->getInfoBlockHtml($order->getPayment(), $storeId),
                'store' => $order->getStore(),
                'formattedShippingAddress' => $shipping ? $this->addresses->format($shipping, 'html') : null,
                'formattedBillingAddress' => $billing ? $this->addresses->format($billing, 'html') : null,
                'created_at_formatted' => $order->getCreatedAtFormatted(2),
                'order_data' => [
                    'customer_name' => $order->getCustomerName(),
                    'is_not_virtual' => $order->getIsNotVirtual(),
                    'email_customer_note' => $order->getEmailCustomerNote(),
                    'frontend_status_label' => $order->getFrontendStatusLabel(),
                ],
            ];
            if ($kind !== 'order') {
                $vars[$kind] = $document;
                $vars[$kind . '_id'] = $document->getEntityId();
                $vars['comment'] = $document->getCustomerNoteNotify() ? $document->getCustomerNote() : '';
            }
            $template = $this->templates->create();
            $template->setDesignConfig(['area' => Area::AREA_FRONTEND, 'store' => $storeId]);
            $template->setTemplateType(\Magento\Framework\Mail\TemplateInterface::TYPE_HTML);
            $template->setTemplateText($html);
            $template->setTemplateSubject($subject);
            return [
                'html' => $template->getProcessedTemplate($vars),
                'subject' => $template->getProcessedTemplateSubject($vars),
            ];
        } catch (\Throwable $exception) {
            throw new LocalizedException(__('The selected sales document cannot be previewed.'));
        }
    }
}
