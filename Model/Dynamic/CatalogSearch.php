<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Dynamic;

use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as Categories;
use Magento\Catalog\Model\ResourceModel\Category\Collection as CategoryCollection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as Products;
use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Customer\Model\ResourceModel\Group\CollectionFactory as Groups;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\UrlInterface;
use Magento\SalesRule\Model\ResourceModel\Rule\CollectionFactory as Rules;
use Magento\SalesRule\Model\ResourceModel\Rule\Collection as RuleCollection;
use Magento\SalesRule\Model\ResourceModel\Rule\DateApplier;
use Magento\SalesRule\Model\Rule;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

class CatalogSearch
{
    private const PAGE_SIZE = 12;

    public function __construct(
        private readonly Products $products,
        private readonly Categories $categories,
        private readonly Groups $groups,
        private readonly Rules $rules,
        private readonly DateApplier $ruleDates,
        private readonly TimezoneInterface $timezone,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function search(int $storeId, array $data): array
    {
        $kind = $data['kind'] ?? '';
        $query = $data['query'] ?? '';
        $page = filter_var($data['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        $store = $this->stores->getStore($storeId);
        if (!is_string($query) || mb_strlen($query) > 100 || !$page || !$store instanceof Store) {
            throw new LocalizedException(__('Use up to 100 characters and an available search page.'));
        }
        // Escape LIKE wildcards in merchant input, including a literal backslash.
        $query = '%' . addcslashes(trim($query), '\\%_') . '%';
        $collection = match ($kind) {
            'product' => $this->products($store, $query),
            'category' => $this->categories($store, $query),
            'group' => $this->groups->create()
                ->addFieldToFilter('customer_group_code', ['like' => $query])->setOrder('customer_group_code', 'ASC'),
            'rule' => $this->rules($store, $query),
            default => throw new LocalizedException(__('Choose a supported search source.')),
        };
        $collection->setPageSize(self::PAGE_SIZE)->setCurPage($page);
        $items = [];
        foreach ($collection as $item) {
            $items[] = match ($kind) {
                'product' => [
                    'value' => (string) $item->getSku(),
                    'label' => (string) $item->getName(),
                    'image' => $this->image($store, (string) $item->getData('small_image')),
                ],
                'group' => ['value' => (string) $item->getId(), 'label' => (string) $item->getCode()],
                default => ['value' => (string) $item->getId(), 'label' => (string) $item->getName()],
            };
        }
        return ['items' => $items, 'page' => $page, 'more' => $page < 100 && $page * self::PAGE_SIZE < $collection->getSize()];
    }

    private function products(Store $store, string $query): ProductCollection
    {
        return $this->products->create()->setStoreId($store->getId())->addWebsiteFilter([$store->getWebsiteId()])
            ->addAttributeToSelect(['name', 'small_image'])
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToFilter([
                ['attribute' => 'name', 'like' => $query],
                ['attribute' => 'sku', 'like' => $query],
            ])->addAttributeToSort('name')->addAttributeToSort('entity_id');
    }

    private function categories(Store $store, string $query): CategoryCollection
    {
        return $this->categories->create()->setStoreId($store->getId())->addAttributeToSelect('name')
            ->addAttributeToFilter('path', ['like' => '1/' . (int) $store->getRootCategoryId() . '/%'])
            ->addAttributeToFilter('name', ['like' => $query])->addAttributeToSort('name')->addAttributeToSort('entity_id');
    }

    private function rules(Store $store, string $query): RuleCollection
    {
        $today = $this->timezone->scopeDate($store)->format('Y-m-d');
        $collection = $this->rules->create()->addWebsiteFilter((int) $store->getWebsiteId())
            ->addFieldToFilter('main_table.name', ['like' => $query])
            ->addFieldToFilter('main_table.is_active', 1)
            ->addFieldToFilter('main_table.coupon_type', Rule::COUPON_TYPE_SPECIFIC)
            ->addFieldToFilter('main_table.use_auto_generation', 0)
            ->setOrder('main_table.name', 'ASC')->setOrder('main_table.rule_id', 'ASC');
        $this->ruleDates->applyDate($collection->getSelect(), $today);
        $collection->getSelect()
            ->where('rule_coupons.code IS NOT NULL')
            ->where('(rule_coupons.usage_limit IS NULL OR rule_coupons.usage_limit = 0'
                . ' OR rule_coupons.times_used < rule_coupons.usage_limit)')
            ->where('(rule_coupons.expiration_date IS NULL OR rule_coupons.expiration_date > ?)', gmdate('Y-m-d H:i:s'));
        return $collection;
    }

    private function image(Store $store, string $path): string
    {
        $base = $store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA);
        if ($path === '' || $path === 'no_selection' || !preg_match('~^https?://~i', $base)) {
            return '';
        }
        return rtrim($base, '/') . '/catalog/product/' . ltrim($path, '/');
    }
}
