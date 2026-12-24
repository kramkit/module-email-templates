<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Delivery;

use KramKit\EmailTemplates\Model\Library;
use KramKit\EmailTemplates\Model\Publisher;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;

class Experiments
{
    private const TABLE = 'kramkit_email_experiment';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Policy $policy,
        private readonly ScopeConfigInterface $config,
        private readonly Library $library,
        private readonly Publisher $publisher
    ) {
    }

    public function listing(int $store): array
    {
        $db = $this->resource->getConnection();
        $designs = $db->fetchAll($db->select()->from($this->resource->getTableName('kramkit_email_design'),
            ['template_id', 'source', 'name', 'published', 'assignment'])
            ->where('store_id = ?', $store)->where('deleted_at IS NULL')->where('workflow = ?', 'published')
            ->where('reviewer IS NOT NULL')->where('template_id IS NOT NULL')
            ->where('published = version')->order('template_id DESC'));
        $designs = array_values(array_filter($designs, static fn(array $design): bool => SalesContext::type($design['source']) !== null));
        foreach ($designs as &$design) {
            $design['assigned'] = $design['assignment'] !== null;
            unset($design['assignment']);
        }
        unset($design);
        $items = $db->fetchAll($db->select()->from($this->table())->where('store_id = ?', $store)
            ->order(new \Zend_Db_Expr('active_template_id IS NULL'))->order('experiment_id DESC')->limit(100));
        $ids = array_column($items, 'experiment_id');
        $totals = $ids === [] ? [] : $db->fetchAll($db->select()
            ->from($this->resource->getTableName('kramkit_email_delivery'), [
                'experiment_id', 'experiment_arm', 'submitted' => new \Zend_Db_Expr('COUNT(*)'),
                'opened' => new \Zend_Db_Expr('COUNT(opened_at)'),
                'clicked' => new \Zend_Db_Expr('COUNT(clicked_at)'),
                'purchased' => new \Zend_Db_Expr('COUNT(purchased_at)'),
            ])->where('experiment_id IN (?)', $ids)->where('status = ?', 'submitted')
            ->where('created_at >= ?', $this->policy->cutoff())->where('expires_at > ?', time())
            ->group(['experiment_id', 'experiment_arm']));
        $byArm = [];
        foreach ($totals as $total) {
            $byArm[$total['experiment_id']][$total['experiment_arm']] = $total;
        }
        foreach ($items as &$item) {
            $item['totals'] = $byArm[$item['experiment_id']] ?? [];
        }
        return ['designs' => $designs, 'experiments' => $items, 'enabled' => $this->enabled($store)];
    }

    public function start(int $store, int $control, int $variant, mixed $mode, int $split, int $author): array
    {
        if (!$this->enabled($store) || !$author || !$control || !$variant || $control === $variant || $split < 1 || $split > 50
            || !in_array($mode, ['subject', 'design', 'both'], true)) {
            throw new LocalizedException(__('Enable experiments and choose two designs, a test type and a variant split of 1% to 50%.'));
        }
        $rows = $this->designs($control, $variant);
        [$a, $b] = [$rows[$control] ?? [], $rows[$variant] ?? []];
        if (!$this->validPair($a, $b, $store)) {
            throw new LocalizedException(__('Use independently approved, unchanged publications for the same sales event and store. Assign the control and leave the variant unassigned.'));
        }
        $subject = $a['template_subject'] !== $b['template_subject'];
        $design = $a['template_text'] !== $b['template_text'];
        if (($mode !== 'design') !== $subject || ($mode !== 'subject') !== $design) {
            throw new LocalizedException(__('The published subject and design differences must match the selected test type.'));
        }
        try {
            $this->resource->getConnection()->insert($this->table(), [
                'store_id' => $store, 'control_template_id' => $control, 'variant_template_id' => $variant,
                'control_revision' => (int)$a['published'], 'variant_revision' => (int)$b['published'],
                'active_template_id' => $control, 'mode' => $mode, 'split' => $split,
                'started_by' => $author, 'started_at' => time(),
            ]);
        } catch (DuplicateException) {
            throw new LocalizedException(__('Stop the active experiment for this store and control before starting another.'));
        }
        return $this->listing($store);
    }

    public function stop(int $store, int $experiment, int $author): array
    {
        $this->resource->getConnection()->update($this->table(), [
            'active_template_id' => null, 'stopped_by' => $author, 'stopped_at' => time(),
        ], ['experiment_id = ?' => $experiment, 'store_id = ?' => $store, 'active_template_id IS NOT NULL']);
        return $this->listing($store);
    }

    public function choose(int $store, int $template, string $recipientHash): ?array
    {
        if (!$this->enabled($store)) {
            return null;
        }
        $db = $this->resource->getConnection();
        $test = $db->fetchRow($db->select()->from($this->table())->where('store_id = ?', $store)
            ->where('active_template_id = ?', $template));
        if (!$test) {
            return null;
        }
        $variant = (int)$test['variant_template_id'];
        $rows = $this->designs($template, $variant);
        [$a, $b] = [$rows[$template] ?? [], $rows[$variant] ?? []];
        if ((int)($a['published'] ?? 0) !== (int)$test['control_revision']
            || (int)($b['published'] ?? 0) !== (int)$test['variant_revision'] || !$this->validPair($a, $b, $store)) {
            return null;
        }
        $test['arm'] = self::arm((int)$test['experiment_id'], $recipientHash, (int)$test['split']);
        $test['template'] = $test['arm'] === 'B' ? $b : $a;
        return $test;
    }

    public static function arm(int $experiment, string $recipientHash, int $split): string
    {
        $sample = hexdec(substr(hash('sha256', $experiment . ':' . $recipientHash), 0, 7));
        return $sample % 100 < $split ? 'B' : 'A';
    }

    private function enabled(int $store): bool
    {
        return $this->policy->enabled($store) && $this->policy->flag('experiments', $store);
    }

    private function designs(int $control, int $variant): array
    {
        $db = $this->resource->getConnection();
        $design = $this->resource->getTableName('kramkit_email_design');
        return $db->fetchAssoc($db->select()->from(['d' => $design], [
            'template_id', 'source', 'store_id', 'published', 'fingerprint', 'delivery', 'assignment', 'document',
        ])->join(['t' => $this->resource->getTableName('email_template')], 't.template_id = d.template_id',
            ['template_subject', 'template_text', 'template_styles', 'orig_template_code', 'template_type'])
            ->where('d.template_id IN (?)', [$control, $variant])->where('d.deleted_at IS NULL')
            ->where('d.workflow = ?', 'published')->where('d.published = d.version')->where('d.reviewer > 0'));
    }

    private function validPair(array $a, array $b, int $store): bool
    {
        if (!$a || !$b || $a['source'] !== $b['source'] || !SalesContext::type($a['source'])
            || (int)$a['store_id'] !== $store || (int)$b['store_id'] !== $store || !$a['assignment'] || $b['assignment']
            || !$a['delivery'] || $a['delivery'] !== $b['delivery']
        ) {
            return false;
        }
        $path = $this->library->all()[$a['source']]['path'] ?? '';
        if ($path === '' || (string)$this->config->getValue($path, ScopeInterface::SCOPE_STORE, $store)
            !== (string)$a['template_id']
        ) {
            return false;
        }
        $native = static function (array $row): array {
            $document = json_decode($row['document'], true, 56, JSON_THROW_ON_ERROR);
            $blocks = $document['design']['blocks'] ?? [];
            return array_values(array_filter($blocks, static fn(array $block): bool => $block['type'] === 'native'));
        };
        $control = $native($a);
        return count($control) === 1 && $control === $native($b)
            && $this->publisher->matchesPublished((int)$a['template_id'], $a['fingerprint'])
            && $this->publisher->matchesPublished((int)$b['template_id'], $b['fingerprint']);
    }

    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
