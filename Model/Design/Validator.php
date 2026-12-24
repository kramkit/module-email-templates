<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Design;

use KramKit\EmailTemplates\Model\Sales\Settings;
use KramKit\EmailTemplates\Model\Dynamic\Rules;
use KramKit\EmailTemplates\Model\Dynamic\Commerce;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

final class Validator
{
    public const SUBJECT_LIMIT = 200;

    public const TOKEN_PATH = '[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*';

    public const MAX_COLUMN_DEPTH = 3;

    public const BLOCK_TYPES = [
        'heading', 'text', 'button', 'image', 'divider', 'spacer', 'native',
        'columns', 'brand', 'note', 'links', 'products', 'sales_section', 'coupon', 'timeline', 'review',
    ];

    public const THEME = [
        'accent' => '#2356C4',
        'background' => '#F1F4F8',
        'surface' => '#FFFFFF',
        'ink' => '#18243A',
        'muted' => '#526174',
        'font' => 'Arial',
        'font_stack' => '',
        'width' => 600,
        'radius' => 16,
        'direction' => 'ltr',
        'css' => '',
    ];

    private const DEFAULT_BLOCKS = [
        'heading' => ['size' => 30, 'padding' => 16],
        'text' => ['size' => 16, 'padding' => 12],
        'button' => ['size' => 16, 'padding' => 18, 'url' => '@store'],
        'image' => ['size' => 552, 'padding' => 12, 'src' => '@logo'],
        'divider' => ['size' => 1, 'padding' => 10],
        'spacer' => ['size' => 16, 'padding' => 0],
        'native' => ['size' => 16, 'padding' => 16],
        'columns' => ['size' => 16, 'padding' => 14],
        'brand' => ['size' => 18, 'padding' => 16],
        'note' => ['size' => 14, 'padding' => 12],
        'links' => ['size' => 14, 'padding' => 16, 'url' => '@store'],
        'products' => ['size' => 16, 'padding' => 16],
        'sales_section' => ['size' => 16, 'padding' => 16],
        'coupon' => ['size' => 16, 'padding' => 16, 'rule_id' => 0],
        'timeline' => ['size' => 16, 'padding' => 16],
        'review' => ['size' => 16, 'padding' => 16, 'review_mode' => 'request'],
    ];

    private const BLOCK = [
        'text' => '',
        'secondary' => '',
        'url' => '',
        'src' => '',
        'align' => '',
        'color' => '',
        'background' => '',
        'condition' => '',
        'skus' => '',
    ];

    public function validate(array $design, array $tokens): array
    {
        $references = ['brand_id', 'brand_version', 'style_id', 'style_version'];
        $this->allowKeys(
            $design,
            ['subject', 'preheader', 'theme', 'blocks', 'campaign', 'html_source', 'brand_reconciled', ...$references],
            __('The design')
        );
        $subject = $this->copyText($design, 'subject', __('Subject'), self::SUBJECT_LIMIT, $tokens, false);
        $preheader = $this->copyText($design, 'preheader', __('Preheader'), 180, $tokens, false);
        $theme = $this->theme(array_key_exists('theme', $design) ? $design['theme'] : self::THEME);
        $blocks = $design['blocks'] ?? [];
        if (!is_array($blocks) || !array_is_list($blocks) || count($blocks) < 1 || count($blocks) > 60) {
            throw new LocalizedException(__('A design must have between 1 and 60 blocks.'));
        }

        $campaign = $design['campaign'] ?? '';
        if (!is_string($campaign) || !preg_match('/^[a-zA-Z0-9._-]{0,80}$/D', $campaign)) {
            throw new LocalizedException(__('Use letters, digits, dots, underscores or hyphens in the campaign name.'));
        }
        $count = 0;
        $validatedBlocks = $this->blocks($blocks, $tokens, 0, $count);
        $native = count(array_filter($validatedBlocks, static fn(array $block): bool => $block['type'] === 'native'));
        if ($native > 1) {
            throw new LocalizedException(__('A design can have only one native content block.'));
        }

        $html = [];
        if (($design['html_source'] ?? '') !== '') {
            if ($native !== 1) {
                throw new LocalizedException(__('Keep one event details block when using HTML source.'));
            }
            $html['html_source'] = HtmlSource::normalize(
                $design['html_source'],
                fn(string $text) => $this->copyText(['html' => $text], 'html', __('HTML source'), 30000, $tokens, true, false),
                fn(string $url, bool $image) => $this->address($url, __('HTML source address'), $image)
            );
        }

        if (array_key_exists('brand_reconciled', $design) && !is_bool($design['brand_reconciled'])) {
            throw new LocalizedException(__('Invalid Brand Kit state.'));
        }
        $brand = isset($design['brand_id']) && ($design['brand_reconciled'] ?? false) ? ['brand_reconciled' => true] : [];

        return [
            'campaign' => $campaign,
            'subject' => $subject,
            'preheader' => $preheader,
            'theme' => $theme,
            'blocks' => $validatedBlocks,
        ] + $html + $brand + $this->references($design, $references, __('The design'));
    }

