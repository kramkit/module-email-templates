<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model;

use KramKit\EmailTemplates\Model\Design\Styles;
use KramKit\EmailTemplates\Model\Design\HtmlSource;
use KramKit\EmailTemplates\Model\Design\RichText;
use KramKit\EmailTemplates\Model\Design\Validator;
use KramKit\EmailTemplates\Model\Dynamic\Commerce;
use KramKit\EmailTemplates\Model\Dynamic\Rules;
use KramKit\EmailTemplates\Model\Dynamic\Runtime;
use KramKit\EmailTemplates\Model\Mail\PlainText;
use KramKit\EmailTemplates\Model\Sales\Formatter;
use Magento\Framework\Exception\LocalizedException;

class Compiler
{
    public const BLOCK_TYPES = Validator::BLOCK_TYPES;
    private const BLOCK_SIDE_PADDING = 24;
    private const NESTED_SIDE_PADDING = 8;

    public function __construct(
        private readonly Validator $validator,
        private readonly PlainText $plainText,
    ) {
    }

    public static function defaultTheme(): array
    {
        return Validator::THEME;
    }

    public function validate(array $design, array $tokens): array
    {
        $design = $this->validator->validate($design, $tokens);
        $this->checkedSubject($this->content($design['subject'], null));

        return $design;
    }

    /**
     * Native fragments and product rows are supplied by Magento or by the module's renderer.
     * Sample values are plain text and all merchant markup is generated here.
     *
     * @return array{html: string, subject: string, text: string, warnings: list<string>}
     */
    public function render(array $design, array $tokens, array $native, ?array $sample = null): array
    {
        $design = $this->validate($design, $tokens);
        $theme = $design['theme'];
        $rules = Styles::parse($theme['css']);
        $subject = $design['subject'] === ''
            ? (string) ($native['subject'] ?? '')
            : $this->content($design['subject'], $sample);
        if ($sample !== null) {
            $subject = $this->sampleText($subject, true);
        }
        $this->checkedSubject($subject);

        $warnings = [];
        $hasNative = in_array('native', array_column($design['blocks'], 'type'), true);
        $firstHeading = true;
        $position = 0;
        $native['campaign'] = $design['campaign'];
        $source = $design['html_source'] ?? '';
        $blocks = $source !== '' && HtmlSource::usesEventOnly($source)
            ? array_filter($design['blocks'], static fn(array $block): bool => $block['type'] === 'native')
            : $design['blocks'];
        [$rows, $text] = $this->renderRows(
            $blocks, $theme, $rules, $native, $sample, '', $theme['width'], $firstHeading, $position, $warnings
        );
        if (!$hasNative) {
            $warnings[] = (string) __('This design has no native content block. Review the event’s required details and actions.');
        } elseif (trim((string) ($native['body'] ?? '')) === '') {
            $warnings[] = (string) __('The native content block has no content for this event.');
        }

        $preheader = $this->content($design['preheader'], $sample, 'html', true);
        $nativeStyles = (string) ($native['styles'] ?? '');
        if ($sample !== null) {
            $nativeStyles = $this->removeSampleDirectives($nativeStyles);
        }
        $marker = $sample === null && !empty($native['source']) ? Runtime::marker($native['source']) : '';
        $html = $this->document($theme, $preheader, $rows, $nativeStyles, Styles::stylesheet($rules), $marker, $source, $sample);
        if ($source !== '') {
            $text = $this->plainText->convert($html);
        }
        if (strlen($html) >= 60000) {
            $warnings[] = (string) __('This design is close to or above Magento’s 65,535-byte template limit.');
        }

        return [
            'html' => $html,
            'subject' => $subject,
            'text' => $sample === null ? $text : $this->removeSampleDirectives($text),
            'warnings' => $warnings,
        ];
    }

