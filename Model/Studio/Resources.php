<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Studio;

use KramKit\EmailTemplates\Model\Composition;
use KramKit\EmailTemplates\Model\Design\BrandSlots;
use KramKit\EmailTemplates\Model\Design\Validator;
use KramKit\EmailTemplates\Model\Workspace;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

/** Materialize linked content in draft revisions. Sending never looks up an unpublished resource. */
class Resources
{
    private const TABLE = 'kramkit_email_resource';
    private const HISTORY = 'kramkit_email_resource_history';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Composition $composer,
        private readonly Workspace $workspace
    ) {
    }

    public function run(string $operation, array $request, int $author): array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $history = $this->resource->getTableName(self::HISTORY);
        if ($operation === 'library_list') {
            return $this->listing();
        }
        $id = (int)($request['id'] ?? 0);
        if ($operation === 'library_history') {
            return $db->fetchAll($db->select()->from($history, ['version', 'author', 'saved_at'])
                ->where('resource_id = ?', $id)->order('version DESC'));
        }
        $db->beginTransaction();
        try {
            $current = $id ? $db->fetchRow($db->select()->from($table)->where('resource_id = ?', $id)->forUpdate()) : [];
            if ($id && (!$current || (int)$current['version'] !== ($request['version'] ?? null))) {
                throw new LocalizedException(__('Reopen the library to see the latest version.'));
            }
            if ($operation === 'library_apply') {
                if (!$current || !in_array($current['kind'], ['brand', 'style'], true)) {
                    throw new LocalizedException(__('Select an available Brand Kit or global style.'));
                }
                $entry = $this->entry($current);
                $apply = fn(array $doc) => $this->composer->normalize($this->apply($this->composer->normalize($doc), $entry));
                if (isset($request['documents'])) {
                    if (!is_array($request['documents']) || !array_is_list($request['documents'])
                        || count($request['documents']) < 1 || count($request['documents']) > 60) {
                        throw new LocalizedException(__('Select between 1 and 60 designs.'));
                    }
                    $result = ['documents' => array_map($apply, $request['documents'])];
                } else {
                    $result = ['document' => $apply($request['document'])];
                }
            } else {
                if ($operation === 'library_restore') {
                    $snapshot = $db->fetchOne($db->select()->from($history, 'snapshot')
                        ->where('resource_id = ?', $id)->where('version = ?', (int)$request['revision']));
                    if (!$snapshot) {
                        throw new LocalizedException(__('Choose an existing resource revision.'));
                    }
                    $data = json_decode($snapshot, true, 56, JSON_THROW_ON_ERROR);
                } else {
                    $data = $this->validate($request, $current ?: []);
                }
                $data['version'] = (int)($current['version'] ?? 0) + 1;
                $data['saved_at'] = gmdate('Y-m-d H:i:s');
                $data['author'] = $author;
                if ($id) {
                    $db->update($table, $data, ['resource_id = ?' => $id]);
                } else {
                    $db->insert($table, $data);
                    $id = (int)$db->fetchOne('SELECT LAST_INSERT_ID()');
                }
                $db->insert($history, [
                    'resource_id' => $id, 'version' => $data['version'], 'author' => $author,
                    'saved_at' => $data['saved_at'], 'snapshot' => json_encode($data, JSON_THROW_ON_ERROR),
                ]);
                $entry = $this->entry(['resource_id' => $id] + $data);
                $changed = $current ? $this->propagate($entry, $this->entry($current), $request['links'] ?? [], $author) : [];
                $result = ['entry' => $entry, 'changed' => $changed, 'list' => $this->workspace->listing()];
            }
            $db->commit();
            return $result;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    private function entry(array $row): array
    {
        return ['id' => (int)$row['resource_id'], 'version' => (int)$row['version'], 'kind' => $row['kind'],
            'name' => $row['name'], 'category' => $row['category'], 'saved_at' => $row['saved_at'],
            'data' => json_decode($row['data'], true, 56, JSON_THROW_ON_ERROR)];
    }

    private function listing(): array
    {
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll($db->select()->from($this->resource->getTableName(self::TABLE))->order('saved_at DESC'));
        $usage = $duplicates = $entries = [];
        foreach ($this->drafts() as $doc) {
            foreach (self::links($doc) as $id => $version) {
                $usage[$id][] = ['id' => $doc['id'], 'name' => $doc['name'], 'version' => $doc['version'],
                    'asset_version' => $version, 'published' => $doc['published'], 'assigned' => $doc['assigned']];
            }
        }
        foreach ($rows as $row) {
            $item = $this->entry($row);
            $key = $item['kind'] . ':' . ($item['data']['src'] ?? $item['data']['file'] ?? hash('sha256', $row['data']));
            $duplicates[$key][] = $item['id'];
            $entries[$item['id']] = $item + ['links' => $usage[$item['id']] ?? []];
        }
        foreach ($duplicates as $set) {
            foreach ($set as $id) {
                $entries[$id]['duplicates'] = array_values(array_diff($set, [$id]));
            }
        }
        return array_values($entries);
    }

    private function drafts(): iterable
    {
        $db = $this->resource->getConnection();
        $rows = $db->select()->from($this->resource->getTableName('kramkit_email_design'),
            ['id' => 'design_id', 'source', 'name', 'store_id', 'scope', 'version', 'document', 'published', 'assignment'])
            ->where('deleted_at IS NULL')->order('design_id');
        $cursor = $db->query($rows);
        while ($row = $cursor->fetch()) {
            foreach (['id', 'store_id', 'version', 'published'] as $field) {
                $row[$field] = (int)$row[$field];
            }
            $row['assigned'] = $row['assignment'] !== null;
            $doc = json_decode($row['document'], true, 56, JSON_THROW_ON_ERROR);
            unset($row['document'], $row['assignment']);
            yield $row + $doc;
        }
    }

    public static function links(array $doc): array
    {
        $links = [];
        foreach (['brand', 'style'] as $kind) {
            if (isset($doc['design'][$kind . '_id'])) {
                $links[$doc['design'][$kind . '_id']] = (int)($doc['design'][$kind . '_version'] ?? 0);
            }
        }
        foreach (Validator::walk($doc['design']['blocks']) as $block) {
            foreach (['shared', 'asset'] as $prefix) {
                if (isset($block[$prefix . '_id'])) {
                    $id = $block[$prefix . '_id'];
                    $links[$id] = min($links[$id] ?? PHP_INT_MAX, (int)($block[$prefix . '_version'] ?? 0));
                }
            }
        }
        foreach ($doc['mail']['attachments'] ?? [] as $item) {
            if (isset($item['asset_id'])) {
                $links[$item['asset_id']] = (int)($item['asset_version'] ?? 0);
            }
        }
        return $links;
    }

    private function validate(array $request, array $current): array
    {
        $kind = $request['kind'] ?? '';
        $name = trim((string)($request['name'] ?? ''));
        $category = trim((string)($request['category'] ?? ''));
        if (!in_array($kind, ['image', 'attachment', 'brand', 'block', 'style'], true)
            || ($current && $current['kind'] !== $kind) || !$name || mb_strlen($name) > 110
            || mb_strlen($category) > 64 || preg_match('/[\p{C}<>]/u', $name . $category)) {
            throw new LocalizedException(__('Check the resource type, name and category.'));
        }
        $input = $request['data'];
        $base = ['name' => $name, 'source' => $request['source'], 'store_id' => (int)$request['store_id']];
        $design = ['blocks' => [['type' => 'text']]];
        $mail = [];
        if ($kind === 'attachment') {
            $mail['attachments'] = [['type' => 'static', 'file' => $input['file'], 'filename' => $input['filename']]];
        } elseif ($kind === 'image') {
            $design['blocks'] = [['type' => 'image', 'src' => $input['src'], 'text' => $name]];
        } elseif ($kind === 'block') {
            $design['blocks'] = [$input];
        } elseif ($kind === 'brand') {
            $design = ['blocks' => $input['blocks'] ?: $design['blocks'], 'theme' => $input['theme']];
        } else {
            $design['theme'] = $input['theme'];
        }
        $clean = $this->composer->normalize($base + compact('design', 'mail'));
        $blocks = Validator::map($clean['design']['blocks'], static function (array $block) use ($kind) {
            if (!in_array($kind, ['attachment', 'brand', 'style'], true) && $block['type'] === 'native') {
                throw new LocalizedException(__('Keep event details in the design.'));
            }
            unset($block['translation_key'], $block['shared_id'], $block['shared_version'], $block['asset_id'], $block['asset_version']);
            return $block;
        });
        if ($kind === 'brand') {
            if (!$input['blocks']) {
                $blocks = [];
            }
            $slots = array_column($blocks, 'brand_slot');
            if (count($slots) !== count($blocks) || count(array_unique($slots)) !== count($blocks)) {
                throw new LocalizedException(__('Use one logo, header or footer per brand slot.'));
            }
            foreach (Validator::walk($blocks) as $block) {
                if ($block['type'] === 'native') {
                    throw new LocalizedException(__('Keep event details in the design.'));
                }
            }
            $data = $current ? $this->entry($current)['data'] : [];
            $scope = !empty($request['override']) ? $base['store_id'] : 0;
            if ($scope && !isset($data[0])) {
                throw new LocalizedException(__('Create the default Brand Kit first.'));
            }
            if ($scope && !empty($request['inherit'])) {
                unset($data[$scope]);
            } else {
                $data[$scope] = ['blocks' => $blocks, 'theme' => $clean['design']['theme']];
            }
        } elseif ($kind === 'style') {
            $data = ['theme' => array_diff_key($clean['design']['theme'], ['direction' => true])];
        } elseif ($kind === 'attachment') {
            $data = array_intersect_key($clean['mail']['attachments'][0], array_flip(['file', 'filename']));
        } elseif ($kind === 'image') {
            $data = ['src' => $blocks[0]['src']];
        } else {
            $data = $blocks[0];
            unset($data['brand_slot']);
        }
        return compact('name', 'kind', 'category') + ['store_id' => 0, 'data' => json_encode($data, JSON_THROW_ON_ERROR)];
    }

    private function propagate(array $entry, array $previous, array $expected, int $author): array
    {
        $seen = [];
        foreach ($expected as $link) {
            $seen[(int)$link['id']] = $link;
        }
        $items = [];
        foreach ($this->drafts() as $doc) {
            if (!isset(self::links($doc)[$entry['id']])) {
                continue;
            }
            $id = $doc['id'];
            foreach (['version', 'published', 'assigned'] as $field) {
                if (($seen[$id][$field] ?? null) !== $doc[$field]) {
                    throw new LocalizedException(__('The usage list changed. Check linked designs again.'));
                }
            }
            unset($seen[$id]);
            $items[] = $this->apply($doc, $entry, $previous);
        }
        if ($seen) {
            throw new LocalizedException(__('Reopen the library to check current usage.'));
        }
        $ids = [];
        foreach (array_chunk($items, 60) as $chunk) {
            $ids = array_merge($ids, $this->workspace->change('save', $chunk, $author, response: 'ids')['ids']);
        }
        return $ids;
    }

    private function apply(array $doc, array $entry, ?array $previous = null): array
    {
        $id = $entry['id'];
        $version = $entry['version'];
        $data = $entry['data'];
        $design = &$doc['design'];
        if ($entry['kind'] === 'brand') {
            $brand = $data[$doc['store_id']] ?? $data[0];
            $design['blocks'] = BrandSlots::apply($design['blocks'], $brand['blocks'], $design['brand_reconciled'] ?? false);
            $design['brand_id'] = $id;
            $design['brand_version'] = $version;
            $design['brand_reconciled'] = true;
            if (!isset($design['style_id'])) {
                $prior = $previous['data'][$doc['store_id']] ?? $previous['data'][0] ?? null;
                $design['theme'] = self::theme($design['theme'], $brand['theme'], $prior['theme'] ?? null);
            }
        } elseif ($entry['kind'] === 'style') {
            $design['style_id'] = $id;
            $design['style_version'] = $version;
            $design['theme'] = self::theme($design['theme'], $data['theme'], $previous['data']['theme'] ?? null);
        } elseif ($entry['kind'] === 'attachment') {
            foreach ($doc['mail']['attachments'] as &$rule) {
                if (($rule['asset_id'] ?? 0) === $id) {
                    $rule = array_replace($rule, $data, ['asset_version' => $version]);
                }
            }
            unset($rule);
        } else {
            $design['blocks'] = Validator::map($design['blocks'], static function ($block) use ($id, $version, $entry, $data) {
                if ($entry['kind'] === 'block' && ($block['shared_id'] ?? 0) === $id) {
                    return $data + ['shared_id' => $id, 'shared_version' => $version];
                }
                if ($entry['kind'] === 'image' && ($block['asset_id'] ?? 0) === $id) {
                    $block = array_replace($block, $data, ['asset_version' => $version]);
                }
                return $block;
            });
        }
        return $doc;
    }

    private static function theme(array $current, array $incoming, ?array $previous): array
    {
        unset($incoming['direction']);
        foreach ($incoming as $key => $value) {
            if ($previous === null || !array_key_exists($key, $current)
                || $current[$key] === ($previous[$key] ?? Validator::THEME[$key])) {
                $current[$key] = $value;
            }
        }

        return $current;
    }
}