    public static function walk(array $blocks): iterable
    {
        foreach ($blocks as $block) {
            yield $block;
            foreach ($block['columns'] ?? [] as $column) {
                yield from self::walk($column['blocks']);
            }
        }
    }

    public static function map(array $blocks, callable $transform): array
    {
        foreach ($blocks as &$block) {
            if (isset($block['columns'])) {
                foreach ($block['columns'] as &$column) {
                    $column['blocks'] = self::map($column['blocks'], $transform);
                }
                unset($column);
            }
            $block = $transform($block);
        }
        unset($block);

        return $blocks;
    }

    private function blocks(array $blocks, array $tokens, int $depth, int &$count): array
    {
        if (!array_is_list($blocks)) {
            throw new LocalizedException(__('Use a list of blocks in each column.'));
        }
        $validated = [];
        foreach ($blocks as $block) {
            $label = __('Block %1', ++$count);
            if ($count > 60) {
                throw new LocalizedException(__('A design can contain up to 60 blocks, including nested blocks.'));
            }
            if (!is_array($block)) {
                throw new LocalizedException(__('%1 must be an object.', $label));
            }
            $validated[] = $this->block($block, $label, $tokens, $depth, $count);
        }

        return $validated;
    }

    private function theme(mixed $theme): array
    {
        if (!is_array($theme)) {
            throw new LocalizedException(__('The theme must be an object.'));
        }
        $this->allowKeys($theme, array_keys(self::THEME), __('The theme'));
        $theme = array_replace(self::THEME, $theme);

        foreach (['accent', 'background', 'surface', 'ink', 'muted'] as $name) {
            $theme[$name] = $this->color($theme[$name], __('Theme %1', $name));
        }
        $this->range($theme['width'], 480, 720, __('Theme width'));
        $this->range($theme['radius'], 0, 32, __('Theme corner radius'));
        $this->choice($theme['direction'], ['ltr', 'rtl'], __('Theme direction'));
        $this->choice($theme['font'], array_keys(Styles::FONT_STACKS), __('Theme font'));
        $theme['font_stack'] = Styles::fontStack($this->plainText($theme['font_stack'], __('Font stack'), 320, false));

        $this->plainText($theme['css'], __('Custom CSS'), 4096);
        if (strlen($theme['css']) > 4096) {
            throw new LocalizedException(__('Custom CSS must be 4096 bytes or fewer.'));
        }
        Styles::parse($theme['css']);

        return $theme;
    }

