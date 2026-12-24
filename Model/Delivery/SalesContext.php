<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Delivery;

use KramKit\EmailTemplates\Model\PublicationLookup;
use KramKit\EmailTemplates\Model\Publisher;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Sales\Api\Data\CreditmemoInterface;
use Magento\Sales\Api\Data\InvoiceInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\ShipmentInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Api\Data\StoreInterface;

class SalesContext
{
    public const TYPES = ['order', 'invoice', 'shipment', 'creditmemo'];

    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly PublicationLookup $publications,
        private readonly Publisher $publisher
    ) {
    }

    public function store(array $state): int
    {
        $store = $state['options']['store'] ?? null;
        return $this->id($store instanceof StoreInterface ? $store->getId() : $store);
    }

    public function describe(array $state, string $template, int $store): array
    {
        $vars = $state['vars'] ?? [];
        $order = $vars['order'] ?? null;
        if (!$order instanceof OrderInterface || $this->id($order->getStoreId()) !== $store
            || !$this->id($order->getEntityId())
        ) {
            $order = null;
        }
        $publication = ctype_digit($template) ? $this->publications->find((int)$template) : null;
        $published = $publication && in_array((int)$publication['store_id'], [0, $store], true);
        $source = $published ? $publication['source'] : $template;
        $type = self::type($source);
        if (!$published && ctype_digit($template) && $order) {
            $guest = $order->getCustomerIsGuest() ? 'guest_template' : 'template';
            foreach (self::TYPES as $candidate) {
                if ($this->entity($candidate, $vars, $order) &&
                    (string)$this->config->getValue('sales_email/' . $candidate . '/' . $guest,
                        ScopeInterface::SCOPE_STORE, $store) === $template
                ) {
                    if ($type !== null) {
                        $type = null; // An uploaded template can be assigned to several events.
                        break;
                    }
                    $type = $candidate;
                }
            }
            if ($type !== null) {
                $source = 'sales_email_' . $type . '_' . $guest;
            }
        }
        $entity = $type && $order ? $this->entity($type, $vars, $order) : null;
        $orderNumber = $order ? self::number((string)$order->getIncrementId()) : null;
        return [
            'published' => (bool)$published,
            'revision' => $published && !empty($publication['revision'])
                && $this->publisher->matchesPublished((int)$template, $publication['fingerprint'])
                ? $publication['revision'] : null,
            'email' => $entity ? (string)$order->getCustomerEmail() : '',
            'source' => $source,
            'order_id' => $order ? (int)$order->getEntityId() : null,
            'order_number' => $orderNumber,
            'entity_id' => $entity ? (int)$entity->getEntityId() : null,
        ];
    }

    public static function type(string $source): ?string
    {
        return preg_match('/^sales_email_(order|invoice|shipment|creditmemo)_(?:guest_)?template$/D', $source, $match)
            ? $match[1] : null;
    }

    public static function number(string $value): ?string
    {
        return preg_match('/^[a-zA-Z0-9._-]{1,50}$/D', $value) ? $value : null;
    }

    private function entity(string $type, array $vars, OrderInterface $order): ?object
    {
        if ($type === 'order') {
            return !isset($vars['invoice']) && !isset($vars['shipment']) && !isset($vars['creditmemo']) ? $order : null;
        }
        $expected = match ($type) {
            'invoice' => InvoiceInterface::class,
            'shipment' => ShipmentInterface::class,
            'creditmemo' => CreditmemoInterface::class,
        };
        $entity = $vars[$type] ?? null;
        return $entity instanceof $expected && $this->id($entity->getEntityId())
            && (int)$entity->getOrderId() === (int)$order->getEntityId()
            && (int)$entity->getStoreId() === (int)$order->getStoreId() ? $entity : null;
    }

    private function id(mixed $value): int
    {
        return (is_int($value) || is_string($value)) && ctype_digit((string)$value) ? max(0, (int)$value) : 0;
    }
}
