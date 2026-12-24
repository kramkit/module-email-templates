<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Delivery;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\DuplicateException;

class Repository
{
    private const TABLE = 'kramkit_email_delivery';
    private const LINKS = 'kramkit_email_delivery_link';

    public function __construct(private readonly ResourceConnection $resource, private readonly Policy $policy)
    {
    }

    public function start(array $rows, array $links): array
    {
        $db = $this->resource->getConnection();
        $table = $this->table();
        $db->beginTransaction();
        try {
            $ids = [];
            foreach ($rows as $row) {
                $db->insert($table, $row);
                $ids[] = (int)$db->fetchOne('SELECT LAST_INSERT_ID()');
            }
            if ($links) {
                $values = [];
                foreach ($links as $link) {
                    $values[] = ['delivery_id' => $ids[0], 'token' => $link['token'],
                        'product_id' => $link['product_id'], 'campaign' => $link['campaign'],
                        'block_path' => $link['block_path'] ?? null];
                }
                $db->insertMultiple($this->links(), $values);
            }
            $db->commit();
            return $ids;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    public function finish(array $ids, string $status): void
    {
        $this->resource->getConnection()->update($this->table(), ['status' => $status], ['delivery_id IN (?)' => $ids]);
    }

    public function listing(array $filters): array
    {
        $db = $this->resource->getConnection();
        $status = new \Zend_Db_Expr('COALESCE(d.provider_status, d.status)');
        $select = $db->select()->from(['d' => $this->table()], [
            'delivery_id', 'store_id', 'order_number', 'template_code', 'source', 'recipient_mask',
            'status' => $status, 'author_id', 'parent_id', 'created_at', 'opened_at', 'clicked_at',
            'purchased_at', 'recommendation_purchase', 'resendable', 'revision', 'experiment_id', 'experiment_arm', 'provider',
        ])->joinLeft(['retry' => $this->table()], 'retry.parent_id = d.delivery_id', ['resend_id' => 'delivery_id'])
            ->where('d.expires_at > ?', time())->where('d.created_at >= ?', $this->policy->cutoff())
            ->order('d.delivery_id DESC')->limit(51);
        if (!empty($filters['before'])) {
            $select->where('d.delivery_id < ?', $filters['before']);
        }
        foreach (['store_id', 'order_number', 'recipient_hash'] as $field) {
            if (isset($filters[$field])) {
                $select->where('d.' . $field . ' = ?', $filters[$field]);
            }
        }
        if (isset($filters['template'])) {
            $select->where('d.template_code = ? OR d.source = ?', $filters['template']);
        }
        if (isset($filters['status'])) {
            $select->where($status . ' = ?', $filters['status']);
        }
        $rows = $db->fetchAll($select);
        $next = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        return ['rows' => $rows, 'next' => $next ? (int)$rows[49]['delivery_id'] : null];
    }

    public function stats(?int $store): array
    {
        $db = $this->resource->getConnection();
        $select = $db->select()->from(['d' => $this->table()], [
            'submitted' => new \Zend_Db_Expr("SUM(d.status = 'submitted' OR d.provider_status IS NOT NULL)"),
            'failed' => new \Zend_Db_Expr("SUM(d.provider_status IS NULL AND d.status = 'failed')"),
            'delivered' => new \Zend_Db_Expr("SUM(d.provider_status = 'delivered')"),
            'bounced' => new \Zend_Db_Expr("SUM(d.provider_status = 'bounced')"),
            'opened' => new \Zend_Db_Expr('COUNT(d.opened_at)'),
            'clicked' => new \Zend_Db_Expr('COUNT(d.clicked_at)'),
            'purchased' => new \Zend_Db_Expr('COUNT(d.purchased_at)'),
            'recommended' => new \Zend_Db_Expr('SUM(d.recommendation_purchase)'),
        ])->where('d.expires_at > ?', time())->where('d.created_at >= ?', $this->policy->cutoff());
        if ($store !== null) {
            $select->where('d.store_id = ?', $store);
        }
        return array_map('intval', $db->fetchRow($select) ?: []);
    }

    public function original(int $id): ?array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow($db->select()->from(['d' => $this->table()])
            ->joinLeft(['test' => $this->resource->getTableName('kramkit_email_experiment')],
                'd.experiment_id = test.experiment_id', ['control_template_id'])
            ->where('d.delivery_id = ?', $id)->where('d.parent_id IS NULL')->where('d.resendable = 1')
            ->where('d.expires_at > ?', time())->where('d.created_at >= ?', $this->policy->cutoff()));
        return $row ?: null;
    }

    public function open(int $store, string $token): void
    {
        $this->resource->getConnection()->update($this->table(), ['opened_at' => time()], [
            'store_id = ?' => $store, 'open_token = ?' => $this->policy->reference($token),
            'opened_at IS NULL', 'expires_at > ?' => time(), 'created_at >= ?' => $this->policy->cutoff(),
        ]);
    }

    public function click(int $store, string $token, int $product, string $campaign): void
    {
        $db = $this->resource->getConnection();
        $token = $this->policy->reference($token);
        $now = time();
        $delivery = (int)$db->fetchOne($db->select()->from(['l' => $this->links()], ['delivery_id'])
            ->join(['d' => $this->table()], 'l.delivery_id = d.delivery_id', [])
            ->where('l.token = ?', $token)->where('l.product_id = ?', $product)->where('l.campaign = ?', $campaign)
            ->where('d.store_id = ?', $store)->where('d.expires_at > ?', $now)
            ->where('d.created_at >= ?', $this->policy->cutoff()));
        if (!$delivery) {
            return;
        }
        $db->update($this->links(), ['clicked_at' => $now], ['token = ?' => $token, 'clicked_at IS NULL']);
        $db->update($this->table(), ['clicked_at' => new \Zend_Db_Expr('COALESCE(clicked_at, ' . $now . ')')], [
            'delivery_id = ?' => $delivery,
        ]);
    }

    public function attribute(int $store, string $email, int $order, array $products, bool $revenue = false): void
    {
        $db = $this->resource->getConnection();
        $now = time();
        $click = $db->fetchRow($db->select()->from(['d' => $this->table()], ['delivery_id', 'revision'])
            ->join(['l' => $this->links()], 'l.delivery_id = d.delivery_id', ['block_path'])
            ->where('d.recipient_hash = ?', $this->policy->recipientHash($email))->where('d.store_id = ?', $store)
            ->where('l.clicked_at >= ?', $now - Policy::ATTRIBUTION_LIFETIME)
            ->where('d.order_id IS NULL OR d.order_id <> ?', $order)
            ->where('d.attributed_order_id IS NULL')->where('d.status = ?', 'submitted')
            ->where('d.expires_at > ?', $now)->where('d.created_at >= ?', $this->policy->cutoff())
            ->order('l.clicked_at DESC')->order('d.delivery_id DESC')->order('l.token DESC')->limit(1));
        if (!$click) {
            return;
        }
        $delivery = (int)$click['delivery_id'];
        $recommendation = $products !== [] && $db->fetchOne($db->select()->from($this->links(), ['product_id'])
            ->where('delivery_id = ?', $delivery)->where('product_id IN (?)', $products)
            ->where('clicked_at >= ?', $now - Policy::ATTRIBUTION_LIFETIME)->limit(1));
        try {
            $db->update($this->table(), [
                'attributed_order_id' => $order,
                'purchased_at' => $now,
                'recommendation_purchase' => (int)$recommendation,
                'revenue_block' => $revenue && $click['revision'] ? $click['block_path'] : null,
            ], ['delivery_id = ?' => $delivery, 'attributed_order_id IS NULL']);
        } catch (DuplicateException) {
            // A concurrent observer already attributed this order.
        }
    }

    public function revenue(int $store, int $page): array
    {
        if (!$this->policy->enabled($store) || !$this->policy->flag('clicks', $store)
            || !$this->policy->flag('purchases', $store) || !$this->policy->flag('revenue', $store)
        ) {
            return ['rows' => [], 'next' => false, 'enabled' => false];
        }
        $db = $this->resource->getConnection();
        $dimensions = ['template_code', 'revision', 'experiment_id', 'experiment_arm', 'revenue_block'];
        $amount = 'COALESCE(o.total_paid, 0) - COALESCE(o.total_refunded, 0)';
        $query = $db->select()->from(['d' => $this->table()], $dimensions)
            ->join(['o' => $this->resource->getTableName('sales_order')], 'd.attributed_order_id = o.entity_id', [
                'currency' => 'order_currency_code', 'orders' => new \Zend_Db_Expr('COUNT(*)'),
                'revenue' => new \Zend_Db_Expr('SUM(' . $amount . ')'),
            ])->where('d.store_id = ?', $store)->where('o.store_id = ?', $store)
            ->where('d.revenue_block IS NOT NULL')->where('d.created_at >= ?', $this->policy->cutoff())
            ->where('d.expires_at > ?', time())->where($amount . ' > 0')
            ->where('o.state NOT IN (?)', ['canceled', 'holded', 'payment_review'])
            ->where('o.order_currency_code IS NOT NULL')
            ->group(array_map(static fn(string $column): string => 'd.' . $column, $dimensions))
            ->group('o.order_currency_code')->order('d.template_code')->order('d.revision')
            ->order('d.experiment_id')->order('d.experiment_arm')->order('d.revenue_block')->order('o.order_currency_code')
            ->limit(51, ($page - 1) * 50);
        $rows = $db->fetchAll($query);
        return ['rows' => array_slice($rows, 0, 50), 'next' => count($rows) > 50, 'enabled' => true];
    }

    public function provider(string $token, string $email, string $status, string $provider = 'postmark'): void
    {
        $db = $this->resource->getConnection();
        $where = [
            'provider_ref = ?' => $this->policy->reference($token),
            'recipient_hash = ?' => $this->policy->recipientHash($email),
            'expires_at > ?' => time(), 'created_at >= ?' => $this->policy->cutoff(),
        ];
        if ($provider === 'postmark') {
            $where["(provider IS NULL OR provider = ?)"] = 'postmark';
        } else {
            $where['provider = ?'] = $provider;
        }
        if ($status === 'delivered') {
            $where[] = "(provider_status IS NULL OR provider_status = 'delivered')";
        }
        $select = $db->select()->from($this->table(), ['delivery_id', 'store_id']);
        foreach ($where as $condition => $value) {
            is_int($condition) ? $select->where($value) : $select->where($condition, $value);
        }
        $row = $db->fetchRow($select);
        if ($row && $this->policy->enabled((int)$row['store_id']) && $this->policy->provider((int)$row['store_id']) === $provider) {
            $db->update($this->table(), ['provider_status' => $status], $where + ['delivery_id = ?' => $row['delivery_id']]);
        }
    }

    public function mailgunReceipt(string $token, int $expires, callable $receive): void
    {
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            $db->insert($this->resource->getTableName('kramkit_email_webhook_receipt'), [
                'token_hash' => $this->policy->reference('mailgun:' . $token), 'expires_at' => $expires,
            ]);
            $receive();
            $db->commit();
        } catch (DuplicateException) {
            $db->rollBack();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    public function prune(): void
    {
        $db = $this->resource->getConnection();
        $table = $this->table();
        do {
            $ids = $db->fetchCol($db->select()->from($table, ['delivery_id'])
                ->where('expires_at <= ?', time())->orWhere('created_at < ?', $this->policy->cutoff())->limit(1000));
            if ($ids !== []) {
                $db->delete($table, ['delivery_id IN (?)' => $ids]);
            }
        } while (count($ids) === 1000);
        $db->delete($this->resource->getTableName('kramkit_email_webhook_receipt'), ['expires_at < ?' => time()]);
    }

    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }

    private function links(): string
    {
        return $this->resource->getTableName(self::LINKS);
    }
}
