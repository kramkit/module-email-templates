<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Sales;

use DOMElement;

/** Connect the standard sales template slots to the output of the native layouts. */
final class Formatter
{
    private const MARKER = '~<!--kramkit-sales:([A-Za-z0-9+/=]+)-->(.*?)<!--/kramkit-sales-->~s';
    private const LAYOUT = '~\{\{layout\s+([^{}]+)\}\}~';
    private const DETAIL_TABLE = '~<table\b[^>]*\bclass=["\x27]order-details["\x27][^>]*>.*?</table>~si';
    private const CELLS = [
        'formattedBillingAddress' => 'billing',
        'formattedShippingAddress' => 'shipping',
        'payment_html' => 'payment',
        'order.shipping_description' => 'delivery',
    ];

    public static function slot(string $section): string
    {
        return in_array($section, Settings::SECTIONS, true) ? '<!--kk-sales-slot:' . $section . '-->' : '';
    }

    public static function prepare(string $nativeBody, array $sales, string $source, array $slots = []): string
    {
        $kind = Settings::kind($source);
        $sales = Settings::normalize($sales);
        if ($kind === '' || (!$sales && !$slots) || !preg_match('~class=["\x27]email-summary["\x27]~i', $nativeBody)) {
            return $nativeBody;
        }
        $labels = [];
        $body = preg_replace_callback(self::DETAIL_TABLE, static function (array $table) use (&$labels): string {
            return preg_replace_callback('~<td\b([^>]*)>(.*?)</td>~si', static function (array $cell) use (&$labels): string {
                foreach (self::CELLS as $variable => $section) {
                    if (preg_match('~\{\{var\s+' . preg_quote($variable, '~') . '(?:\s|[|}])~', $cell[2])) {
                        $labels[] = $section;
                        return '<td' . $cell[1] . ' data-kramkit-section="' . $section . '">' . $cell[2] . '</td>';
                    }
                }
                return $cell[0];
            }, $table[0]) ?? $table[0];
        }, $nativeBody, -1, $details);
        if ($details !== 1 || $labels !== array_values(self::CELLS) || $body === null) {
            return $nativeBody;
        }
        $payload = Settings::encode($kind, $sales, $slots);
        $items = 0;
        $body = preg_replace_callback(self::LAYOUT, static function (array $match) use ($kind, $payload, &$items): string {
            $handle = $kind === 'order' ? 'sales_email_order_items' : 'sales_email_order_' . $kind . '_items';
            if (self::handle($match[1]) !== $handle) {
                return $match[0];
            }
            ++$items;
            return '{{layout ' . trim($match[1]) . ' kramkit_sales="' . $payload . '"}}';
        }, $body);
        if ($body === null || $items !== 1) {
            return $nativeBody;
        }
        return '<!--kramkit-sales:' . $payload . '-->' . $body . '<!--/kramkit-sales-->';
    }

    public static function render(string $html, string $template): string
    {
        if (!str_contains($template, '<!--kramkit-sales:') || !str_contains($html, '<!--kramkit-sales:')) {
            return str_contains($template, '<!--kk-sales-slot:')
                ? str_replace(array_map(self::slot(...), Settings::SECTIONS), '', $html)
                : $html;
        }
        $moved = [];
        $result = preg_replace_callback(self::MARKER, static function (array $match) use ($template, $html, &$moved): string {
            if (!str_contains($template, '<!--kramkit-sales:' . $match[1] . '-->')) {
                return $match[0];
            }
            $native = str_replace(
                array_map(static fn(string $section): string => ' data-kramkit-section="' . $section . '"', self::CELLS),
                '',
                $match[2]
            );
            $settings = Settings::decode($match[1]);
            if (!$settings) {
                return $native;
            }
            try {
                $slots = array_filter(
                    $settings['slots'] ?? [],
                    static fn (string $section): bool => substr_count($html, self::slot($section)) === 1
                        && substr_count($template, self::slot($section)) === 1
                );
                $changes = [];
                $custom = self::customize($match[2], $settings['sales'], $settings['kind'], $slots, $changes);
                if ($custom !== null) {
                    $moved = $changes;
                }
                return $custom ?? $native;
            } catch (\Exception) {
                return $native;
            }
        }, $html) ?? $html;
        return strtr($result, array_combine(
            array_map(self::slot(...), Settings::SECTIONS),
            array_map(static fn (string $section): string => $moved[$section] ?? '', Settings::SECTIONS)
        ));
    }

    public static function sampleLayout(string $directive, string $fallback): string
    {
        $handle = self::handle($directive);
        if ($handle === 'sales_email_order_shipment_track') {
            return Sample::tracking();
        }
        if (!preg_match('/^sales_email_order(?:_(invoice|shipment|creditmemo))?_items$/D', $handle, $match)) {
            return $fallback;
        }
        preg_match('~\bkramkit_sales=["\x27]([A-Za-z0-9+/=]+)["\x27]~', $directive, $payload);
        return Sample::items($match[1] ?? 'order', Settings::decode($payload[1] ?? '')['sales'] ?? []);
    }

    private static function handle(string $params): string
    {
        return preg_match('~(?:^|\s)handle=(["\x27])([a-z0-9_]+)\1~', $params, $match) ? $match[2] : '';
    }

