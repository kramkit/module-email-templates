<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Dynamic;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order\Config;

class RecordSearch
{
    private const PAGE = 25;

    public function __construct(private readonly ResourceConnection $resource, private readonly Config $config)
    {
    }

    public function search(string $event, int $storeId, array $filters): array
    {
        if ($storeId <= 0 || !preg_match('/^sales_email_(order|invoice|shipment|creditmemo)_(guest_)?template$/D', $event, $match)) {
            throw new LocalizedException(__('Choose a sales event and store view to find a preview record.'));
        }
        $kind = $match[1];
        $connection = $this->resource->getConnection();
        $order = $this->resource->getTableName('sales_order');
        $table = $this->resource->getTableName('sales_' . $kind);
        $alias = $kind === 'order' ? 'sale' : 'doc';
        $select = $connection->select()->from([$alias => $table], ['entity_id', 'increment_id', 'created_at']);
        if ($kind === 'order') {
            $select->columns(['order_increment' => 'sale.increment_id', 'status' => 'sale.status']);
        } else {
            $select->joinInner(['sale' => $order], 'sale.entity_id = doc.order_id', ['order_increment' => 'increment_id', 'status']);
            $select->where('doc.store_id = ?', $storeId);
        }
        $select->where('sale.store_id = ?', $storeId)->where('sale.customer_is_guest = ?', (int) !empty($match[2]));
        $increment = self::input($filters['increment'] ?? '', 64);
        if ($increment !== '') {
            $prefix = strtr($increment, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $select->where($alias . ".increment_id LIKE ? ESCAPE '!'", $prefix);
        }
        $entity = self::input($filters['entity'] ?? '', 10);
        if ($entity !== '') {
            if (!ctype_digit($entity) || (int)$entity <= 0) {
                throw new LocalizedException(__('Enter a positive document ID.'));
            }
            $select->where($alias . '.entity_id = ?', (int)$entity);
        }
        $orderNumber = self::input($filters['order_number'] ?? '', 64);
        if ($orderNumber !== '') {
            $select->where('sale.increment_id = ?', $orderNumber);
        }
        $email = self::input($filters['email'] ?? '', 254);
        if ($email !== '') {
            if (!preg_match('/^[^\s@]+@[^\s@]+$/uD', $email)) {
                throw new LocalizedException(__('Enter the complete customer email address.'));
            }
            $select->where('sale.customer_email = ?', $email);
        }
        $status = self::input($filters['status'] ?? '', 32);
        $statuses = $this->config->getStatuses();
        if ($status !== '') {
            if (!isset($statuses[$status])) {
                throw new LocalizedException(__('Choose an available order status.'));
            }
            $select->where('sale.status = ?', $status);
        }
        $from = self::date($filters['from'] ?? '');
        $to = self::date($filters['to'] ?? '');
        if ($from && $to && $from > $to) {
            throw new LocalizedException(__('Enter a date range with the start on or before the end.'));
        }
        if ($from) {
            $select->where($alias . '.created_at >= ?', $from->format('Y-m-d 00:00:00'));
        }
        if ($to) {
            $select->where($alias . '.created_at < ?', $to->modify('+1 day')->format('Y-m-d 00:00:00'));
        }
        $page = filter_var($filters['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if ($page === false) {
            throw new LocalizedException(__('Refine the filters to find an older record.'));
        }
        $results = $connection->fetchAll($select->order($alias . '.entity_id DESC')->limit(self::PAGE + 1, ($page - 1) * self::PAGE));
        return ['records' => array_slice($results, 0, self::PAGE), 'statuses' => $statuses,
            'more' => $page < 100 && count($results) > self::PAGE, 'page' => $page, 'kind' => $kind, 'guest' => !empty($match[2])];
    }

    private static function input(mixed $value, int $limit): string
    {
        if (!is_string($value) || mb_strlen($value) > $limit || preg_match('/[{}<>\p{Cc}]/u', $value)) {
            throw new LocalizedException(__('Check the preview record filters.'));
        }
        return trim($value);
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        $value = self::input($value, 10);
        if ($value === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d') !== $value || $value < '1900-01-01' || $value > '9999-12-30') {
            throw new LocalizedException(__('Use a valid calendar date.'));
        }
        return $date;
    }
}
