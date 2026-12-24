<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Sales;

use DOMElement;

/** Reformat the columns around Magento's renderer output and its calculated totals. */
final class Items
{
    private const SELECTORS = [
        'quantity' => '.item-qty',
        'amount' => '.item-price, .item-subtotal',
    ];

    public static function customize(DOMElement $table, array $sales, string $kind): bool
    {
        $head = Html::first($table, 'thead > tr');
        $cols = $kind === 'shipment' ? 2 : 3;
        if (!$head || $head->childElementCount !== $cols || !Html::first($head, '.item-info')
            || !Html::first($head, '.item-qty')
            || ($cols === 3 && !Html::first($head, '.item-price, .item-subtotal'))) {
            return false;
        }
        $options = ($sales['items'] ?? []) + Settings::ITEMS;
        $labels = $sales['labels'] ?? [];
        $rows = Html::children($table, 'tbody > tr');
        if (!self::columns($head, $rows, $cols, $options, $labels)) {
            return false;
        }
        foreach ($rows as $row) {
            foreach (Html::children($row, '.item-info > p.sku') as $sku) {
                if (!$options['sku']) {
                    $sku->remove();
                } elseif (isset($labels['item_sku']) && !$sku->childElementCount) {
                    $separator = strpos($sku->textContent, ':');
                    if ($separator !== false) {
                        $sku->textContent = $labels['item_sku'] . substr($sku->textContent, $separator);
                    }
                }
            }
        }
        $foot = Html::first($table, 'tfoot.order-totals');
        if ($foot) {
            self::totals($foot, $cols, $head->childElementCount, $sales);
        }
        return true;
    }

    private static function columns(DOMElement $head, iterable $rows, int $cols, array $options, array $labels): bool
    {
        if (isset($labels['item_name'])) {
            Html::first($head, '.item-info')->textContent = $labels['item_name'];
        }
        $remove = [];
        foreach (self::SELECTORS as $field => $selector) {
            $header = Html::first($head, $selector);
            if ($header && !$options[$field]) {
                $remove[$field] = $selector;
                $header->remove();
            } elseif ($header && isset($labels['item_' . $field])) {
                $header->textContent = $labels['item_' . $field];
            }
        }
        if (!$remove) {
            return true;
        }
        foreach ($rows as $row) {
            $fullRow = Html::first($row, '[colspan="' . $cols . '"]');
            if ($row->childElementCount === 1 && $fullRow) {
                $fullRow->setAttribute('colspan', (string) $head->childElementCount);
                continue;
            }
            if ($row->childElementCount !== $cols || !Html::first($row, '.item-info')) {
                return false;
            }
            foreach ($remove as $selector) {
                $cell = Html::first($row, $selector);
                if (!$cell) {
                    return false;
                }
                $cell->remove();
            }
        }
        return true;
    }

    private static function totals(DOMElement $foot, int $oldColumns, int $columns, array $sales): void
    {
        foreach (Html::children($foot, 'tr') as $row) {
            $key = self::totalKey($row);
            if ($key && in_array($key, $sales['hidden_totals'] ?? [], true)) {
                $row->remove();
                continue;
            }
            $label = $sales['labels']['total_' . $key] ?? '';
            $caption = Html::first($row, 'th');
            if ($label !== '' && $caption) {
                $text = $caption->firstElementChild ?? $caption;
                $text->textContent = $label;
                Html::first($row, 'td[data-th]')?->setAttribute('data-th', $label);
            }
            foreach (Html::children($row, '[colspan="' . ($oldColumns - 1) . '"]') as $cell) {
                $cell->setAttribute('colspan', (string) max(1, $columns - 1));
            }
        }
    }

    private static function totalKey(DOMElement $row): string
    {
        foreach (Settings::TOTALS as $key) {
            if (Html::hasClass($row, $key)) {
                return $key;
            }
        }
        return Html::hasClass($row, 'totals-tax') || Html::hasClass($row, 'totals-tax-summary')
            ? 'tax'
            : '';
    }
}
