<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Dynamic;

use Magento\Framework\Exception\LocalizedException;

/** A bounded rule tree. Absent transaction fields never match value comparisons. */
final class Rules
{
    public const FIELDS = [
        'customer_group' => 'code',
        'order_total' => 'number',
        'sku' => 'list',
        'category' => 'list',
        'country' => 'code',
        'currency' => 'code',
        'payment' => 'code',
        'shipping' => 'code',
        'status' => 'code',
        'coupon' => 'code',
        'segment' => 'code',
        'customer_type' => 'code',
        'tracking' => 'code',
    ];

    public const OPERATORS = [
        'code' => ['is', 'is_not', 'present', 'empty'],
        'number' => ['is', 'is_not', 'gt', 'gte', 'lt', 'lte', 'present', 'empty'],
        'list' => ['contains', 'not_contains', 'present', 'empty'],
    ];

    public static function normalize(mixed $rules): array
    {
        if ($rules === [] || $rules === null) {
            return [];
        }
        $remaining = 25;
        return self::group($rules, 1, $remaining);
    }

    private static function group(mixed $group, int $depth, int &$remaining): array
    {
        if (!is_array($group) || --$remaining < 0 || $depth > 4
            || array_diff(array_keys($group), ['mode', 'children'])
            || !in_array($group['mode'] ?? null, ['all', 'any'], true)
            || !is_array($group['children'] ?? null) || !array_is_list($group['children']) || !$group['children']
        ) {
            throw new LocalizedException(__('Use up to four levels and 25 rules or groups. Give each group at least one rule.'));
        }
        $children = [];
        foreach ($group['children'] as $entry) {
            if (is_array($entry) && array_key_exists('children', $entry)) {
                $children[] = self::group($entry, $depth + 1, $remaining);
                continue;
            }
            $type = is_array($entry) && is_string($entry['field'] ?? null) ? (self::FIELDS[$entry['field']] ?? '') : '';
            if (--$remaining < 0 || $type === '' || array_diff(array_keys($entry), ['field', 'operator', 'value'])
                || !in_array($entry['operator'] ?? null, self::OPERATORS[$type], true)
            ) {
                throw new LocalizedException(__('Choose a supported condition field and operator.'));
            }
            $operator = $entry['operator'];
            $value = in_array($operator, ['present', 'empty'], true)
                ? '' : self::value($entry['value'] ?? null, $type);
            if ($value === '' && !in_array($operator, ['present', 'empty'], true)) {
                throw new LocalizedException(__('Enter a value for the condition.'));
            }
            $children[] = ['field' => $entry['field'], 'operator' => $operator, 'value' => $value];
        }
        return ['mode' => $group['mode'], 'children' => $children];
    }

    public static function value(mixed $value, string $type): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new LocalizedException(__('Enter a text or numeric condition value.'));
        }
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        if ($type === 'number' && !preg_match('/^-?\d{1,12}(?:\.\d{1,4})?$/D', $value)) {
            throw new LocalizedException(__('Enter a number with up to four decimal places.'));
        }
        if (mb_strlen($value) > 128 || preg_match('/[{}<>\p{Cc}]/u', $value)) {
            throw new LocalizedException(__('Use a condition value of up to 128 characters without braces or markup.'));
        }
        return $value;
    }

    /** Evaluate normalized rules against known scalar and list values. */
    public static function matches(array $rules, array $context): bool
    {
        if ($rules === []) {
            return true;
        }
        $all = $rules['mode'] === 'all';
        foreach ($rules['children'] as $entry) {
            $matched = isset($entry['children'])
                ? self::matches($entry, $context) : self::matchesValue($entry, $context[$entry['field']] ?? null);
            if ($matched !== $all) {
                return $matched;
            }
        }
        return $all;
    }

    private static function matchesValue(array $rule, mixed $actual): bool
    {
        if ($actual === null) {
            return false;
        }
        $value = $rule['value'];
        $operator = $rule['operator'];
        if ($operator === 'present' || $operator === 'empty') {
            return ($actual !== '' && $actual !== []) === ($operator === 'present');
        }
        if (is_array($actual)) {
            $contains = in_array($value, $actual, true);
            return $operator === 'contains' ? $contains : !$contains;
        }
        if ($rule['field'] === 'order_total') {
            if (!is_numeric($actual)) {
                return false;
            }
            $comparison = (float) $actual <=> (float) $value;
            return match ($operator) {
                'is' => $comparison === 0, 'is_not' => $comparison !== 0,
                'gt' => $comparison > 0, 'gte' => $comparison >= 0,
                'lt' => $comparison < 0, 'lte' => $comparison <= 0,
                default => false,
            };
        }
        $equal = strcasecmp((string) $actual, $value) === 0;
        return $operator === 'is' ? $equal : !$equal;
    }

    public static function overrides(mixed $values): array
    {
        if (!is_array($values) || array_diff_key($values, self::FIELDS)) {
            throw new LocalizedException(__('Choose supported simulation fields.'));
        }
        $result = [];
        foreach ($values as $field => $value) {
            if (self::FIELDS[$field] === 'list') {
                if (!is_string($value) || strlen($value) > 2500) {
                    throw new LocalizedException(__('Enter a comma-separated list.'));
                }
                $result[$field] = array_values(array_filter(array_map(
                    static fn (string $entry): string => self::value($entry, 'code'),
                    explode(',', $value)
                ), static fn (string $entry): bool => $entry !== ''));
            } else {
                $result[$field] = self::value($value, self::FIELDS[$field]);
                if ($field === 'tracking') {
                    $value = strtolower($result[$field]);
                    if (!in_array($value, ['', 'yes', 'no'], true)) {
                        throw new LocalizedException(__('Choose whether the example has tracking.'));
                    }
                    $result[$field] = $value === 'yes' ? 'yes' : '';
                }
            }
        }
        return $result;
    }
}
