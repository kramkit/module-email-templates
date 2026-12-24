<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Sales;

use Magento\Framework\DataObject;
use Magento\Framework\UrlInterface;
use Magento\Sales\Block\Items\AbstractItems;
use Magento\Sales\Block\Order\Email\Creditmemo\Items as CreditmemoItems;
use Magento\Sales\Block\Order\Email\Invoice\Items as InvoiceItems;
use Magento\Sales\Block\Order\Email\Items as OrderItems;
use Magento\Sales\Block\Order\Email\Shipment\Items as ShipmentItems;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item as OrderItem;

/** Add opt-in details while Magento still has the exact sales row and store in context. */
final class ItemRenderer
{
    private const FIELDS = [
        'unit_price' => ['Unit price excl. tax', 'getPrice'],
        'line_total' => ['Line subtotal excl. tax', 'getRowTotal'],
        'discount' => ['Discount', 'getDiscountAmount'],
        'tax' => ['Tax', 'getTaxAmount'],
    ];

    public function afterGetItemHtml(AbstractItems $subject, string $result, DataObject $item): string
    {
        if ($subject instanceof OrderItems) {
            $kind = 'order';
        } elseif ($subject instanceof InvoiceItems) {
            $kind = 'invoice';
        } elseif ($subject instanceof ShipmentItems) {
            $kind = 'shipment';
        } elseif ($subject instanceof CreditmemoItems) {
            $kind = 'creditmemo';
        } else {
            return $result;
        }
        $payload = $subject->getData('kramkit_sales');
        if (!is_string($payload)) {
            return $result;
        }
        $settings = Settings::decode($payload);
        $options = $settings['sales']['items'] ?? [];
        $available = ['thumbnail' => true] + ($kind === 'shipment' ? [] : self::FIELDS);
        if (($settings['kind'] ?? '') !== $kind || !array_intersect_key(array_filter($options), $available)) {
            return $result;
        }
        try {
            $order = $subject->getOrder();
            if (!$order instanceof Order) {
                return $result;
            }
            $orderItem = $item instanceof OrderItem ? $item :
                (method_exists($item, 'getOrderItem') ? $item->getOrderItem() : null);
            $image = !empty($options['thumbnail']) && $orderItem instanceof OrderItem
                ? $this->thumbnail($orderItem, $order) : '';
            $amounts = [];
            if ($kind !== 'shipment' && ($orderItem instanceof OrderItem) && !$orderItem->isChildrenCalculated()) {
                foreach (self::FIELDS as $field => [, $getter]) {
                    if (!empty($options[$field]) && is_callable([$item, $getter])) {
                        $value = $item->$getter();
                        if (is_numeric($value)) {
                            $amounts[$field] = $order->formatPriceTxt((float) $value);
                        }
                    }
                }
            }
            return self::augment($result, $image, $amounts, $settings['sales']['labels'] ?? []);
        } catch (\Exception) {
            return $result;
        }
    }

    public static function augment(
        string $rows,
        string $image,
        array $amounts,
        array $labels,
        ?callable $translate = null
    ): string {
        if ($image === '' && !$amounts) {
            return $rows;
        }
        $root = Html::fragment('<table><tbody>' . $rows . '</tbody></table>');
        $name = Html::first($root, 'table > tbody > tr > .item-info > .product-name');
        if (!$name) {
            return $rows;
        }
        $doc = $name->ownerDocument;
        if ($image !== '') {
            $thumbnail = $doc->createElement('img');
            $thumbnail->setAttribute('src', $image);
            $thumbnail->setAttribute('alt', '');
            $thumbnail->setAttribute('width', '56');
            $thumbnail->setAttribute('style', 'display:block;width:56px;max-width:100%;height:auto;margin:0 0 6px;');
            $name->before($thumbnail);
        }
        $translate ??= static fn(string $phrase): string => (string) __($phrase);
        foreach (self::FIELDS as $field => [$default]) {
            if (isset($amounts[$field])) {
                $detail = $doc->createElement('div');
                $detail->setAttribute('style', 'font-size:13px;line-height:1.4;overflow-wrap:anywhere;');
                $caption = $labels['item_' . $field] ?? $translate($default);
                $detail->textContent = $caption . ': ' . $amounts[$field];
                $name->parentElement->append($detail);
            }
        }
        return Html::childHtml(Html::first($root, 'table > tbody'));
    }

    private function thumbnail(OrderItem $item, Order $order): string
    {
        try {
            $product = $item->getProduct();
            foreach (['thumbnail', 'small_image', 'image'] as $attribute) {
                $image = $product?->getData($attribute);
                if (!is_string($image) || $image === '' || $image === 'no_selection') {
                    continue;
                }
                $segments = explode('/', ltrim($image, '/'));
                if (array_intersect($segments, ['', '.', '..']) || str_contains($image, '\\')) {
                    continue;
                }
                $base = $order->getStore()->getBaseUrl(UrlInterface::URL_TYPE_MEDIA, true);
                if (!preg_match('~^https?://~i', $base)) {
                    return '';
                }
                return rtrim($base, '/') . '/catalog/product/' . implode('/', array_map('rawurlencode', $segments));
            }
        } catch (\Exception) {
            // Catalog access can fail for a historic order whose product was removed.
        }
        return '';
    }
}