    private function renderRows(
        array $blocks,
        array $theme,
        array $rules,
        array $native,
        ?array $sample,
        string $prefix,
        int $containerWidth,
        bool &$firstHeading,
        int &$position,
        array &$warnings
    ): array {
        $rows = [];
        $parts = [];
        $editing = !empty($native['interactive']);
        foreach ($blocks as $index => $block) {
            $type = $block['type'];
            $this->advise($block, $theme, $rules, ++$position, $warnings);
            $condition = $block['condition'];
            $conditions = $block['rules'] ?? [];
            $tracking = $block['url'] === '@tracking';
            if (!$editing && $sample !== null && (
                ($condition !== '' && $this->sampleValue($sample, $condition) == '')
                || ($conditions && !Rules::matches($conditions, $sample['kk_conditions'] ?? []))
                || ($tracking && !$this->sampleValue($sample, 'kk_tracking.url'))
            )) {
                continue;
            }
            if ($native['campaign'] !== '' && in_array($type, ['button', 'links', 'image'], true)) {
                $block['url'] = $this->tagDestination(
                    $type === 'links' && !$block['url'] ? '@store' : $block['url'], $native['campaign']
                );
            }
            $path = $prefix . $index;
            [$row, $part] = $this->renderBlock(
                $block, $theme, $rules, $native, $sample, $path, $containerWidth, $firstHeading, $position, $warnings
            );
            if ($type === 'heading' && $part !== '') {
                $firstHeading = false;
            }
            if ($type === 'products' && $row === '') {
                $warnings[] = (string) __('Block %1 has no available products.', $position);
            }
            if ($editing) {
                $row = $row ?: '<tr><td class="kk-pad">' . $this->escape((string) __('Select to configure')) . '</td></tr>';
                $row = '<tr data-kk-row="' . $path . '">' . substr($row, 4);
            }
            if ($row !== '' && !empty($native['source'])) {
                $row = '<tr data-kk-track-block="' . $path . '"' . substr($row, 3);
            }
            if (in_array($type, ['coupon', 'timeline', 'review'], true)
                || ($type === 'products' && str_starts_with($block['relation'] ?? '', 'order_'))) {
                $row = Commerce::slot($block, $row, $editing);
            }
            if ($row !== '') {
                $rows[] = $this->wrapBlock($row, $condition, $conditions, $tracking, $sample, $editing);
            }
            if ($part !== '') {
                $parts[] = $this->wrapBlock($part, $condition, $conditions, $tracking, $sample, $editing);
            }
        }

        return [implode("\n", $rows), implode("\n\n", $parts)];
    }

    private function wrapBlock(
        string $value,
        string $condition,
        array $rules,
        bool $tracking,
        ?array $sample,
        bool $editing
    ): string {
        if ($sample !== null || $editing) {
            return $value;
        }
        $value = $this->conditional($value, $condition, $sample);
        if ($rules) {
            $value = Runtime::conditional($value, $rules);
        }

        return $tracking ? Runtime::trackingLink($value) : $value;
    }

