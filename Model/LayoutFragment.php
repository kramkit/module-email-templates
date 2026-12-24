<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model;

use KramKit\EmailTemplates\Model\Dynamic\Runtime;
use Magento\Framework\Exception\LocalizedException;

/** Preserve the theme's unbalanced opening and closing wrapper tags as a pair. */
final class LayoutFragment
{
    public static function insert(string $slot, string $template, string $compiled): string
    {
        if (!in_array($slot, ['header', 'footer'], true)
            || !preg_match('~<body\b[^>]*>.*?(<table\b[^>]*class="kk-email".*</table>)\s*</body>~is', $compiled, $inner)
        ) {
            throw new LocalizedException(__('The shared design must use the standard email layout.'));
        }
        $inner[1] = Runtime::marker(Runtime::source($compiled)) . $inner[1];
        // Magento's Luma footer nests a contact table in the slot. Keep every byte
        // outside that cell, including unmatched wrapper tags and Magento directives.
        preg_match_all('~<!--.*?-->|</?td\b[^>]*>~is', $template, $tags, PREG_OFFSET_CAPTURE);
        $start = $end = null;
        $depth = 0;
        foreach ($tags[0] as [$tag, $offset]) {
            if (str_starts_with($tag, '<!--')) {
                continue;
            }
            if (preg_match('~^<td\b[^>]*\sclass\s*=\s*["\']' . $slot . '["\']~i', $tag)) {
                if ($start !== null) {
                    throw new LocalizedException(__('The theme contains more than one matching cell. Use a Brand Kit for this store.'));
                }
                $start = $offset + strlen($tag);
                $depth = 1;
            } elseif ($depth > 0) {
                $depth += str_starts_with($tag, '</') ? -1 : 1;
                if ($depth === 0) {
                    $end = $offset;
                }
            }
        }
        if ($start === null || $end === null) {
            throw new LocalizedException(__('Check the shared header or footer cell in the active theme.'));
        }
        $out = substr_replace($template, $inner[1], $start, $end - $start);
        if (strlen($out) > 65535) {
            throw new LocalizedException(__('The shared layout does not fit the active theme. Check its header or footer cell and size.'));
        }
        return $out;
    }
}
