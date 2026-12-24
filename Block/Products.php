<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Block;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\AbstractBlock;
use Magento\Framework\View\Element\Context;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Store;
use Magento\Sales\Api\Data\OrderInterface;

/** Resolve the current storefront catalog at send time. Never include a session ID. */
class Products extends AbstractBlock
{
    public function __construct(
        Context $context,
        private readonly ProductRepositoryInterface $products,
        private readonly StoreManagerInterface $stores,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- Magento render hook.
    protected function _toHtml(): string
    {
        $store = $this->stores->getStore();
        $skus = base64_decode((string)$this->getData('selection'), true);
        if (!$skus || strlen($skus) > 512 || !$store instanceof \Magento\Store\Model\Store || !$store->getId()) {
            return '';
        }
        $selection = array_slice(explode(',', $skus), 0, 6);
        $relation = (string)$this->getData('relation');
        if (in_array($relation, ['upsell', 'crosssell', 'related'], true)) {
            $linked = [];
            foreach ($selection as $seed) {
                try {
                    $product = $this->products->get(trim($seed), false, (int)$store->getId());
                    if (!$product instanceof \Magento\Catalog\Model\Product
                        || !in_array($store->getWebsiteId(), $product->getWebsiteIds())
                        || (int)$product->getStatus() !== Status::STATUS_ENABLED) {
                        continue;
                    }
                    $products = match ($relation) {
                        'upsell' => $product->getUpSellProducts(),
                        'crosssell' => $product->getCrossSellProducts(),
                        'related' => $product->getRelatedProducts(),
                    };
                    foreach ($products as $candidate) {
                        $sku = (string)$candidate->getSku();
                        if ($sku !== '' && !in_array($sku, $selection, true)) {
                            $linked[$sku] = $sku;
                        }
                        if (count($linked) >= 24) {
                            break 2;
                        }
                    }
                } catch (NoSuchEntityException) {
                    continue;
                }
            }
            $selection = array_values($linked);
        }
        $products = [];
        foreach ($selection as $sku) {
            if (count($products) >= 6) {
                break;
            }
            try {
                $product = $this->products->get(trim($sku), false, (int)$store->getId());
            } catch (NoSuchEntityException) {
                continue;
            }
            if ($product instanceof Product && self::visible($product, $store)) {
                $products[] = $product;
            }
        }
        return $this->cards($products, $store);
    }

    public function purchased(OrderInterface $order, Store $store, bool $visibleOnly = true): array
    {
        $products = [];
        foreach ($order->getItems() ?? [] as $item) {
            $id = (int) $item->getProductId();
            if (!$id || isset($products[$id]) || $item->getParentItemId()) {
                continue;
            }
            try {
                $product = $this->products->getById($id, false, (int) $store->getId());
                if ($product instanceof Product && self::visible($product, $store, $visibleOnly)) {
                    $products[$id] = $product;
                }
            } catch (NoSuchEntityException) {
                continue;
            }
            if (count($products) >= 24) {
                break;
            }
        }
        return $products;
    }

    public function recommendations(OrderInterface $order, Store $store, string $relation): string
    {
        $excluded = [];
        foreach ($order->getItems() ?? [] as $item) {
            $excluded[(int) $item->getProductId()] = true;
        }
        $recommendations = [];
        foreach ($this->purchased($order, $store, false) as $seed) {
            $links = match ($relation) {
                'order_upsell' => $seed->getUpSellProductCollection(),
                'order_crosssell' => $seed->getCrossSellProductCollection(),
                'order_related' => $seed->getRelatedProductCollection(),
            };
            $links->setStoreId($store->getId());
            $links->addWebsiteFilter([$store->getWebsiteId()]);
            $links->addAttributeToSelect(['name', 'small_image', 'status', 'visibility']);
            $links->addAttributeToFilter('status', Status::STATUS_ENABLED);
            $links->setVisibility([2, 3, 4]);
            $links->addAttributeToFilter('entity_id', ['nin' => array_keys($excluded + $recommendations)]);
            $links->setPositionOrder()->setPageSize(6 - count($recommendations));
            foreach ($links as $product) {
                $recommendations[(int) $product->getId()] = $product;
            }
            if (count($recommendations) >= 6) {
                break;
            }
        }
        return $this->cards($recommendations, $store);
    }

    private static function visible(Product $product, Store $store, bool $visibleOnly = true): bool
    {
        return (int) $product->getStatus() === Status::STATUS_ENABLED
            && (!$visibleOnly || $product->isVisibleInSiteVisibility())
            && in_array((string) $store->getWebsiteId(), array_map('strval', $product->getWebsiteIds()), true);
    }

    private function cards(array $products, Store $store): string
    {
        $items = [];
        foreach ($products as $product) {
            $url = rtrim($store->getBaseUrl(UrlInterface::URL_TYPE_LINK), '/')
                . '/catalog/product/view/id/' . (int)$product->getId() . '/';
            $image = $product->getData('small_image');
            $img = '';
            if ($image && $image !== 'no_selection') {
                $src = $store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA) . 'catalog/product/' . ltrim($image, '/');
                $img = '<img width="136" style="max-width:100%;height:auto" alt="" src="'
                    . self::directiveSafe($this->_escaper->escapeUrl($src)) . '"><br>';
            }
            $items[] = '<td align="center" width="50%" style="padding:10px;vertical-align:top"><a href="'
                . self::directiveSafe($this->_escaper->escapeUrl($url)) . '">' . $img
                . self::directiveSafe($this->_escaper->escapeHtml($product->getName())) . '</a></td>';
        }
        if (!$items) {
            return '';
        }
        $rows = array_map(fn($pair) => '<tr>' . implode('', $pair) . '</tr>', array_chunk($items, 2));
        return '<table width="100%" role="presentation">' . implode('', $rows) . '</table>';
    }

    private static function directiveSafe(string $value): string
    {
        return strtr($value, ['{' => '&#123;', '}' => '&#125;']);
    }
}