    private function renderBlock(
        array $block,
        array $theme,
        array $rules,
        array $native,
        ?array $sample,
        string $path,
        int $containerWidth,
        bool &$firstHeading,
        int &$position,
        array &$warnings
    ): array {
        $type = $block['type'];
        [$text, $plain] = $this->blockCopy($block, 'text', $sample, $native);
        [$secondary, $plainSecondary] = $this->blockCopy($block, 'secondary', $sample, $native);
        $align = $block['align'] ?: ($theme['direction'] === 'rtl' ? 'right' : 'left');
        $background = $block['background'] ?: $theme['surface'];
        $color = $block['color'] ?: $theme[in_array($type, ['note', 'links'], true) ? 'muted' : 'ink'];
        $fontSize = $this->fontSize($block);
        $padding = $block['padding'];
        $nested = str_contains($path, '.');
        $side = $nested ? self::NESTED_SIDE_PADDING : self::BLOCK_SIDE_PADDING;
        $contentWidth = max(1, $containerWidth - 2 * $side);
        $style = "padding:{$padding}px {$side}px;text-align:$align;background-color:$background;color:$color;";
        $style .= 'font-family:' . Styles::font($theme) . ';';
        $style .= "font-size:{$fontSize}px;line-height:1.55;word-wrap:break-word;overflow-wrap:anywhere;";
        $cell = '<td class="' . ($nested ? 'kk-nested-pad' : 'kk-pad') . '" bgcolor="' . $background
            . '" align="' . $align . '" style="' . $style . '">';

        if (isset($block['columns'])) {
            [$element, $part] = $this->nestedColumns(
                $block['columns'], $theme, $rules, $native, $sample, $path, $contentWidth, $firstHeading, $position, $warnings
            );

            return ['<tr>' . $cell . $element . '</td></tr>', $part];
        }

        if (in_array($type, ['native', 'products', 'sales_section', 'coupon', 'timeline', 'review'], true)) {
            $relation = $block['relation'] ?? 'manual';
            $commerce = in_array($type, ['coupon', 'timeline', 'review'], true) || str_starts_with($relation, 'order_');
            $fragment = match (true) {
                $type === 'native' => (string) ($native['body'] ?? ''),
                $type === 'sales_section' => Formatter::slot($block['section']),
                $commerce => Commerce::CONTENT,
                default => (string) ($native['products'][$relation === 'manual' ? $block['skus'] : $relation . ':' . $block['skus']] ?? ''),
            };
            if ($sample !== null) {
                $fragment = $this->removeSampleDirectives($fragment);
            }
            if (trim($fragment) === '') {
                return ['', ''];
            }

            $class = in_array($type, ['native', 'sales_section'], true) ? 'kk-native' : 'kk-' . $type;
            $title = ($type === 'products' || $commerce) && $text !== ''
                ? '<p style="font-size:20px;font-weight:bold;margin:0 0 12px;">' . $text . '</p>'
                : '';
            $fragmentText = ($commerce || $type === 'sales_section') ? '' : $this->plainText->convert($fragment);

            return [
                '<tr>' . $cell . '<div class="' . $class . '">' . $title . $fragment . '</div></td></tr>',
                $type === 'products' ? trim($plain . "\n" . $fragmentText) : $fragmentText,
            ];
        }

        $class = match ($type) {
            'columns' => 'kk-columns',
            'links' => 'kk-link',
            default => 'kk-' . $type,
        };
        $custom = $rules['.' . $class] ?? [];
        $element = match ($type) {
            'heading' => $this->heading($text, $fontSize, $firstHeading, $custom),
            'text' => $this->paragraph($text, $custom, isset($block['rich']['text']) || !empty($native['interactive'])),
            'button' => $this->button($text, $plain, $block, $theme, $align, $sample, $custom),
            'image' => $this->image($block, $contentWidth, $sample, $custom),
            'divider' => '<div aria-hidden="true" class="kk-divider" style="'
                . $this->style(
                    [
                        'border-top' => max(1, min(8, $block['size'])) . 'px solid '
                            . ($block['color'] ?: $theme['muted']),
                        'height' => '0',
                        'line-height' => '0',
                        'font-size' => '0',
                    ],
                    $custom
                ) . '">&nbsp;</div>',
            'spacer' => '<div aria-hidden="true" style="height:' . min(96, $block['size'])
                . 'px;line-height:' . min(96, $block['size']) . 'px;font-size:1px;">&nbsp;</div>',
            'columns' => $this->columns($text, $secondary, $align, $theme['direction'], $custom),
            'brand' => $this->brand($text, $secondary, $theme, $custom),
            'note' => $this->note($text, $secondary, $theme, $align, $custom),
            'links' => $this->links($text, $secondary, $block, $theme, $sample, $custom),
        };

        $label = $plain === '' ? (string) __('Visit the store') : $plain;
        $part = match ($type) {
            'button' => $this->plainLink($label, $block['url'], $sample),
            'links' => $this->plainLink($label, $block['url'] ?: '@store', $sample)
                . ($plainSecondary === '' ? '' : "\n" . $this->plainLink($plainSecondary, '@account', $sample)),
            'image' => $block['url'] === '' ? $plain : $this->plainLink($label, $block['url'], $sample),
            'columns', 'brand', 'note' => trim($plain . "\n" . $plainSecondary),
            'divider', 'spacer' => '',
            default => $plain,
        };

        return [$element === '' ? '' : '<tr>' . $cell . $element . '</td></tr>', $part];
    }

