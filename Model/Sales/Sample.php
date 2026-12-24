<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Sales;

/** Synthetic fixtures for the same document-specific table and sales controls. */
final class Sample
{
    public static function items(string $kind, array $sales): string
    {
        $shipment = $kind === 'shipment';
        $refunded = $kind === 'creditmemo';
        $amount = $refunded ? '$12.00' : '$24.00';
        $qty = $refunded ? '1' : '2';
        $options = ($sales['items'] ?? []) + Settings::ITEMS;
        $row = '<tr><td class="item-info"><p class="product-name">Canvas tote</p>'
            . '<p class="sku">{{trans "SKU"}}: TOTE-01</p></td>'
            . '<td class="item-qty">' . $qty . '</td>'
            . ($shipment ? '' : '<td class="item-price">' . $amount . '</td>') . '</tr>';
        $amounts = $shipment ? [] : array_intersect_key(
            [
                'unit_price' => '$12.00',
                'line_total' => $amount,
                'discount' => $refunded ? '$1.00' : '$2.00',
                'tax' => $refunded ? '$0.90' : '$1.80',
            ],
            array_filter($options)
        );
        $image = $options['thumbnail'] ? self::thumbnail() : '';
        $row = ItemRenderer::augment(
            $row,
            $image,
            $amounts,
            $sales['labels'] ?? [],
            static fn(string $phrase): string => '{{trans "' . $phrase . '"}}'
        );
        $header = $shipment ? '' : ($kind === 'order'
            ? '<th class="item-price">{{trans "Price"}}</th>'
            : '<th class="item-subtotal">{{trans "Subtotal"}}</th>');
        return '<table class="email-items"><thead><tr><th class="item-info">{{trans "Items"}}</th>'
            . '<th class="item-qty">{{trans "Qty"}}</th>' . $header . '</tr></thead><tbody>'
            . $row . '</tbody>' . ($shipment ? '' : self::totals($refunded)) . '</table>';
    }

    public static function tracking(): string
    {
        return '<table class="shipment-track"><thead><tr><th>{{trans "Shipped By"}}</th>'
            . '<th>{{trans "Tracking Number"}}</th></tr></thead><tbody><tr><td>Example Carrier</td>'
            . '<td><a href="https://example.com/track">DEMO000102</a></td></tr></tbody></table>';
    }

    private static function totals(bool $refunded): string
    {
        $rows = $refunded ? [
            'subtotal' => ['Subtotal', '$12.00'],
            'discount' => ['Discount', '−$1.00'],
            'totals-tax' => ['Tax', '$0.90'],
            'grand_total' => ['Grand Total', '$11.90'],
        ] : [
            'subtotal' => ['Subtotal', '$24.00'],
            'discount' => ['Discount', '−$2.00'],
            'shipping' => ['Shipping & Handling', '$5.00'],
            'totals-tax' => ['Tax', '$1.80'],
            'grand_total' => ['Grand Total', '$28.80'],
        ];
        $html = '<tfoot class="order-totals">';
        foreach ($rows as $class => [$label, $amount]) {
            $html .= '<tr class="' . $class . '"><th colspan="2" scope="row">'
                . '{{trans "' . $label . '"}}</th><td>' . $amount . '</td></tr>';
        }
        return $html . '</tfoot>';
    }

    private static function thumbnail(): string
    {
        return 'data:image/png;base64,'
            . 'iVBORw0KGgoAAAANSUhEUgAAACgAAAAoCAIAAAADnC86AAAAiElEQVR42mP4+v7ZgCCGUYtHLR61eCAtLg6yRkM0txjTSrKt'
            . 'J8di4sWpYzF+00m1mzSLKVRAjsXEeIgkT+Oz+MSsfAi6u74GYiiQgQfB1cA1DmWLIeYStBjCoL7FeOxGlqWyxcQjqlm8sT6Y'
            . 'JDT0fTxq8ajFoxaPWjxq8ajFg8bi0U7bqMUUIQA7ianIK6zHZAAAAABJRU5ErkJggg==';
    }
}