    private function block(array $block, Phrase $label, array $tokens, int $depth, int &$count): array
    {
        $type = $block['type'] ?? null;
        $this->choice($type, self::BLOCK_TYPES, __('%1 type', $label));
        $references = ['shared_id', 'shared_version', 'asset_id', 'asset_version'];
        $keys = array_merge(array_keys(self::BLOCK), ['type', 'size', 'padding', 'rules', 'brand_slot', 'translation_key'], $references);
        if (array_key_exists('translation_key', $block) && (!is_string($block['translation_key'])
            || !preg_match('/\A[a-f0-9]{32}\z/D', $block['translation_key']))) {
            throw new LocalizedException(__('Invalid translation reference.'));
        }
        if (self::richScope($type, 'text') !== '') {
            $keys[] = 'rich';
        }
        if ($type === 'columns') {
            $keys[] = 'columns';
        }
        if ($type === 'products' && isset($block['relation'])) {
            $keys[] = 'relation';
            $this->choice($block['relation'], array_merge(['manual', 'upsell', 'crosssell', 'related'], Commerce::ORDER_RELATIONS),
                __('Product selection'));
        }
        if ($type === 'sales_section') {
            $keys[] = 'section';
            $this->choice($block['section'] ?? '', Settings::SECTIONS, __('Sales section'));
        }
        if ($type === 'coupon') {
            $keys[] = 'rule_id';
            $this->range($block['rule_id'] ?? 0, 0, 2147483647, __('Cart price rule'));
        }
        if ($type === 'review') {
            $keys[] = 'review_mode';
            $this->choice($block['review_mode'] ?? 'request', ['request', 'excerpt'], __('Review content'));
        }
        if ($type === 'image') {
            $keys[] = 'dark_src';
        }
        if ($type === 'native') {
            if ($depth > 0) {
                throw new LocalizedException(__('Place the event content outside of columns.'));
            }
            $keys[] = 'copy';
            $keys[] = 'sales';
        }
        $this->allowKeys($block, $keys, $label);
        $this->references($block, $references, $label);
        if (array_key_exists('brand_slot', $block)) {
            $this->choice($block['brand_slot'], ['logo', 'header', 'footer'], __('%1 brand slot', $label));
        }
        $block = array_replace(self::BLOCK, self::DEFAULT_BLOCKS[$type], $block);

        $this->choice($block['align'], ['', 'left', 'center', 'right'], __('%1 alignment', $label));
        $this->range($block['padding'], 0, 64, __('%1 padding', $label));
        $this->range($block['size'], 0, 1200, __('%1 size', $label));
        $block['color'] = $this->color($block['color'], __('%1 color', $label), true);
        $block['background'] = $this->color($block['background'], __('%1 background', $label), true);
        $block['text'] = $this->copyText($block, 'text', __('%1 text', $label), 4000, $tokens);
        $block['secondary'] = $this->copyText($block, 'secondary', __('%1 secondary text', $label), 4000, $tokens);
        $block['condition'] = $this->plainText($block['condition'], __('%1 condition', $label), 128, false);

        if ($block['condition'] !== '') {
            if (in_array($type, ['native', 'sales_section'], true)) {
                throw new LocalizedException(__('Event content and sales sections cannot have a condition.'));
            }
            $this->requireToken($block['condition'], $tokens, __('%1 condition', $label));
        }
        if (array_key_exists('rules', $block)) {
            $block['rules'] = Rules::normalize($block['rules']);
            if (in_array($type, ['native', 'sales_section'], true) && $block['rules']) {
                throw new LocalizedException(__('Event content and sales sections cannot have display rules.'));
            }
            if (!$block['rules']) {
                unset($block['rules']);
            }
        }

        if (array_key_exists('columns', $block)) {
            $block['columns'] = $this->columns($block['columns'], $tokens, $depth, $count);
            if (!empty($block['rich'])) {
                throw new LocalizedException(__('Edit column content inside its individual blocks.'));
            }
        }
        if (array_key_exists('rich', $block)) {
            if (!is_array($block['rich'])) {
                throw new LocalizedException(__('%1 rich text must be an object.', $label));
            }
            foreach ($block['rich'] as $field => $markup) {
                $scope = self::richScope($type, (string) $field);
                if ($scope === '') {
                    throw new LocalizedException(__('%1 contains an unsupported rich text field.', $label));
                }
                $block['rich'][$field] = RichText::normalize($markup, $label, $scope,
                    fn(string $text, bool $multiline = true) => $this->copyText(
                        ['value' => $text], 'value', $label, 4000, $tokens, $multiline, false
                    ),
                    fn(string $url, bool $image) => $this->address($url, $label, $image)
                );
            }
            if (!$block['rich']) {
                unset($block['rich']);
            }
        }

        $block['url'] = $this->address($block['url'], __('%1 link', $label));
        $block['src'] = $this->address($block['src'], __('%1 image source', $label), true);
        if (array_key_exists('dark_src', $block)) {
            $block['dark_src'] = $this->address($block['dark_src'], __('%1 dark mode image source', $label), true);
            if ($block['dark_src'] === '') {
                unset($block['dark_src']);
            }
        }
        $usesOrderItems = in_array($block['relation'] ?? '', Commerce::ORDER_RELATIONS, true);
        $block['skus'] = $usesOrderItems ? '' : $this->skuList($block['skus'], __('%1 product SKUs', $label), $type === 'products');

        if ($type === 'button' && $block['url'] === '') {
            throw new LocalizedException(__('%1 needs a link.', $label));
        }
        if ($type === 'image' && $block['src'] === '') {
            throw new LocalizedException(__('%1 needs an image source.', $label));
        }
        if ($type === 'native' && array_key_exists('sales', $block)) {
            if (!is_array($block['sales']) || !is_array($block['sales']['labels'] ?? [])) {
                throw new LocalizedException(__('Check the sales layout options.'));
            }
            $sales = Settings::normalize($block['sales']);
            foreach (($block['sales']['labels'] ?? []) as $key => $value) {
                if (!is_string($value) || (trim($value) !== '' && !isset($sales['labels'][$key]))) {
                    throw new LocalizedException(__('Use sales labels of up to 80 characters without braces or markup.'));
                }
            }
            if ($sales) {
                $block['sales'] = $sales;
            } else {
                unset($block['sales']);
            }
        }
        if ($type === 'native' && array_key_exists('copy', $block)) {
            $block['copy'] = $this->nativeCopy($block['copy']);
        }

        return $block;
    }