    private function blockCopy(array $block, string $field, ?array $sample, array $native): array
    {
        if (isset($block['rich'][$field])) {
            $campaign = $native['campaign'];
            [$html, $plain] = RichText::render(
                $block['rich'][$field],
                fn(string $text, string $context) => $this->content($text, $sample, $context, true),
                fn(string $url, bool $image) => $this->address($campaign && !$image
                    ? $this->tagDestination($url, $campaign) : $url, $sample),
                fn(string $label, string $url) => $this->plainLink(
                    $label, $campaign ? $this->tagDestination($url, $campaign) : $url, $sample
                )
            );
        } else {
            $html = $this->content($block[$field], $sample, 'html');
            $plain = $this->content($block[$field], $sample);
        }
        $scope = Validator::richScope($block['type'], $field);
        $show = $field === 'text' || $html !== '' || in_array($block['type'], ['columns', 'note', 'brand'], true);
        if (!empty($native['interactive']) && $scope !== '' && $show) {
            $tag = $scope === 'flow' ? 'div' : 'span';
            $html = '<' . $tag . ' data-kk-edit="' . $field . '">' . $html . '</' . $tag . '>';
        }

        return [$html, $plain];
    }

    private function paragraph(string $text, array $custom, bool $isRich): string
    {
        $tag = $isRich ? 'div' : 'p';

        return '<' . $tag . ' class="kk-text" style="' . $this->style(['margin' => '0'], $custom) . '">'
            . $text . '</' . $tag . '>';
    }

    private function nestedColumns(
        array $columns,
        array $theme,
        array $rules,
        array $native,
        ?array $sample,
        string $path,
        int $contentWidth,
        bool &$firstHeading,
        int &$position,
        array &$warnings
    ): array {
        $cells = '';
        $parts = [];
        foreach ($columns as $index => $column) {
            $lane = $path . '.' . $index;
            $width = $column['width'];
            $laneWidth = intdiv($contentWidth * $width, 100);
            [$rows, $part] = $this->renderRows(
                $column['blocks'], $theme, $rules, $native, $sample, $lane . '.', $laneWidth, $firstHeading, $position, $warnings
            );
            $target = !empty($native['interactive']) ? ' data-kk-lane="' . $lane . '"' : '';
            $cells .= '<td class="kk-column' . ($index ? ' kk-second' : '') . '" valign="top" width="' . $width
                . '%" style="width:' . $width . '%;"' . $target . '>'
                . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"'
                . ' style="width:100%;table-layout:fixed;">' . $rows . '</table></td>';
            $parts[] = $part;
        }

        return [
            '<table role="presentation" class="kk-columns" width="100%" cellpadding="0" cellspacing="0" border="0"'
                . ' style="table-layout:fixed;"><tr>' . $cells . '</tr></table>',
            trim(implode("\n\n", $parts)),
        ];
    }

    private function heading(string $text, int $size, bool $first, array $custom): string
    {
        $tag = $first ? 'h1' : 'h2';

        return '<' . $tag . ' class="kk-heading" style="'
            . $this->style(
                ['margin' => '0', 'font-size' => $size . 'px', 'font-weight' => 'bold', 'line-height' => '1.25'],
                $custom
            ) . '">' . $text . '</' . $tag . '>';
    }

    private function button(
        string $text,
        string $plain,
        array $block,
        array $theme,
        string $align,
        ?array $sample,
        array $custom
    ): string {
        $destination = $this->address($block['url'], $sample);
        $background = $custom['background-color'] ?? ($block['background'] ?: $theme['accent']);
        $textColor = $block['color'] ?: $this->contrastingText($background);
        $text = $plain === '' ? $this->escape((string) __('Visit the store')) : $text;
        $style = $this->style([
            'background-color' => $background, 'color' => $textColor,
            'border-radius' => $theme['radius'] . 'px', 'display' => 'inline-block',
            'font-weight' => 'bold', 'line-height' => '1.45', 'padding' => '13px 22px',
            'text-decoration' => 'none', 'text-align' => 'center',
        ], $custom);

        return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="' . $align
            . '"><tr><td bgcolor="' . strtoupper($background) . '" style="mso-padding-alt:13px 22px;border-radius:'
            . ($custom['border-radius'] ?? $theme['radius'] . 'px') . ';">'
            . '<a class="kk-button" href=\'' . $destination . '\' style="' . $style . '">' . $text . '</a>'
            . '</td></tr></table>';
    }

