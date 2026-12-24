<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Dynamic;

use KramKit\EmailTemplates\Block\Products;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\UrlInterface;
use Magento\Review\Model\ResourceModel\Review\CollectionFactory as ReviewCollection;
use Magento\Review\Model\Review;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\StatusFactory;
use Magento\Sales\Model\ResourceModel\Order\Status\History\CollectionFactory as HistoryCollection;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Commerce
{
    public const ORDER_RELATIONS = ['order_related', 'order_upsell', 'order_crosssell'];
    public const CONTENT = '<!--kk-commerce-content-->';
    private const MARKER = '~<!--kk-commerce:([A-Za-z0-9+/=]{1,384})-->(.*?)<!--/kk-commerce-->~s';

    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Products $products,
        private readonly Coupons $coupons,
        private readonly ReviewCollection $reviews,
        private readonly HistoryCollection $history,
        private readonly StatusFactory $statuses,
        private readonly TimezoneInterface $timezone,
        private readonly ScopeConfigInterface $config,
        private readonly LoggerInterface $logger
    ) {
    }

    public static function slot(array $block, string $row, bool $interactive = false): string
    {
        if (!str_contains($row, self::CONTENT)) {
            return $row;
        }
        $data = ['type' => $block['type'], 'interactive' => $interactive];
        switch ($block['type']) {
            case 'coupon':
                $data['rule_id'] = $block['rule_id'] ?? 0;
                break;
            case 'review':
                $data['review_mode'] = $block['review_mode'] ?? 'request';
                break;
            case 'products':
                $data['relation'] = $block['relation'];
                break;
        }
        return '<!--kk-commerce:' . base64_encode(json_encode($data, JSON_THROW_ON_ERROR)) . '-->'
            . $row . '<!--/kk-commerce-->';
    }

    public function render(string $content, int $storeId, array $vars): string
    {
        if (!str_contains($content, '<!--kk-commerce:')) {
            return $content;
        }
        $cache = [];
        return preg_replace_callback(self::MARKER, function (array $match) use ($storeId, $vars, &$cache): string {
            $block = json_decode((string) base64_decode($match[1], true), true, 4);
            if (!is_array($block)) {
                return '';
            }
            if (!array_key_exists($match[1], $cache)) {
                try {
                    $cache[$match[1]] = $this->fragment($block, $storeId, $vars);
                } catch (\Throwable $error) {
                    $this->logger->warning('Email Studio could not render optional commerce content.', [
                        'exception_type' => $error::class,
                    ]);
                    $cache[$match[1]] = '';
                }
            }
            $fragment = $cache[$match[1]];
            if ($fragment === '' && ($block['interactive'] ?? false)) {
                $fragment = '<p>' . self::text((string) __('No content for this preview.')) . '</p>';
            }
            return $fragment === '' ? '' : str_replace(self::CONTENT, $fragment, $match[2]);
        }, $content) ?? $content;
    }

    private function fragment(array $block, int $storeId, array $vars): string
    {
        if (isset($vars['kk_simulation'])) {
            return self::sample($block, (string) ($vars['kk_scenario'] ?? 'normal'));
        }
        $store = $this->stores->getStore($storeId);
        if (!$store instanceof Store || !$storeId) {
            return '';
        }
        $order = $vars['order'] ?? null;
        if ($order instanceof OrderInterface && (int) $order->getStoreId() !== $storeId) {
            return '';
        }
        $type = $block['type'] ?? '';
        if ($type === 'coupon') {
            $customer = $vars['customer'] ?? null;
            if ($order instanceof OrderInterface) {
                $group = $order->getCustomerGroupId();
                $id = $order->getCustomerIsGuest() ? 0 : (int) $order->getCustomerId();
            } elseif ($customer instanceof CustomerInterface) {
                $group = $customer->getGroupId();
                $id = (int) $customer->getId();
            } else {
                return '';
            }
            $code = $group === null ? '' : $this->coupons->code((int) ($block['rule_id'] ?? 0), $store, (int) $group, $id);
            if ($code !== '' && !empty($vars['kk_sales_preview'])) {
                $code = 'EXAMPLE-OFFER';
            }
            return $code === '' ? '' : '<p><strong>' . self::text($code) . '</strong></p>';
        }
        if (!$order instanceof OrderInterface || !$order->getEntityId()) {
            return '';
        }
        return match ($type) {
            'timeline' => $this->timeline($order, $store),
            'review' => $this->review($order, $store, $block['review_mode'] ?? 'request'),
            'products' => in_array($block['relation'] ?? '', self::ORDER_RELATIONS, true)
                ? $this->products->recommendations($order, $store, $block['relation']) : '',
            default => '',
        };
    }

    private function timeline(OrderInterface $order, Store $store): string
    {
        $current = $order instanceof Order
            ? (string) $order->getFrontendStatusLabel()
            : $this->status((string) $order->getStatus(), $store);
        $history = $this->history->create()
            ->addFieldToFilter('parent_id', (int) $order->getEntityId())
            ->addFieldToFilter('is_visible_on_front', 1)
            ->setOrder('created_at', 'DESC')
            ->setOrder('entity_id', 'DESC')
            ->setPageSize(20);
        $rows = [];
        $previous = null;
        foreach ($history as $entry) {
            $status = (string) $entry->getStatus();
            $date = (string) $entry->getCreatedAt();
            if ($status === '' || $date === '' || $status === $previous) {
                continue;
            }
            $previous = $status;
            $label = $this->status($status, $store);
            if ($label !== '') {
                $rows[] = '<li>' . self::text($label) . ' · ' . self::text($this->timezone->formatDateTime(
                    new \DateTimeImmutable($date, new \DateTimeZone('UTC')),
                    \IntlDateFormatter::MEDIUM,
                    \IntlDateFormatter::SHORT,
                    (string) $store->getConfig('general/locale/code'),
                    (string) $store->getConfig('general/locale/timezone')
                )) . '</li>';
            }
        }
        return ($current === '' ? '' : '<p><strong>' . self::text($current) . '</strong></p>')
            . ($rows ? '<ol>' . implode('', $rows) . '</ol>' : '');
    }

    private function status(string $status, Store $store): string
    {
        if ($status === '') {
            return '';
        }
        $model = $this->statuses->create()->load($status);
        return $model->getStatus() ? (string) $model->getStoreLabel($store) : '';
    }

    private function review(OrderInterface $order, Store $store, string $mode): string
    {
        if (!$this->config->isSetFlag('catalog/review/active', ScopeInterface::SCOPE_STORE, $store->getId())
            || ($mode === 'request' && $order->getCustomerIsGuest() && !$this->config->isSetFlag(
                'catalog/review/allow_guest', ScopeInterface::SCOPE_STORE, $store->getId()
            ))
        ) {
            return '';
        }
        $items = [];
        $base = rtrim($store->getBaseUrl(UrlInterface::URL_TYPE_LINK), '/');
        foreach (array_slice($this->products->purchased($order, $store), 0, 6, true) as $id => $product) {
            $name = self::text((string) $product->getName());
            if ($mode === 'request') {
                $url = $base . '/review/product/list/id/' . $id . '/#review-form';
                $items[] = '<li><a href="' . self::text($url) . '">' . $name . '</a></li>';
                continue;
            }
            $review = $this->reviews->create()->addStoreFilter($store->getId())->addEntityFilter('product', $id)
                ->addStatusFilter(Review::STATUS_APPROVED)->setDateOrder()->setPageSize(1)->getFirstItem();
            if ($review instanceof Review && $review->getId()) {
                $url = $base . '/review/product/view/id/' . (int) $review->getId() . '/';
                return '<p><a href="' . self::text($url) . '">' . $name . '</a></p><blockquote><strong>'
                    . self::text((string) $review->getData('title')) . '</strong><br>'
                    . self::text(mb_strimwidth((string) $review->getData('detail'), 0, 320, '…')) . '</blockquote>';
            }
        }
        return $items ? '<ul>' . implode('', $items) . '</ul>' : '';
    }

    private static function sample(array $block, string $scenario): string
    {
        if ($scenario === 'minimal') {
            return '';
        }
        return match ($block['type'] ?? '') {
            'coupon' => empty($block['rule_id']) ? '' : '<p><strong>EXAMPLE-OFFER</strong></p>',
            'timeline' => '<p><strong>' . self::text((string) __('Processing')) . '</strong></p><ol><li>'
                . self::text((string) __('Pending')) . ' · Feb 18, 2026</li></ol>',
            'review' => ($block['review_mode'] ?? 'request') === 'excerpt'
                ? '<blockquote>' . self::text((string) __('A sturdy bag with plenty of room.')) . '</blockquote>'
                : '<ul><li><a href="https://example.com/preview/review">Canvas tote</a></li></ul>',
            'products' => '<table width="100%" role="presentation"><tr><td>Canvas pouch</td><td>Travel organizer</td></tr></table>',
            default => '',
        };
    }

    private static function text(string $value): string
    {
        return strtr(htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), ['{' => '&#123;', '}' => '&#125;']);
    }
}
