<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Design;

final class BrandSlots
{
    /**
     * The first block in older starters was an unmarked store identity.
     * Match only the original block and its authored settings.
     */
    public static function apply(array $blocks, array $identity, bool $reconciled = false): array
    {
        $slots = array_column($identity, null, 'brand_slot');
        $existing = $reconciled ? array_column($blocks, null, 'brand_slot') : [];
        $body = [];
        $first = true;
        foreach ($blocks as $block) {
            if (isset($block['brand_slot'])) {
                continue;
            }
            $slot = $first ? self::starterSlot($block) : null;
            $first = false;
            if ($slot === null || !isset($slots[$slot]) || isset($existing[$slot])) {
                $body[] = $block;
            }
        }

        return array_merge(
            array_filter([$slots['logo'] ?? null, $slots['header'] ?? null]),
            $body,
            isset($slots['footer']) ? [$slots['footer']] : []
        );
    }

    private static function starterSlot(array $block): ?string
    {
        $defaults = array_fill_keys(['secondary', 'url', 'color', 'background', 'condition', 'skus', 'src'], '');
        $header = ['type' => 'brand', 'text' => '[[store.frontend_name]]', 'padding' => 20];
        $variants = [
            'header' => [
                $header + ['align' => 'center', 'size' => 20] + $defaults,
                $header + ['align' => 'left', 'size' => 23] + $defaults,
            ],
            'logo' => [[
                'type' => 'image', 'text' => 'Store logo', 'src' => '@logo',
                'padding' => 12, 'size' => 140, 'align' => 'center',
            ] + $defaults],
        ];
        if (($block['dark_src'] ?? null) === '') {
            unset($block['dark_src']);
        }
        foreach ($variants as $slot => $options) {
            foreach ($options as $option) {
                if ($option == $block) {
                    return $slot;
                }
            }
        }

        return null;
    }
}
