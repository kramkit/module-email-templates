<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

class Workspace
{
    private const DESIGN = 'kramkit_email_design';
    private const REVISION = 'kramkit_email_revision';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Composition $composition,
        private readonly Publisher $publisher,
        private readonly TypeListInterface $cache,
        private readonly ReinitableConfigInterface $config
    ) {
    }

    public function listing(bool $trash = false): array
    {
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll($db->select()->from($this->resource->getTableName(self::DESIGN), [
            'design_id', 'name', 'source', 'store_id', 'scope', 'version', 'template_id',
            'published', 'assignment', 'updated_at', 'workflow', 'reviewer', 'scheduled_at', 'requires_review',
        ])->where($trash ? 'deleted_at IS NOT NULL' : 'deleted_at IS NULL')->order(['updated_at DESC', 'design_id DESC']));
        return array_map($this->summary(...), $rows);
    }

    /** Return IDs only. Reading copy is an explicit action, separate from loading the library. */
    public function searchText(string $term): array
    {
        $term = trim($term);
        if ($term === '' || mb_strlen($term) > 120) {
            throw new LocalizedException(__('Enter a search term of up to 120 characters.'));
        }
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::DESIGN);
        $matches = [];
        $cursor = 0;
        $last = (int)$db->fetchOne($db->select()->from($table, ['MAX(design_id)']));
        while ($cursor < $last) {
            $page = $db->fetchAll($db->select()->from($table, ['design_id', 'document'])
                ->where('deleted_at IS NULL')->where('design_id > ?', $cursor)->where('design_id <= ?', $last)
                ->order('design_id ASC')->limit(50));
            if (!$page) {
                break;
            }
            foreach ($page as $row) {
                $cursor = (int)$row['design_id'];
                $design = json_decode($row['document'], true, 56)['design'] ?? [];
                if ($this->matchesText($design, $term)) {
                    $matches[] = $cursor;
                }
            }
        }
        return $matches;
    }

    private function matchesText(array $design, string $term): bool
    {
        $fields = [$design['subject'] ?? '', $design['preheader'] ?? ''];
        if (!empty($design['html_source'])) {
            $fields[] = $this->readableText($design['html_source']);
        }
        foreach (Design\Validator::walk($design['blocks'] ?? []) as $block) {
            foreach (['text', 'secondary'] as $name) {
                $fields[] = isset($block['rich'][$name])
                    ? $this->readableText($block['rich'][$name]) : ($block[$name] ?? '');
            }
            foreach ($block['copy'] ?? [] as $replacement) {
                $fields[] = $replacement;
            }
            foreach ($block['sales']['labels'] ?? [] as $label) {
                $fields[] = $label;
            }
        }
        foreach ($fields as $text) {
            if (is_string($text) && mb_stripos($text, $term) !== false) {
                return true;
            }
        }
        return false;
    }

    private function readableText(string $markup): string
    {
        $markup = preg_replace('~<style\b[^>]*>.*?</style\s*>~is', '', $markup);
        $markup = preg_replace('~<(?:br\b[^>]*|/(?:p|div|li|td|tr|h[1-6]))>~i', ' ', (string)$markup);
        return (string)preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string)$markup), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** Fetch the small decorative covers only for the visible library page. */
    public function thumbnails(array $ids): array
    {
        if (!$ids || !array_is_list($ids) || count($ids) > 20
            || array_filter($ids, static fn($id) => !is_int($id) || $id < 1)) {
            throw new LocalizedException(__('Select up to 20 designs for preview.'));
        }
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll($db->select()->from($this->resource->getTableName(self::DESIGN),
            ['design_id', 'version', 'document'])->where('deleted_at IS NULL')->where('design_id IN (?)', $ids));
        $covers = [];
        foreach ($rows as $row) {
            $design = json_decode($row['document'], true, 56)['design'] ?? null;
            if (!isset($design['theme']['accent'], $design['theme']['surface']) || !is_array($design['blocks'] ?? null)) {
                continue;
            }
            $covers[(int)$row['design_id']] = ['version' => (int)$row['version'], 'thumb' => [
                'accent' => $design['theme']['accent'], 'surface' => $design['theme']['surface'],
                'blocks' => array_column(array_slice($design['blocks'], 0, 7), 'type'),
            ]];
        }
        return $covers;
    }

    private function summary(array $row): array
    {
        return [
            'id' => (int)$row['design_id'], 'version' => (int)$row['version'], 'name' => $row['name'],
            'source' => $row['source'], 'store_id' => (int)$row['store_id'], 'scope' => $row['scope'],
            'template_id' => (int)$row['template_id'], 'published' => (int)$row['published'],
            'workflow' => $row['workflow'], 'requires_review' => (bool)$row['requires_review'],
            'reviewer' => (int)$row['reviewer'], 'scheduled_at' => $row['scheduled_at'],
            'assigned' => $row['assignment'] !== null, 'updated' => $row['updated_at'],
        ];
    }

    public function get(int $id, int $revision = 0): array
    {
        $db = $this->resource->getConnection();
        $row = $this->row($id);
        $history = $this->resource->getTableName(self::REVISION);
        $document = $this->unpack($row);
        if ($revision) {
            $prior = $db->fetchRow($db->select()->from($history)->where('design_id = ?', $id)
                ->where('version = ?', $revision));
            if (!$prior) {
                throw new LocalizedException(__('Choose an existing revision.'));
            }
            $document['name'] = $prior['name'];
            $document = array_replace($document, json_decode($prior['document'], true, 56, JSON_THROW_ON_ERROR));
        }
        $versions = $db->fetchAll($db->select()->from($history, ['version', 'name', 'author', 'created_at'])
            ->where('design_id = ?', $id)->order('version DESC'));
        return ['document' => $document, 'history' => $versions];
    }

    public function change(string $action, array $items, int $author, array $theme = [], string $response = 'list'): array
    {
        if (!$items || count($items) > 60 || !array_is_list($items)) {
            throw new LocalizedException(__('Choose between one and 60 designs.'));
        }
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::DESIGN);
        if ($response === 'record' && ($action !== 'save' || count($items) !== 1)) {
            throw new LocalizedException(__('Choose one draft to save.'));
        }
        $ids = [];
        $targets = [];
        $db->beginTransaction();
        try {
            // Different editors may select the same drafts in opposite orders.
            // Lock existing rows consistently while preserving request order in the result.
            if (count($items) > 1) {
                $locks = array_filter(array_map('intval', array_column($items, 'id')));
                if (count($locks) > 1) {
                    $db->fetchCol($db->select()->from($table, 'design_id')
                        ->where('design_id IN (?)', $locks)->order('design_id ASC')->forUpdate());
                }
            }
            foreach ($items as $item) {
                $id = (int)($item['id'] ?? 0);
                if (!is_array($item) || ($action !== 'save' && !$id) || ($id && in_array($id, $ids, true))) {
                    throw new LocalizedException(__('Invalid design selection.'));
                }
                $row = $id ? $this->row($id, true, $action === 'recover') : [];
                if (
                    $row && ((int)$row['version'] !== ($item['version'] ?? null)
                    || (int)$row['published'] !== ($item['published'] ?? 0)
                    || ($row['assignment'] !== null) !== ($item['assigned'] ?? false))
                ) {
                    throw new LocalizedException(__('Someone changed this design. Reload before continuing.'));
                }
                if (in_array($action, ['save', 'theme', 'attachments'], true)) {
                    if ($action !== 'save') {
                        $item = $this->unpack($row);
                        if ($action === 'theme') {
                            $item['design']['theme'] = $theme;
                        } else {
                            $item['mail']['attachments'] = $theme;
                        }
                    }
                    $id = $this->save($row, $item, $author);
                } elseif ($action === 'delete') {
                    if ($row['template_id'] || $row['workflow'] === 'scheduled') {
                        throw new LocalizedException(__('Only unpublished designs can be deleted.'));
                    }
                    $db->update($table, ['deleted_at' => gmdate('Y-m-d H:i:s')], ['design_id = ?' => $id]);
                } elseif ($action === 'recover') {
                    $db->update($table, ['deleted_at' => null], ['design_id = ?' => $id]);
                } elseif (in_array($action, ['review', 'approve', 'reject', 'schedule', 'cancel', 'failed'], true)) {
                    $changes = $this->transition($row, $action, $author, $item);
                    $db->update($table, $changes, ['design_id = ?' => $id]);
                } elseif (in_array($action, ['publish', 'assign', 'restore', 'release'], true)) {
                    $publish = $action;
                    if ($action === 'release') {
                        $this->assertDue($row, $item);
                        $publish = $row['scheduled_assign'] ? 'assign' : 'publish';
                    } elseif ($row['workflow'] === 'scheduled'
                        || ($action !== 'restore' && $row['requires_review']
                            && !in_array($row['workflow'], ['approved', 'published'], true))) {
                        throw new LocalizedException(__('Get this revision approved or cancel its pending schedule first.'));
                    }
                    $target = $row['source'] . '/' . ($row['scope'] === 'stores' ? $row['store_id'] : 'default');
                    if ($publish === 'assign' && isset($targets[$target])) {
                        throw new LocalizedException(__('Choose one design per event and scope.'));
                    }
                    $targets[$target] = true;
                    $changes = $publish === 'restore' ? $this->publisher->restore($row)
                        : $this->publisher->publish($row, $this->unpack($row), $publish === 'assign');
                    if ($publish !== 'restore') {
                        $changes += ['workflow' => 'published'] + self::CLEAR_DATE;
                    }
                    $db->update($table, $changes, ['design_id = ?' => $id]);
                } else {
                    throw new LocalizedException(__('Unknown workspace action.'));
                }
                $ids[] = $id;
            }
            // Read our own revision before another editor can commit a newer save.
            $record = $response === 'record' ? $this->get($ids[0]) : null;
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        if (in_array($action, ['assign', 'restore', 'release'], true)) {
            $this->cache->cleanType('config');
            $this->config->reinit();
        }
        return match ($response) {
            'record' => ['ids' => $ids, 'record' => $record],
            'ids' => ['ids' => $ids],
            default => ['ids' => $ids, 'list' => $this->listing()],
        };
    }

    private const CLEAR_DATE = ['scheduled_at' => null, 'scheduled_by' => null, 'scheduled_assign' => 0];

    private function assertDue(array $row, array $item): void
    {
        if ($row['workflow'] !== 'scheduled' || !$row['scheduled_at'] || $row['scheduled_at'] > gmdate('Y-m-d H:i:s')
            || $row['scheduled_at'] !== ($item['scheduled_at'] ?? null)
            || (int)$row['scheduled_by'] !== (int)($item['scheduled_by'] ?? 0)) {
            throw new LocalizedException(__('The publication schedule has changed.'));
        }
    }

    private function transition(array $row, string $action, int $author, array $item): array
    {
        $state = $row['workflow'];
        if ($action === 'review' && in_array($state, ['draft', 'failed'], true)) {
            $this->composition->compile($this->unpack($row));
            return ['workflow' => 'review', 'reviewer' => null, 'requires_review' => 1] + self::CLEAR_DATE;
        }
        if ($state === 'review' && in_array($action, ['approve', 'reject'], true)) {
            $db = $this->resource->getConnection();
            $writer = $db->fetchOne($db->select()->from($this->resource->getTableName(self::REVISION), 'author')
                ->where('design_id = ?', $row['design_id'])->where('version = ?', $row['version']));
            if (!$author || !$writer || $author === (int)$writer) {
                throw new LocalizedException(__('A different administrator must review this revision.'));
            }
            return ['workflow' => $action === 'approve' ? 'approved' : 'draft', 'reviewer' => $author];
        }
        if ($state === 'approved' && $action === 'schedule') {
            $date = (string)($item['at'] ?? '');
            $time = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date, new \DateTimeZone('UTC'));
            if (!$time || $time->format('Y-m-d H:i:s') !== $date || $time->getTimestamp() <= time()) {
                throw new LocalizedException(__('Enter a future publication time in UTC.'));
            }
            return ['workflow' => 'scheduled', 'scheduled_by' => $author, 'scheduled_at' => $date,
                'scheduled_assign' => ($item['assign'] ?? false) === true ? 1 : 0];
        }
        if ($state === 'scheduled' && $action === 'cancel') {
            return ['workflow' => 'approved'] + self::CLEAR_DATE;
        }
        if ($action === 'failed') {
            $this->assertDue($row, $item);
            return ['workflow' => 'failed'] + self::CLEAR_DATE;
        }
        throw new LocalizedException(__('Refresh the design and choose a valid workflow transition.'));
    }

    private function row(int $id, bool $lock = false, bool $deleted = false): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName(self::DESIGN))->where('design_id = ?', $id);
        $query->where($deleted ? 'deleted_at IS NOT NULL' : 'deleted_at IS NULL');
        $row = $db->fetchRow($lock ? $query->forUpdate() : $query);
        if (!$row) {
            throw new LocalizedException(__('The design is no longer available.'));
        }
        return $row;
    }

    private function unpack(array $row): array
    {
        return $this->summary($row) + json_decode($row['document'], true, 56, JSON_THROW_ON_ERROR);
    }

    private function save(array $row, array $input, int $author): int
    {
        $doc = $this->composition->normalize($input);
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::DESIGN);
        $data = self::CLEAR_DATE + [
            'workflow' => 'draft', 'reviewer' => null,
            'name' => $doc['name'], 'source' => $doc['source'], 'store_id' => $doc['store_id'], 'scope' => $doc['scope'],
            'version' => (int)($row['version'] ?? 0) + 1,
            'document' => json_encode(['design' => $doc['design'], 'mail' => $doc['mail']], JSON_THROW_ON_ERROR),
        ];
        if ($row) {
            if (
                $row['source'] !== $doc['source'] || (int)$row['store_id'] !== $doc['store_id']
                || $row['scope'] !== $doc['scope']
            ) {
                throw new LocalizedException(__('Duplicate this design to change its event, store or assignment scope.'));
            }
            $id = (int)$row['design_id'];
            $db->update($table, $data, ['design_id = ?' => $id]);
        } else {
            $db->insert($table, $data);
            $id = (int)$db->fetchOne('SELECT LAST_INSERT_ID()');
        }
        $db->insert($this->resource->getTableName(self::REVISION), [
            'design_id' => $id, 'author' => $author, 'name' => $data['name'],
            'version' => $data['version'], 'document' => $data['document'],
        ]);
        return $id;
    }
}
