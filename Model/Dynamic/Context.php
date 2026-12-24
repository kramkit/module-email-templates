<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Dynamic;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\ShipmentInterface;

class Context
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public static function example(string $source, string $scenario = 'normal'): array
    {
        if (!str_starts_with($source, 'sales_email_')) {
            return [];
        }
        $minimal = $scenario === 'minimal';
        return [
            'customer_group' => str_contains($source, 'guest') ? '0' : '1',
            'order_total' => $minimal ? '24.00' : '29.00',
            'sku' => ['TOTE-01'], 'category' => ['4'],
            'country' => 'GB', 'currency' => 'USD', 'payment' => 'checkmo',
            'shipping' => $minimal ? '' : 'flatrate_flatrate', 'status' => 'processing', 'coupon' => '',
            'segment' => 'b2c', 'customer_type' => str_contains($source, 'guest') ? 'guest' : 'registered',
            'tracking' => !$minimal && str_starts_with($source, 'sales_email_shipment_') ? 'yes' : '',
        ];
    }

    public function facts(array $vars, string $source, array $fields, array $businessGroups): array
    {
        if (isset($vars['kk_simulation']) && is_array($vars['kk_simulation'])) {
            return array_replace(
                self::example($source, (string) ($vars['kk_scenario'] ?? 'normal')),
                Rules::overrides($vars['kk_simulation'])
            );
        }
        $facts = [];
        $order = $vars['order'] ?? null;
        if ($order instanceof OrderInterface) {
            $facts = $this->order($order, $fields, $businessGroups);
        } else {
            $customer = $vars['customer'] ?? null;
            if ($customer instanceof \Magento\Customer\Api\Data\CustomerInterface || $customer instanceof DataObject) {
                $group = $customer->getGroupId();
                if (isset($group)) {
                    $facts['customer_group'] = (string) $group;
                    if ($businessGroups) {
                        $facts['segment'] = in_array($facts['customer_group'], $businessGroups, true) ? 'b2b' : 'b2c';
                    }
                }
                $facts['customer_type'] = 'registered';
            }
        }
        if (in_array('tracking', $fields, true) && ($order instanceof OrderInterface || isset($vars['shipment']))) {
            $facts['tracking'] = $this->tracks($vars) ? 'yes' : '';
        }
        return $facts;
    }

    public function tracks(array $vars): array
    {
        $shipment = $vars['shipment'] ?? null;
        if (!$shipment instanceof ShipmentInterface) {
            return [];
        }
        $tracks = [];
        foreach ($shipment->getTracks() ?? [] as $track) {
            $number = trim((string) $track->getTrackNumber());
            if ($number !== '') {
                $tracks[] = ['number' => $number, 'carrier' => (string) $track->getCarrierCode(), 'track' => $track];
            }
        }
        return $tracks;
    }

    private function order(OrderInterface $order, array $fields, array $businessGroups): array
    {
        $address = $order instanceof \Magento\Sales\Model\Order ? $order->getShippingAddress() : null;
        $address ??= $order->getBillingAddress();
        $facts = [
            'customer_group' => $order->getCustomerGroupId(),
            'order_total' => $order->getGrandTotal(),
            'country' => $address?->getCountryId(),
            'currency' => $order->getOrderCurrencyCode(),
            'payment' => $order->getPayment()?->getMethod(),
            'shipping' => $order instanceof \Magento\Sales\Model\Order ? $order->getShippingMethod() : null,
            'status' => $order->getStatus(),
            'coupon' => $order->getCouponCode() ?? '',
            'customer_type' => $order->getCustomerIsGuest() ? 'guest' : 'registered',
        ];
        $company = $order->getExtensionAttributes();
        if ($company && is_callable([$company, 'getCompanyOrderAttributes'])) {
            $attributes = $company->getCompanyOrderAttributes();
            $facts['segment'] = $attributes && $attributes->getCompanyId() ? 'b2b' : 'b2c';
        }
        if (!isset($facts['segment']) && $businessGroups && $facts['customer_group'] !== null) {
            $facts['segment'] = in_array((string) $facts['customer_group'], $businessGroups, true) ? 'b2b' : 'b2c';
        }
        if ($order->getCustomerIsGuest()) {
            $facts['segment'] = 'b2c';
        }
        if (in_array('sku', $fields, true) || in_array('category', $fields, true)) {
            $items = $order->getItems() ?? [];
            $facts['sku'] = array_values(array_unique(array_map(static fn ($item): string => (string) $item->getSku(), $items)));
            if (in_array('category', $fields, true)) {
                $ids = array_values(array_unique(array_filter(array_map(static fn ($item): int => (int) $item->getProductId(), $items))));
                $facts['category'] = $this->categories($ids);
            }
        }
        return array_filter($facts, static fn ($value): bool => $value !== null);
    }

    private function categories(array $productIds): array
    {
        if (!$productIds) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $select = $connection->select()->distinct()->from($this->resource->getTableName('catalog_category_product'), ['category_id'])
            ->where('product_id IN (?)', $productIds);
        return array_map('strval', $connection->fetchCol($select));
    }
}