    public static function richScope(string $type, string $field): string
    {
        if (!in_array($field, ['text', 'secondary'], true)) {
            return '';
        }
        if ($field === 'secondary' && !in_array($type, ['links', 'columns', 'brand', 'note'], true)) {
            return '';
        }

        return match ($type) {
            'text', 'columns', 'note' => 'flow',
            'heading', 'products', 'brand', 'coupon', 'timeline', 'review' => 'inline',
            'button', 'links' => 'label',
            default => '',
        };
    }

    private function columns(mixed $columns, array $tokens, int $depth, int &$count): array
    {
        if (
            $depth >= self::MAX_COLUMN_DEPTH || !is_array($columns) || !array_is_list($columns)
            || count($columns) < 2 || count($columns) > 4
        ) {
            throw new LocalizedException(__('Use two to four columns and up to three levels of column layouts.'));
        }
        $width = 0;
        $result = [];
        foreach ($columns as $column) {
            if (!is_array($column) || !is_array($column['blocks'] ?? null)) {
                throw new LocalizedException(__('Each column needs a width and a list of blocks.'));
            }
            $this->allowKeys($column, ['width', 'blocks'], __('The column'));
            $this->range($column['width'] ?? null, 15, 85, __('Column width'));
            $width += $column['width'];
            $result[] = ['width' => $column['width'], 'blocks' => $this->blocks($column['blocks'], $tokens, $depth + 1, $count)];
        }
        if ($width !== 100) {
            throw new LocalizedException(__('The column widths must add up to 100%.'));
        }

        return $result;
    }

    private function references(array $data, array $keys, Phrase $label): array
    {
        $values = array_intersect_key($data, array_flip($keys));
        foreach ($values as $value) {
            if (!is_int($value) || $value < 1) {
                throw new LocalizedException(__('%1 contains an invalid library reference.', $label));
            }
        }

        return $values;
    }

    private function copyText(
        array $data,
        string $key,
        Phrase $label,
        int $limit,
        array $tokens,
        bool $multiline = true,
        bool $trim = true
    ): string {
        $value = array_key_exists($key, $data) ? $data[$key] : '';
        $value = $this->plainText($value, $label, $limit, $multiline);
        $this->rejectDelimiters($value, $label);

        $pieces = preg_split('/\[\[(' . self::TOKEN_PATH . ')\]\]/', $value, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($pieces as $index => $part) {
            if ($index % 2 === 1) {
                $this->requireToken($part, $tokens, $label);
            } elseif (str_contains($part, '[[') || str_contains($part, ']]')) {
                throw new LocalizedException(__('%1 has an invalid variable placeholder.', $label));
            }
        }

        return $trim ? trim($value) : $value;
    }

    private function requireToken(string $value, array $tokens, Phrase $label): void
    {
        if (
            strlen($value) > 128 || !preg_match('/\A' . self::TOKEN_PATH . '\z/', $value)
            || (!array_key_exists($value, $tokens) && !preg_match('/\Akk_global\.[a-z][a-z0-9_]{0,47}\z/', $value))
            || $value === 'this' || str_starts_with($value, 'this.')
        ) {
            throw new LocalizedException(__('%1 uses an unavailable variable "%2".', $label, $value));
        }
    }

    private function plainText(mixed $value, Phrase $label, int $limit, bool $multiline = true): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $limit) {
            throw new LocalizedException(__('%1 must be text with up to %2 characters.', $label, $limit));
        }

        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $controls = $multiline ? str_replace(["\n", "\t"], '', $value) : $value;
        if (preg_match('/[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $controls)) {
            throw new LocalizedException(__('%1 contains an unsupported control character or line break.', $label));
        }

        return $value;
    }

