<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Sales;

/** The versioned sales controls carried by published templates. */
final class Settings
{
    public const SECTIONS = ['summary', 'billing', 'shipping', 'payment', 'delivery', 'items', 'totals'];
    public const TOTALS = ['subtotal', 'shipping', 'discount', 'tax', 'grand_total'];
    public const ITEMS = [
        'sku' => true,
        'quantity' => true,
        'amount' => true,
        'thumbnail' => false,
        'unit_price' => false,
        'line_total' => false,
        'discount' => false,
        'tax' => false,
    ];

    public static function kind(string $source): string
    {
        return preg_match('/^sales_email_(order|invoice|shipment|creditmemo)_(?:guest_)?template$/D', $source, $match)
            ? $match[1]
            : '';
    }

    public static function normalize(array $sales): array
    {
        $normalized = [];
        $order = self::selection($sales['order'] ?? [], self::SECTIONS);
        $order = array_merge($order, array_values(array_diff(self::SECTIONS, $order)));
        if ($order !== self::SECTIONS) {
            $normalized['order'] = $order;
        }
        foreach (['hidden' => self::SECTIONS, 'hidden_totals' => self::TOTALS] as $key => $allowed) {
            $hidden = self::selection($sales[$key] ?? [], $allowed);
            if ($hidden) {
                $normalized[$key] = $hidden;
            }
        }
        if (($sales['layout'] ?? '') === 'stacked') {
            $normalized['layout'] = 'stacked';
        }
        foreach (self::ITEMS as $item => $default) {
            $value = $sales['items'][$item] ?? null;
            if (is_bool($value) && $value !== $default) {
                $normalized['items'][$item] = $value;
            }
        }
        $labels = array_merge(
            self::SECTIONS,
            ['item_name', 'item_sku', 'item_quantity', 'item_amount', 'item_unit_price', 'item_line_total',
                'item_discount', 'item_tax'],
            array_map(static fn(string $key): string => 'total_' . $key, self::TOTALS)
        );
        foreach ($labels as $key) {
            $label = $sales['labels'][$key] ?? '';
            if (is_string($label) && trim($label) !== '' && mb_strlen($label) <= 80
                && preg_match('/^[^\p{Cc}{}<>]+$/uD', $label)) {
                $normalized['labels'][$key] = trim($label);
            }
        }
        return $normalized;
    }

    public static function encode(string $kind, array $sales, array $slots = []): string
    {
        $data = ['v' => 1, 'kind' => $kind, 'sales' => $sales];
        if ($slots) {
            $data['slots'] = self::selection($slots, self::SECTIONS);
        }
        return base64_encode(json_encode($data, JSON_THROW_ON_ERROR));
    }

    public static function decode(string $value): array
    {
        if (strlen($value) > 36000) {
            return [];
        }
        $decoded = base64_decode($value, true);
        $data = $decoded === false ? null : json_decode($decoded, true, 8);
        if (!is_array($data) || ($data['v'] ?? null) !== 1
            || !in_array($data['kind'] ?? '', ['order', 'invoice', 'shipment', 'creditmemo'], true)
            || !is_array($data['sales'] ?? null)) {
            return [];
        }
        return ['kind' => $data['kind'], 'sales' => self::normalize($data['sales'])]
            + (isset($data['slots']) ? ['slots' => self::selection($data['slots'], self::SECTIONS)] : []);
    }

    private static function selection(mixed $values, array $allowed): array
    {
        if (!is_array($values)) {
            return [];
        }
        return array_values(array_unique(array_filter(
            $values,
            static fn(mixed $value): bool => in_array($value, $allowed, true)
        )));
    }
}