    private function image(array $block, int $contentWidth, ?array $sample, array $custom): string
    {
        $source = $this->address($block['src'], $sample);
        if ($source === '') {
            return '';
        }

        $width = max(1, min($contentWidth, $block['size']));
        $alt = $this->content($block['text'], $sample, 'attribute');
        $style = $this->style(
            ['width' => $width . 'px', 'max-width' => '100%', 'height' => 'auto', 'border' => '0'],
            $custom
        );
        $dark = $this->address($block['dark_src'] ?? '', $sample);
        $attributes = ' alt="' . $alt . '" width="' . $width . '" style="';
        $lightClass = $dark === '' ? '' : ' kk-image-light';
        $image = '<img class="kk-image' . $lightClass . '" src=' . "'" . $source . "'" . $attributes . $style . '">';
        if ($dark !== '') {
            $image .= '<!--[if !mso]><!--><img class="kk-image kk-image-dark" src=' . "'" . $dark . "'"
                . $attributes . $style . 'display:none;mso-hide:all;"><!--<![endif]-->';
        }
        if ($block['url'] === '') {
            return $image;
        }

        return '<a href=\'' . $this->address($block['url'], $sample) . '\'>' . $image . '</a>';
    }

    private function columns(string $text, string $secondary, string $align, string $direction, array $custom): string
    {
        $firstGutter = $direction === 'rtl' ? 'left' : 'right';
        $secondGutter = $direction === 'rtl' ? 'right' : 'left';

        return '<table role="presentation" class="kk-columns" width="100%" cellpadding="0" cellspacing="0" border="0"'
            . ' style="' . $this->style([], $custom) . '"><tr>'
            . '<td class="kk-column kk-first" valign="top" width="50%" align="' . $align
            . '" style="width:50%;padding-' . $firstGutter . ':12px;">' . $text . '</td>'
            . '<td class="kk-column kk-second" valign="top" width="50%" align="' . $align
            . '" style="width:50%;padding-' . $secondGutter . ':12px;">' . $secondary . '</td></tr></table>';
    }

    private function brand(string $text, string $secondary, array $theme, array $custom): string
    {
        $color = $theme['muted'];

        return '<div class="kk-brand" style="' . $this->style(['font-weight' => 'bold'], $custom) . '">'
            . $text . ($secondary === '' ? '' : '<div style="font-size:14px;font-weight:normal;color:'
                . $color . ';">' . $secondary . '</div>') . '</div>';
    }

    private function note(string $text, string $secondary, array $theme, string $align, array $custom): string
    {
        $border = $theme['direction'] === 'rtl' ? 'border-right' : 'border-left';
        $style = $this->style([
            'padding' => '12px 16px', $border => '3px solid ' . $theme['accent'],
            'background-color' => $theme['background'], 'border-radius' => '6px',
            'text-align' => $align,
        ], $custom);

        return '<div class="kk-note" style="' . $style . '">' . $text
            . ($secondary === '' ? '' : '<div style="margin-top:5px;">' . $secondary . '</div>') . '</div>';
    }

    private function links(
        string $text,
        string $secondary,
        array $block,
        array $theme,
        ?array $sample,
        array $custom
    ): string {
        $text = $text === '' ? $this->escape((string) __('Visit the store')) : $text;
        $style = $this->style([
            'color' => $block['color'] ?: $theme['accent'],
            'text-decoration' => 'underline',
            'font-weight' => 'bold',
        ], $custom);
        $link = '<a class="kk-link" href=\'' . $this->address($block['url'] ?: '@store', $sample)
            . '\' style="' . $style . '">' . $text . '</a>';
        if ($secondary !== '') {
            $link .= '<span aria-hidden="true" style="padding:0 10px;">&middot;</span>'
                . '<a class="kk-link" href=\'' . $this->address('@account', $sample)
                . '\' style="' . $style . '">' . $secondary . '</a>';
        }

        return $link;
    }

