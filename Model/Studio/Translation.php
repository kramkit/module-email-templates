<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Studio;

use KramKit\EmailTemplates\Model\Composition;
use KramKit\EmailTemplates\Model\Workspace;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

/** Copy source structure while retaining compatible text and merchant-selected destinations. */
class Translation
{
    public function __construct(
        private readonly Workspace $workspace,
        private readonly Composition $composer,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function run(string $operation, array $data, int $author): array
    {
        $base = $this->workspace->get((int)$data['id'])['document'];
        if ($base['version'] !== ($data['version'] ?? 0)) {
            throw new LocalizedException(__('Reopen the latest source revision.'));
        }
        $this->composer->normalize($base);
        $stores = $this->stores->getStores();
        $destinations = $data['targets'] ?? [];
        if (!$destinations || count($destinations) > 60 || !array_is_list($destinations)) {
            throw new LocalizedException(__('Select one to 60 destination stores.'));
        }
        $docs = $review = [];
        foreach ($destinations as $target) {
            $store = (int)($target['store_id'] ?? 0);
            if (!isset($stores[$store]) || $store === $base['store_id'] || isset($docs[$store])) {
                throw new LocalizedException(__('Choose distinct destination store views.'));
            }
            $existing = !empty($target['id']) ? $this->workspace->get((int)$target['id'])['document'] : null;
            if ($existing && ($existing['store_id'] !== $store || $existing['scope'] !== 'stores'
                || $existing['source'] !== $base['source'] || $existing['version'] !== ($target['version'] ?? 0))) {
                throw new LocalizedException(__('Check the destination event, scope and revision.'));
            }
            $doc = $existing ?? [
                'name' => mb_substr($base['name'] . ' · ' . $stores[$store]->getCode(), 0, 110),
                'source' => $base['source'], 'scope' => 'stores', 'store_id' => $store, 'mail' => $base['mail'],
            ];
            if (!$existing && isset($doc['mail']['attachments'])) {
                foreach ($doc['mail']['attachments'] as &$attachment) {
                    unset($attachment['asset_id'], $attachment['asset_version']);
                }
                unset($attachment);
            }
            $value = $base['design'];
            $old = $existing['design'] ?? [];
            $value['theme']['direction'] = $old['theme']['direction'] ?? $value['theme']['direction'];
            // Translations are independent of later bulk resource replacements.
            unset($value['brand_id'], $value['brand_version'], $value['style_id'], $value['style_version']);
            $rows = [];
            $edits = $target['values'] ?? [];
            foreach (['subject', 'preheader'] as $name) {
                $value[$name] = $this->field($name, $value[$name], $old[$name] ?? '', $edits, $rows);
            }
            $phrases = $this->composer->phrases($base['source'], $store);
            $changed = $existing && self::shape($value['blocks']) !== self::shape($old['blocks'] ?? []);
            $value['blocks'] = $this->blocks($value['blocks'], $old['blocks'] ?? [], '', $phrases, $edits, $rows, $changed);
            if (array_diff_key($edits, $rows)) {
                throw new LocalizedException(__('Review the changed structure and try again.'));
            }
            $doc['design'] = $value;
            $review[] = ['store_id' => $store, 'rows' => $rows, 'existing' => $existing !== null,
                'structure' => $changed];
            $docs[$store] = $doc;
        }
        if ($operation === 'translate') {
            return $review;
        }
        foreach ($docs as $doc) {
            $this->composer->compile($doc);
        }
        return $this->workspace->change('save', array_values($docs), $author);
    }

    public static function shape(array $blocks): array
    {
        return array_map(static fn($block) => [$block['type'], array_map(static fn($col) =>
            self::shape($col['blocks']), $block['columns'] ?? [])], $blocks);
    }

    /** Match repeated block types by source content, even after reordering. */
    private static function identity(array $block): string
    {
        $copy = array_intersect_key($block, array_flip(['type', 'text', 'secondary', 'rich', 'url', 'src', 'skus', 'copy']));
        return substr(hash('sha256', json_encode($copy, JSON_THROW_ON_ERROR)), 0, 32);
    }

    private function blocks(
        array $blocks, array $old, string $prefix, array $phrases, array $edits, array &$rows, bool &$changed
    ): array {
        $mapped = [];
        foreach ($old as $i => $item) {
            if (isset($item['translation_key'])) {
                $mapped[$item['translation_key']][] = $i;
            }
        }
        $oldTypes = array_count_values(array_column($old, 'type'));
        $newTypes = array_count_values(array_column($blocks, 'type'));
        foreach ($blocks as $index => &$block) {
            unset($block['brand_slot'], $block['shared_id'], $block['shared_version'], $block['asset_id'], $block['asset_version']);
            $path = $prefix . $index . '.';
            $key = self::identity($block);
            $block['translation_key'] = $key;
            $prior = [];
            if (!empty($mapped[$key])) {
                $from = array_shift($mapped[$key]);
                $prior = $old[$from];
                $changed = $changed || $from !== $index;
            } elseif ($old) {
                $changed = true;
                // With no matching source, retain only unambiguous fields from an unlinked layout.
                if ((!$mapped || in_array($block['type'], ['columns','native'], true))
                    && ($oldTypes[$block['type']] ?? 0) === 1 && $newTypes[$block['type']] === 1) {
                    $prior = $old[array_search($block['type'], array_column($old, 'type'), true)];
                }
            }
            if ($block['type'] === 'native') {
                $block['copy'] = array_intersect_key($block['copy'] ?? [], $phrases);
                foreach ($phrases as $code => $original) {
                    $text = $this->field($path . 'copy.' . $code, $block['copy'][$code] ?? $original,
                        $prior['copy'][$code] ?? '', $edits, $rows);
                    if ($text === $original) {
                        unset($block['copy'][$code]);
                    } else {
                        $block['copy'][$code] = $text;
                    }
                }
            }
            foreach ($block['sales']['labels'] ?? [] as $field => $label) {
                if ($label !== '') {
                    $block['sales']['labels'][$field] = $this->field($path . 'sales.' . $field, $label,
                        $prior['sales']['labels'][$field] ?? '', $edits, $rows);
                }
            }
            foreach (['text', 'secondary'] as $field) {
                if (isset($block['rich'][$field])) {
                    $parts = self::parts($block['rich'][$field]);
                    $oldParts = self::parts($prior['rich'][$field] ?? '');
                    if (count($parts) !== count($oldParts)) {
                        $oldParts = [];
                    }
                    foreach ($parts as $i => $part) {
                        if ($i % 2 === 0 && trim($part) !== '') {
                            $source = html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                            $before = html_entity_decode($oldParts[$i] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
                            $text = $this->field($path . $field . '.' . $i, $source, $before, $edits, $rows);
                            $parts[$i] = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                        }
                    }
                    $block['rich'][$field] = implode('', $parts);
                    $block[$field] = html_entity_decode(strip_tags($block['rich'][$field]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                } elseif (!empty($block[$field])) {
                    $block[$field] = $this->field($path . $field, $block[$field], $prior[$field] ?? '', $edits, $rows);
                }
            }
            foreach ($block['columns'] ?? [] as $lane => $column) {
                $block['columns'][$lane]['blocks'] = $this->blocks($column['blocks'], $prior['columns'][$lane]['blocks'] ?? [],
                    $path . $lane . '.', $phrases, $edits, $rows, $changed);
            }
        }
        unset($block);
        return $blocks;
    }

    private static function parts(string $html): array
    {
        return preg_split('~(<[^>]+>)~u', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    }

    private function field(string $key, string $origin, string $old, array $edits, array &$rows): string
    {
        $tokens = static function (string $input): array {
            preg_match_all('~\[\[[^\]]+\]\]~u', $input, $matches);
            sort($matches[0]);
            return $matches[0];
        };
        $compatible = $old !== '' && $tokens($origin) === $tokens($old);
        $text = $edits[$key] ?? ($compatible ? $old : $origin);
        if (!is_string($text) || $tokens($text) !== $tokens($origin) || ($origin !== '' && trim($text) === '')) {
            throw new LocalizedException(__('Keep all original variable placeholders and text in %1.', $key));
        }
        $rows[$key] = ['source' => $origin, 'value' => $text, 'pending' => $text === $origin && $text !== ''];
        return $text;
    }
}