    private function rejectDelimiters(string $value, Phrase $label): void
    {
        for ($round = 0; $round < 4; $round++) {
            if (preg_match('/[{}]|\\\\(?:u0*007[bd]|x7[bd])|&#(?:x0*7[bd]|0*12[35])\b/i', $value)) {
                throw new LocalizedException(__('%1 cannot contain template braces.', $label));
            }

            $decoded = html_entity_decode(rawurldecode($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $value) {
                return;
            }
            $value = $decoded;
        }

        throw new LocalizedException(__('%1 contains too many layers of escaped characters.', $label));
    }

    private function nativeCopy(mixed $copy): array
    {
        if (!is_array($copy) || count($copy) > 40) {
            throw new LocalizedException(__('Native text replacements must contain at most 40 entries.'));
        }

        foreach ($copy as $key => $value) {
            if (!preg_match('/\A[a-f0-9]{16}\z/', (string) $key)) {
                throw new LocalizedException(__('A native text replacement has an invalid identifier.'));
            }
            $value = $this->plainText($value, __('Native text replacement'), 1000, false);
            $this->rejectDelimiters($value, __('Native text replacement'));
            if (strpbrk(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), '<>') !== false) {
                throw new LocalizedException(__('Native text replacements must use plain text.'));
            }
            $copy[$key] = $value;
        }

        return $copy;
    }

    private function address(mixed $value, Phrase $label, bool $image = false): string
    {
        $value = $this->plainText($value, $label, 2048, false);
        $this->rejectDelimiters($value, $label);
        if ($value === '') {
            return '';
        }
        if (preg_match('/%(?:0[0-9a-f]|1[0-9a-f]|7f)/i', $value)) {
            throw new LocalizedException(__('%1 contains an unsupported control character.', $label));
        }

        if ($image) {
            $special = $value === '@logo' || preg_match(
                '~\A@media/[a-z0-9_-][a-z0-9_.-]*(?:/[a-z0-9_-][a-z0-9_.-]*)*\z~i',
                $value
            );
        } else {
            $special = in_array($value, ['@store', '@account', '@tracking'], true)
                || (str_starts_with($value, 'mailto:') && filter_var(substr($value, 7), FILTER_VALIDATE_EMAIL))
                || preg_match('/\Atel:\+?(?=[0-9().-]*[0-9])[0-9().-]{3,30}(?:;ext=[0-9]{1,6})?\z/', $value);
        }

        if (strlen($value) > 2048 || (!$special && !self::isHttpsUrl($value))) {
            throw new LocalizedException(__('%1 must be a supported HTTPS address or built-in destination.', $label));
        }

        return $value;
    }

    public static function isHttpsUrl(string $value): bool
    {
        if (
            !preg_match('~\Ahttps://[^\s<>"\'\\\\`{}]+\z~iu', $value)
            || preg_match('/%(?![\da-f]{2})|%(?:0[0-9a-f]|1[0-9a-f]|7f|7b|7d)/i', $value)
        ) {
            return false;
        }
        $decoded = rawurldecode($value);
        if (preg_match('/[\x00-\x1f\x7f{}"\'\\\\]/', $decoded)) {
            return false;
        }

        $parts = parse_url($value);
        if ($parts === false || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $host = $parts['host'];

        return filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    private function skuList(mixed $value, Phrase $label, bool $required): string
    {
        $value = $this->plainText($value, $label, 420, false);
        if (trim($value) === '' && !$required) {
            return '';
        }
        $this->rejectDelimiters($value, $label);
        $skus = array_map('trim', explode(',', $value));
        if (count($skus) > 6) {
            throw new LocalizedException(__('%1 must list up to six comma-separated SKUs.', $label));
        }
        foreach ($skus as $sku) {
            if ($sku === '' || mb_strlen($sku) > 64 || strpbrk($sku, '<>') !== false) {
                throw new LocalizedException(__('%1 contains an invalid SKU.', $label));
            }
        }

        return implode(',', array_unique($skus));
    }

    private function color(mixed $value, Phrase $label, bool $allowEmpty = false): string
    {
        if ($allowEmpty && $value === '') {
            return '';
        }
        if (!is_string($value) || !preg_match('/\A#[0-9a-f]{6}\z/i', $value)) {
            throw new LocalizedException(__('%1 must be a six-digit hexadecimal color.', $label));
        }

        return strtoupper($value);
    }

    private function range(mixed $value, int $min, int $max, Phrase $label): void
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new LocalizedException(__('%1 must be an integer from %2 to %3.', $label, $min, $max));
        }
    }

    private function choice(mixed $value, array $choices, Phrase $label): void
    {
        if (!in_array($value, $choices, true)) {
            throw new LocalizedException(__('%1 is unavailable.', $label));
        }
    }

    private function allowKeys(array $data, array $keys, Phrase $label): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $keys, true)) {
                throw new LocalizedException(__('%1 has an unsupported field "%2".', $label, (string) $key));
            }
        }
    }
}