    private static function customize(
        string $fragment,
        array $sales,
        string $kind,
        array $slots,
        array &$moved
    ): ?string
    {
        $root = Html::fragment($fragment);
        $summary = Html::tableChild($root, 'tbody > tr.email-summary');
        $information = Html::tableChild($root, 'tbody > tr.email-information > td');
        $details = $information ? Html::first($information, 'table.order-details') : null;
        if (!$summary || !$details || !$information) {
            return null;
        }
        $cells = Html::children($details, 'tbody > tr > td');
        $sections = [];
        foreach ($cells as $cell) {
            $section = $cell->getAttribute('data-kramkit-section');
            if (!in_array($section, self::CELLS, true) || isset($sections[$section])) {
                return null;
            }
            $cell->removeAttribute('data-kramkit-section');
            $sections[$section] = $cell;
        }
        $items = Html::first($information, 'table.email-items');
        $split = isset($sales['order']) || isset($sales['hidden']) || isset($sales['layout']);
        if ($items && !Items::customize($items, $sales, $kind)) {
            return null;
        }
        if (($split || $slots) && !$items) {
            return null;
        }
        self::labels($summary, $sections, $sales['labels'] ?? []);
        if ($split || $slots) {
            if (Html::containsInteractiveContent($summary)) {
                $sales['hidden'] = array_values(array_diff($sales['hidden'] ?? [], ['summary']));
            }
            self::placeSections($summary, $details, $sections, $items, $sales, $slots, $moved);
        } elseif ($items) {
            self::placeItemLabels($items, $sales['labels'] ?? []);
        }
        return Html::childHtml($root);
    }

    private static function labels(DOMElement $summary, array $sections, array $labels): void
    {
        if ($summary->firstElementChild) {
            Html::heading($summary->firstElementChild, $labels['summary'] ?? '', 'h2');
        }
        foreach ($sections as $section => $cell) {
            if (isset($labels[$section]) && ($heading = Html::first($cell, 'h3'))) {
                $heading->textContent = $labels[$section];
            }
        }
    }

    private static function placeSections(
        DOMElement $summary,
        DOMElement $details,
        array $cells,
        DOMElement $items,
        array $sales,
        array $slots,
        array &$moved
    ): void {
        $doc = $details->ownerDocument;
        $totalsTable = self::takeTotals($items);
        $summaryTable = $doc->createElement('table');
        $summaryTable->setAttribute('role', 'presentation');
        $summaryTable->setAttribute('width', '100%');
        $summaryBody = $doc->createElement('tbody');
        $summaryBody->append($summary);
        $summaryTable->append($summaryBody);
        $sections = ['summary' => $summaryTable, 'items' => $items, 'totals' => $totalsTable];
        foreach ($cells as $section => $cell) {
            $table = Html::shell($details);
            $table->setAttribute('role', 'presentation');
            $row = $doc->createElement('tr');
            $row->append($cell);
            $body = $doc->createElement('tbody');
            $body->append($row);
            $table->append($body);
            $sections[$section] = $table;
        }
        $items->remove();
        foreach ($sales['order'] ?? Settings::SECTIONS as $section) {
            $element = $sections[$section] ?? null;
            if ($element && in_array($section, $slots, true)) {
                $heading = in_array($section, ['items', 'totals'], true) ? ($sales['labels'][$section] ?? '') : '';
                $moved[$section] = ($heading === '' ? '' : '<h2>' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . '</h2>')
                    . $doc->saveHTML($element);
            } elseif ($element && (!in_array($section, $sales['hidden'] ?? [], true)
                    || Html::containsInteractiveContent($element))) {
                $details->before($element);
                if (in_array($section, ['items', 'totals'], true)) {
                    self::sectionHeading($element, $sales['labels'][$section] ?? '');
                }
            }
        }
        if (in_array('items', $sales['hidden'] ?? [], true) && !in_array('items', $slots, true)
            && !Html::containsInteractiveContent($items)) {
            foreach (Html::children($items, 'tbody > tr > td.item-extra > table.message-gift') as $gift) {
                $details->before($gift);
            }
        }
        $details->remove();
    }

    private static function placeItemLabels(DOMElement $items, array $labels): void
    {
        self::sectionHeading($items, $labels['items'] ?? '');
        if (isset($labels['totals']) || Html::first($items, 'thead > tr')?->childElementCount === 1) {
            $totals = self::takeTotals($items);
            if ($totals) {
                $items->after($totals);
                self::sectionHeading($totals, $labels['totals'] ?? '');
            }
        }
    }

    private static function sectionHeading(DOMElement $element, string $label): void
    {
        if ($label !== '') {
            $heading = $element->ownerDocument->createElement('h2');
            $heading->textContent = $label;
            $element->before($heading);
        }
    }

    private static function takeTotals(DOMElement $items): ?DOMElement
    {
        $totals = Html::first($items, 'tfoot.order-totals');
        if (!$totals || $totals->childElementCount === 0) {
            return null;
        }
        $table = Html::shell($items);
        $table->setAttribute('class', trim($table->getAttribute('class') . ' kk-sales-totals'));
        foreach (Html::children($totals, 'tr > [colspan]') as $cell) {
            $cell->removeAttribute('colspan');
        }
        $table->append($totals);
        return $table;
    }
}