    /** Only merchant-selected campaign links are tagged. Never rewrite a native action URL. */
    private function tagDestination(string $url, string $campaign): string
    {
        $query = 'utm_source=store&utm_medium=email&utm_campaign=' . $campaign;
        if ($url === '@store') {
            return '@store?' . $query;
        }
        if (!str_starts_with($url, 'https://') || preg_match('/[?&]utm_/i', $url)) {
            return $url;
        }
        [$base, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        return $base . (str_contains($base, '?') ? '&' : '?') . $query
            . ($fragment !== null ? '#' . $fragment : '');
    }

    private function address(string $address, ?array $sample, bool $escape = true): string
    {
        if (str_starts_with($address, '@store?')) {
            return $this->address('@store', $sample, $escape) . '?' .
                ($escape ? $this->escape(substr($address, 7)) : substr($address, 7));
        }
        if ($sample === null) {
            if (str_starts_with($address, '@media/')) {
                return '{{media url="' . substr($address, 7) . '"}}';
            }
            $address = match ($address) {
                '@store' => '{{store url=""}}',
                '@account' => '{{store url="customer/account"}}',
                '@tracking' => $escape ? '{{var kk_tracking.url|escape}}' : '{{var kk_tracking.url|raw}}',
                '@logo' => '{{var logo_url|escape:htmlentities}}',
                default => $address,
            };
            if (str_starts_with($address, '{{')) {
                return $address;
            }
        } else {
            $address = match ($address) {
                '@store' => $this->sampleUrl($sample, 'store.url') ?: 'https://example.com/',
                '@account' => $this->sampleUrl($sample, 'account.url') ?: 'https://example.com/customer/account/',
                '@tracking' => $this->sampleUrl($sample, 'kk_tracking.url'),
                '@logo' => $this->sampleUrl($sample, 'logo_url'),
                default => str_starts_with($address, '@media/') ? '' : $address,
            };
        }

        return $escape ? $this->escape($address) : $address;
    }

    private function sampleUrl(array $sample, string $key): string
    {
        $value = $this->sampleValue($sample, $key);

        return is_string($value) && Validator::isHttpsUrl($value) ? $value : '';
    }

    private function plainLink(string $label, string $url, ?array $sample): string
    {
        return $label . ' <' . $this->address($url, $sample, false) . '>';
    }

    private function conditional(string $content, string $condition, ?array $sample): string
    {
        if ($condition === '' || $sample !== null) {
            return $content;
        }

        return '{{depend ' . $condition . '}}' . $content . '{{/depend}}';
    }

    private function content(string $value, ?array $sample, string $context = 'plain', bool $singleLine = false): string
    {
        $parts = preg_split('/\[\[(' . Validator::TOKEN_PATH . ')\]\]/', $value, -1, PREG_SPLIT_DELIM_CAPTURE);
        $result = '';
        foreach ($parts as $index => $part) {
            if ($index % 2 === 1) {
                if ($sample === null) {
                    $result .= '{{var ' . $part . ($context === 'attribute' ? '|escape:htmlentities}}' : '|escape}}');
                    continue;
                }
                $replacement = $this->sampleValue($sample, $part);
                $part = is_scalar($replacement)
                    ? $this->sampleText((string) $replacement, $singleLine || $context === 'attribute')
                    : '';
            }
            if ($context === 'attribute') {
                $part = str_replace(["\n", "\t"], ' ', $part);
            }
            $result .= $context === 'plain' ? $part : $this->escape($part);
        }

        return $context === 'html' && !$singleLine ? str_replace("\n", "<br>\n", $result) : $result;
    }

    private function sampleValue(array $sample, string $key): mixed
    {
        if (array_key_exists($key, $sample)) {
            return $sample[$key];
        }
        $value = $sample;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return '';
            }
            $value = $value[$part];
        }

        return $value;
    }

    private function sampleText(string $text, bool $singleLine): string
    {
        $text = $this->removeSampleDirectives($text);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', ' ', $text)
            ?? '';

        return $singleLine ? trim($text) : $text;
    }

    private function removeSampleDirectives(string $text): string
    {
        $text = preg_replace('/\{\{[^{}]*\}\}/s', '', $text) ?? '';

        return str_replace('{{', '', $text);
    }

    private function checkedSubject(string $subject): void
    {
        if (
            !mb_check_encoding($subject, 'UTF-8') || mb_strlen($subject) > Validator::SUBJECT_LIMIT
            || preg_match('/[\p{Cc}\x{2028}\x{2029}]/u', $subject)
        ) {
            throw new LocalizedException(__('The compiled subject must fit on one line with up to 200 characters.'));
        }
    }

    private function fontSize(array $block): int
    {
        return $block['type'] === 'heading'
            ? max(18, min(60, $block['size']))
            : max(12, min(32, $block['size']));
    }

    private function escape(string $value): string
    {
        return strtr(htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), ['{' => '&#123;', '}' => '&#125;']);
    }

    private function style(array $defaults, array $custom): string
    {
        return Styles::serialize(array_replace($defaults, $custom));
    }

    private function advise(array $block, array $theme, array $rules, int $position, array &$warnings): void
    {
        $type = $block['type'];
        if ($type === 'image' && $block['text'] === '') {
            $warnings[] = (string) __('Block %1 has no image alternative text.', $position);
        }
        if ($type === 'image' && $block['size'] > $theme['width'] - 2 * self::BLOCK_SIDE_PADDING && $block['size'] !== 552) {
            $warnings[] = (string) __('Block %1 uses an image width larger than the email’s content area.', $position);
        }
        if (in_array($type, ['image', 'divider', 'spacer'], true)) {
            return;
        }

        $selector = $type === 'links' ? '.kk-link' : '.kk-' . $type;
        $custom = $rules[$selector] ?? [];
        $background = $custom['background-color'] ?? match ($type) {
            'button' => $block['background'] ?: $theme['accent'],
            'note' => $theme['background'],
            default => $block['background'] ?: $theme['surface'],
        };
        $color = $custom['color'] ?? ($block['color'] ?: match ($type) {
            'button' => $this->contrastingText($background),
            'links' => $theme['accent'],
            'note' => $theme['muted'],
            default => $theme['ink'],
        });
        if ($this->contrast($color, $background) < 4.5) {
            $warnings[] = (string) __('Block %1 may have insufficient text contrast.', $position);
        }
    }

    private function contrastingText(string $background): string
    {
        return $this->contrast('#FFFFFF', $background) >= $this->contrast('#000000', $background)
            ? '#FFFFFF'
            : '#000000';
    }

    private function contrast(string $a, string $b): float
    {
        $first = $this->luminance($a);
        $second = $this->luminance($b);

        return (max($first, $second) + 0.05) / (min($first, $second) + 0.05);
    }

    private function luminance(string $color): float
    {
        $values = array_map(static function (string $channel): float {
            $value = hexdec($channel) / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($color, 1), 2));

        return $values[0] * 0.2126 + $values[1] * 0.7152 + $values[2] * 0.0722;
    }

    private function document(
        array $theme,
        string $preheader,
        string $rows,
        string $nativeCss,
        string $customCss,
        string $marker,
        string $source,
        ?array $sample
    ): string
    {
        $direction = $theme['direction'];
        $background = $theme['background'];
        $surface = $theme['surface'];
        $width = $theme['width'];
        $radius = $theme['radius'];
        $font = Styles::font($theme);
        $ink = $theme['ink'];
        $muted = $theme['muted'];
        $accent = $theme['accent'];
        $preview = $preheader === '' ? '' : '<div aria-hidden="true" style="display:none;font-size:1px;'
            . 'line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;mso-hide:all;">'
            . $preheader . str_repeat('&nbsp;&zwnj;', 24) . '</div>';

        $actionText = $this->contrastingText($accent);
        $head = <<<HTML
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<style type="text/css">
:root { color-scheme: light; supported-color-schemes: light; }
.kk-email table { border-spacing: 0; mso-table-lspace: 0pt; mso-table-rspace: 0pt; }
.kk-email img { -ms-interpolation-mode: bicubic; }
.kk-email .kk-image-dark { display:none; }
.kk-email.kk-dark-sim .kk-image-dark,.kk-dark-sim .kk-email .kk-image-dark { display:inline-block !important; }
.kk-email.kk-dark-sim .kk-image-light,.kk-dark-sim .kk-email .kk-image-light { display:none !important; }
.kk-email p { Margin: 0 0 12px; }
.kk-email .kk-divider { height: 0; line-height: 0; font-size: 0; }
.kk-email .kk-native table { max-width: 100%; }
.kk-email .kk-native img { height: auto; max-width: 100%; }
.kk-email .kk-native p { margin: 0 0 12px; }
.kk-email .kk-native h1, .kk-email .kk-native h2, .kk-email .kk-native h3 { line-height: 1.25; }
.kk-email .kk-native a { color: $accent; }
.kk-email .kk-native .email-items, .kk-email .kk-native .order-details { width: 100%; }
.kk-email .kk-native .order-details td { padding: 8px; vertical-align: top; }
.kk-email .kk-native .order-details h3 { font-size: 15px; margin: 0 0 6px; }
.kk-email .kk-native .email-summary h1 { font-size: 22px; margin: 18px 0 4px; }
.kk-email .kk-native .button .inner-wrapper td { background: $accent; border-radius: 6px; }
.kk-email .kk-native .button .inner-wrapper a {
  display: inline-block; padding: 12px 20px; color: $actionText; font-weight: bold; text-decoration: none;
}
.kk-email .kk-native th { background-color: $background; color: $ink; text-align: start; }
.kk-email .kk-native th, .kk-email .kk-native td { word-wrap: break-word; overflow-wrap: anywhere; }
.kk-email .kk-native .email-items th, .kk-email .kk-native .email-items td { padding: 8px; border-bottom: 1px solid $background; }
.kk-email .kk-native .email-items th:last-child, .kk-email .kk-native .email-items td:last-child {
  word-wrap: normal; overflow-wrap: normal; word-break: normal;
}
.kk-email .kk-native .item-options, .kk-email .kk-native .sku { color: $muted; }
@media only screen and (max-width: 520px) {
  .kk-email .kk-outer { padding: 8px 0 !important; }
  .kk-email .kk-pad { padding-right: 16px !important; padding-left: 16px !important; }
  .kk-email .kk-column { display: block !important; width: auto !important; padding: 0 !important; }
  .kk-email .kk-column.kk-second { padding-top: 12px !important; }
  .kk-email .kk-native .order-details > tbody > tr > td { display: block !important; width: auto !important; }
  .kk-email .kk-native .email-items { table-layout: fixed; }
  .kk-email .kk-native .email-items th, .kk-email .kk-native .email-items td { padding: 5px 3px; }
  .kk-email .kk-native .email-items th:last-child, .kk-email .kk-native .email-items td:last-child {
    word-wrap: break-word !important; overflow-wrap: anywhere !important;
  }
}
</style>
<style type="text/css">
@media (prefers-color-scheme: dark) {
  .kk-email .kk-image-dark { display:inline-block !important; }
  .kk-email .kk-image-light { display:none !important; }
}
</style>
<style type="text/css">
$nativeCss
$customCss
</style>
HTML;
        $table = <<<HTML
<table role="presentation" class="kk-email" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="$background" dir="$direction" style="width:100%;background-color:$background;">
<tr><td class="kk-outer" align="center" style="padding:24px 12px;">
<!--[if mso]><table role="presentation" width="$width" align="center" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" align="center" bgcolor="$surface"
style="width:100%;max-width:{$width}px;table-layout:fixed;background-color:$surface;border-radius:{$radius}px;overflow:hidden;">
$rows
</table>
<!--[if mso]></td></tr></table><![endif]-->
</td></tr>
</table>
HTML;
        if ($source !== '') {
            $event = '<table class="kk-email" role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"'
                . ' style="width:100%;table-layout:fixed;">' . $rows . '</table>';
            return HtmlSource::render(
                $source, $theme, $head, $marker . $preview, ['design' => $table, 'event' => $event],
                fn(string $value, bool $attribute) => $this->content($value, $sample, $attribute ? 'attribute' : 'html', true),
                fn(string $value) => $this->address($value, $sample)
            );
        }

        return <<<HTML
<!doctype html>
<html dir="$direction">
<head>
$head
</head>
<body dir="$direction" style="margin:0;padding:0;background-color:$background;color:$ink;font-family:$font;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%;">
$marker
$preview
$table
</body>
</html>
HTML;
    }
}
