<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Migration;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use KramKit\EmailTemplates\Model\Design\Validator;

final class Converter
{
    private const MAX_BLOCKS = 59;
    private const MAX_TEXT_BYTES = 8500;
    private const SKIP = [
        'script', 'style', 'head', 'title', 'meta', 'link', 'base', 'iframe', 'object',
        'embed', 'svg', 'math', 'form', 'input', 'textarea', 'button', 'noscript',
    ];

    private const INLINE = ['b', 'em', 'font', 'i', 's', 'small', 'span', 'strong', 'sub', 'sup', 'u'];
    private const FORMATTING = ['b', 'em', 'i', 's', 'strong', 'u'];

    public function convert(
        array $row, array $event, string $source, int $storeId, array $variables = [], bool $archive = false,
        ?array $native = null
    ): array {
        $tokens = new Directives($event['tokens'], $variables, $source, $archive);
        $name = $this->singleLine((string) ($row['template_code'] ?? ''), $tokens);
        $name = trim(str_replace(['<', '>'], '', $name));
        $body = mb_scrub((string) ($row['template_text'] ?? ''), 'UTF-8');
        // Preserve the storefront's complete event once when importing an unmodified Magento copy.
        if (isset($native['body'], $native['subject'], $native['styles'])
            && $native['subject'] === (string)($row['template_subject'] ?? '')
            && $native['styles'] === (string)($row['template_styles'] ?? '')
            && $native['body'] !== '') {
            $inner = preg_replace([
                '~^\s*\{\{template\s+config_path\s*=\s*["\']design/email/header_template["\']\s*\}\}~i',
                '~\{\{template\s+config_path\s*=\s*["\']design/email/footer_template["\']\s*\}\}\s*$~i',
            ], '', $body);
            if (trim((string)$inner) === $native['body']) {
                return [
                    'document' => [
                        'name' => mb_substr($name, 0, 110) ?: (string) __('Imported email %1', (int)$row['template_id']),
                        'source' => $source, 'store_id' => $storeId, 'scope' => 'stores',
                        'design' => ['subject' => '', 'blocks' => [['type' => 'native']]], 'mail' => [],
                    ],
                    'warnings' => [],
                ];
            }
        }
        $subject = $this->singleLine($tokens->text((string) ($row['template_subject'] ?? '')), $tokens);
        $theme = Validator::THEME;
        $rules = [];
        $blocks = [];
        $preheader = '';

        if ((int) ($row['template_type'] ?? 2) === 1) {
            $body = nl2br(htmlspecialchars($body, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
        }
        $html = $tokens->withoutHidden($tokens->protect($body));
        $document = new DOMDocument();
        // Non-network parsing only. Neither DOM markup nor attributes are used as rendered HTML.
        if ($document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            $bodyNode = $document->getElementsByTagName('body')->item(0);
            $css = (string) ($row['template_styles'] ?? '');
            foreach ($document->getElementsByTagName('style') as $stylesheet) {
                $css .= "\n" . $stylesheet->textContent;
            }
            $rules = $this->rules($css, $tokens);
            $this->theme($document, $bodyNode, $rules, $theme, $tokens);
            if ($bodyNode instanceof DOMElement) {
                $this->walk($bodyNode, $tokens, $rules, $blocks, $preheader);
            }
        }

        $budget = self::MAX_TEXT_BYTES;
        $result = [];
        $native = false;
        foreach ($blocks as $block) {
            if ($block['type'] === 'native' && !$native) {
                $result[] = $block;
                $native = true;
                continue;
            }
            if ($block['type'] === 'native' || count($result) >= self::MAX_BLOCKS || $budget <= 0) {
                continue;
            }
            $text = $block['text'] ?? '';
            $block['text'] = $this->limit($text, min(2000, $budget), $tokens);
            if ($block['text'] !== $text) {
                unset($block['rich']);
            }
            $budget -= strlen($block['text']);
            $result[] = $block;
        }
        if (count($result) < count($blocks)) {
            $tokens->warn('The legacy message exceeded the draft block or text limit. Compare the copy with the original.');
        }
        if (!$native) {
            $result[] = ['type' => 'native'];
            $tokens->warn('The standard Magento event block was added to retain required content and actions. Review repeated copy.');
        }

        return [
            'document' => [
                'name' => mb_substr($name, 0, 110) ?: (string) __('Imported email %1', (int) $row['template_id']),
                'source' => $source,
                'store_id' => $storeId,
                'scope' => 'stores',
                'design' => [
                    'subject' => $this->limit($subject, Validator::SUBJECT_LIMIT, $tokens, true),
                    'preheader' => $this->limit($preheader, 180, $tokens),
                    'theme' => $theme,
                    'blocks' => $result,
                ],
                'mail' => [],
            ],
            'warnings' => $tokens->warnings(),
        ];
    }

    private function walk(
        DOMElement $node,
        Directives $tokens,
        array $rules,
        array &$blocks,
        string &$preheader,
        array $inherited = [],
        string $type = 'text'
    ): void {
        if (count($blocks) > self::MAX_BLOCKS) {
            $tokens->warn('The legacy message exceeded the draft block limit. Compare the copy with the original.');
            return;
        }

        $tag = strtolower($node->tagName);
        if (in_array($tag, self::SKIP, true)) {
            $tokens->warn('Unsupported HTML elements were dropped from the legacy message.');
            return;
        }
        $style = $this->style($node, $rules, $tokens);
        if (
            preg_match('/(?:^|[\s_-])preheader(?:$|[\s_-])/i', $node->getAttribute('class') . ' ' . $node->getAttribute('id'))
            && $preheader === ''
        ) {
            $preheader = $this->singleLine($tokens->text($node->textContent, true), $tokens);
            return;
        }
        if ($this->hidden($node, $style)) {
            $tokens->warn('Hidden legacy content was omitted.');
            return;
        }
        $styles = array_replace($inherited, $this->blockStyle($node, $style));
        $type = preg_match('/\Ah[1-6]\z/', $tag) ? 'heading' : $type;
        $run = $formatted = '';
        $rich = false;
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $value = preg_replace('/\s+/u', ' ', $child->data) ?? '';
                foreach ($tokens->split($value) as $part) {
                    if ($tokens->isNative($part)) {
                        $this->flush($run, $formatted, $rich, $type, $styles, $tokens, $blocks);
                        if (!in_array('native', array_column($blocks, 'type'), true)) {
                            $blocks[] = ['type' => 'native'];
                            if (!$tokens->standardItems($part)) {
                                $tokens->warn('Legacy sales sections were mapped to the standard Magento event block.');
                            }
                        } else {
                            $tokens->warn('Multiple legacy sales sections were combined in one Magento event block.');
                        }
                    } else {
                        $literal = $tokens->text($part, true);
                        $run .= $literal;
                        $formatted .= htmlspecialchars($tokens->clean($literal), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    }
                }
                continue;
            }
            if (!$child instanceof DOMElement) {
                continue;
            }
            $childTag = strtolower($child->tagName);
            if ($childTag === 'br') {
                $run .= "\n";
                $formatted .= '<br>';
                continue;
            }
            if (in_array($childTag, self::INLINE, true) && !$child->hasAttributes() && $child->childNodes->length === 1
                && $child->firstChild instanceof DOMText
                && !array_filter($tokens->split($child->textContent), $tokens->isNative(...))
            ) {
                $literal = $tokens->text(preg_replace('/\s+/u', ' ', $child->textContent) ?? '', true);
                $run .= $literal;
                $escaped = htmlspecialchars($tokens->clean($literal), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                if (in_array($childTag, self::FORMATTING, true)) {
                    $formatted .= '<' . $childTag . '>' . $escaped . '</' . $childTag . '>';
                    $rich = true;
                } else {
                    $formatted .= $escaped;
                }
                continue;
            }
            $this->flush($run, $formatted, $rich, $type, $styles, $tokens, $blocks);
            if (count($blocks) >= self::MAX_BLOCKS) {
                $tokens->warn('The legacy message exceeded the draft block limit. Compare the copy with the original.');
                return;
            }

            if (!in_array($childTag, ['a', 'img', 'hr'], true)) {
                $this->walk($child, $tokens, $rules, $blocks, $preheader, $styles, $type);
                continue;
            }
            $childStyle = $this->style($child, $rules, $tokens);
            if ($this->hidden($child, $childStyle)) {
                $tokens->warn('Hidden legacy content was omitted.');
            } elseif ($childTag === 'hr') {
                $blocks[] = ['type' => 'divider'] + $this->blockStyle($child, $childStyle);
            } else {
                $this->media($child, $rules, $styles, $tokens, $blocks);
            }
        }
        $this->flush($run, $formatted, $rich, $type, $styles, $tokens, $blocks);
    }

    private function media(DOMElement $node, array $rules, array $styles, Directives $tokens, array &$blocks): void
    {
        $link = $node->tagName === 'a';
        $url = $link ? $tokens->address($node->getAttribute('href'), false) : '';
        $image = $link ? $node->getElementsByTagName('img')->item(0) : $node;
        if ($link && $url === '') {
            $tokens->warn('An unsupported link or dynamic action was omitted. Check the standard event block for required actions.');
        }
        if ($image instanceof DOMElement) {
            $src = $tokens->address($image->getAttribute('src'), true);
            $style = $this->style($image, $rules, $tokens);
            if ($src !== '' && !$this->hidden($image, $style)) {
                $width = $this->pixels($style['width'] ?? $image->getAttribute('width'));
                $block = [
                    'type' => 'image', 'src' => $src, 'url' => $url,
                    'text' => $this->singleLine($tokens->text($image->getAttribute('alt'), true), $tokens),
                ];
                if ($width !== null) {
                    $block['size'] = max(1, min(1200, $width));
                }
                unset($styles['size']);
                $blocks[] = $block + $this->blockStyle($image, $style) + $styles;
                return;
            }
            $tokens->warn('One or more unsupported image sources were omitted. Upload replacements in the editor.');
        }
        if ($link) {
            $label = $this->singleLine($tokens->text($node->textContent, true), $tokens);
            if ($label !== '') {
                $block = $url === '' ? ['type' => 'text'] : ['type' => 'button', 'url' => $url];
                $blocks[] = $block + ['text' => $label] + $this->blockStyle($node, $this->style($node, $rules, $tokens)) + $styles;
            }
        }
    }

    private function flush(
        string &$text, string &$formatted, bool &$rich, string $type, array $style, Directives $tokens, array &$blocks
    ): void
    {
        $lines = array_map(fn (string $line): string => trim($tokens->clean($line)), explode("\n", $text));
        $text = trim(implode("\n", $lines));
        if ($text !== '') {
            $block = ['type' => $type, 'text' => $text] + $style;
            if ($rich && strlen($formatted) <= 12000 && substr_count($formatted, '<') < 220) {
                $block['rich'] = ['text' => trim($formatted)];
            }
            $blocks[] = $block;
        }
        $text = $formatted = '';
        $rich = false;
    }

    private function singleLine(string $text, Directives $tokens): string
    {
        return trim($tokens->clean(preg_replace('/\s+/u', ' ', mb_scrub($text, 'UTF-8')) ?? ''));
    }

    private function limit(string $text, int $limit, Directives $tokens, bool $subject = false): string
    {
        $result = '';
        foreach (preg_split('/(\[\[' . Validator::TOKEN_PATH . '\]\])/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) as $index => $part) {
            $remaining = $limit - mb_strlen($result);
            $length = mb_strlen($part) + ($subject && $index % 2 ? 11 : 0);
            if ($length > $remaining) {
                if ($index % 2 === 0) {
                    $result .= mb_substr($part, 0, $remaining);
                }
                $tokens->warn('Legacy copy was shortened to fit a draft field. Compare it with the original.');
                break;
            }
            if ($subject && $index % 2) {
                $limit -= 11;
            }
            $result .= $part;
        }
        return $result;
    }

    private function style(DOMElement $node, array $rules, Directives $tokens): array
    {
        $classes = preg_split('/\s+/', trim($node->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY);
        $tag = strtolower($node->tagName);
        $style = $rules[$tag] ?? [];
        foreach ($classes as $class) {
            $class = strtolower($class);
            $style = array_replace($style, $rules['.' . $class] ?? [], $rules[$tag . '.' . $class] ?? []);
        }
        if ($node->hasAttribute('id')) {
            $style = array_replace($style, $rules['#' . strtolower($node->getAttribute('id'))] ?? []);
        }
        return array_replace($style, $this->declarations($node->getAttribute('style'), $tokens));
    }

    private function declarations(string $css, Directives $tokens): array
    {
        $styles = [];
        foreach (explode(';', $css) as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$property, $value] = array_pad(explode(':', strtolower($line), 2), 2, '');
            $property = trim($property);
            if (!in_array($property, [
                'color', 'background', 'background-color', 'text-align', 'font-size', 'font-family',
                'width', 'max-width', 'padding', 'padding-top', 'border-radius', 'direction', 'display', 'visibility',
            ], true)) {
                $tokens->warn('Unsupported legacy CSS declarations and layout details were omitted.');
                continue;
            }
            $styles[$property] = trim(str_replace('!important', '', $value));
        }
        return $styles;
    }

    private function rules(string $css, Directives $tokens): array
    {
        $css = trim(preg_replace('~/\*.*?\*/~s', '', $css) ?? '');
        if ($css === '') {
            return [];
        }
        $rules = [];
        $remaining = preg_replace_callback('/([^{}]*)(\{(?:[^{}]++|(?2))*\})/', function (array $match) use (&$rules, $tokens): string {
            $body = substr($match[2], 1, -1);
            if (strpbrk($body, '{}') !== false) {
                $tokens->warn('Unsupported legacy CSS rules were omitted.');
                return '';
            }
            foreach (explode(',', trim($match[1])) as $selector) {
                $selector = strtolower(trim($selector));
                if (!preg_match('/\A(?:[a-z][a-z0-9-]*|[.#][a-z_][a-z0-9_-]*|[a-z][a-z0-9-]*\.[a-z_][a-z0-9_-]*)\z/', $selector)) {
                    $tokens->warn('Unsupported legacy CSS selectors were omitted.');
                    continue;
                }
                $rules[$selector] = array_replace($rules[$selector] ?? [], $this->declarations($body, $tokens));
            }
            return '';
        }, $css);
        if (trim((string) $remaining) !== '') {
            $tokens->warn('Unsupported legacy CSS rules were omitted.');
        }
        return $rules;
    }

    private function blockStyle(DOMElement $node, array $style): array
    {
        $result = [];
        $align = strtolower($style['text-align'] ?? $node->getAttribute('align'));
        if (in_array($align, ['left', 'center', 'right'], true)) {
            $result['align'] = $align;
        }
        $color = $this->color($style['color'] ?? '');
        $background = $this->color($style['background-color'] ?? $style['background'] ?? $node->getAttribute('bgcolor'));
        if ($color !== '') {
            $result['color'] = $color;
        }
        if ($background !== '') {
            $result['background'] = $background;
        }
        $padding = $this->pixels($style['padding-top'] ?? explode(' ', $style['padding'] ?? '')[0]);
        if ($padding !== null) {
            $result['padding'] = min(64, $padding);
        }
        $size = $this->pixels($style['font-size'] ?? '');
        if ($size !== null && $node->tagName !== 'img') {
            $result['size'] = min(72, $size);
        }
        return $result;
    }

    private function theme(DOMDocument $document, ?DOMNode $body, array $rules, array &$theme, Directives $tokens): void
    {
        if (!$body instanceof DOMElement) {
            return;
        }
        $style = $this->style($body, $rules, $tokens);
        $colors = $this->blockStyle($body, $style);
        $theme['background'] = $colors['background'] ?? $theme['background'];
        $theme['ink'] = $colors['color'] ?? $theme['ink'];
        $dir = strtolower($style['direction'] ?? ($body->getAttribute('dir') ?: $document->documentElement->getAttribute('dir')));
        if (in_array($dir, ['ltr', 'rtl'], true)) {
            $theme['direction'] = $dir;
        }
        $family = trim(explode(',', $style['font-family'] ?? '')[0], " \"'");
        foreach (['Arial', 'Georgia', 'Verdana', 'Tahoma', 'Trebuchet MS'] as $font) {
            if (strcasecmp($font, $family) === 0) {
                $theme['font'] = $font;
            }
        }
        foreach ($body->getElementsByTagName('table') as $table) {
            $tableStyle = $this->style($table, $rules, $tokens);
            $width = $this->pixels($tableStyle['max-width'] ?? $tableStyle['width'] ?? $table->getAttribute('width'));
            if ($width !== null && $width >= 480 && $width <= 720) {
                $theme['width'] = $width;
                $theme['surface'] = $this->blockStyle($table, $tableStyle)['background'] ?? $theme['surface'];
                $radius = $this->pixels($tableStyle['border-radius'] ?? '');
                if ($radius !== null) {
                    $theme['radius'] = min(32, $radius);
                }
                break;
            }
        }
    }

    private function pixels(string $value): ?int
    {
        return preg_match('/\A([0-9]{1,4})(?:px)?\z/i', $value, $match) ? (int) $match[1] : null;
    }

    private function hidden(DOMElement $node, array $style): bool
    {
        return $node->hasAttribute('hidden')
            || ($style['display'] ?? '') === 'none'
            || in_array($style['visibility'] ?? '', ['hidden', 'collapse'], true);
    }

    private function color(string $value): string
    {
        if (preg_match('/\A#([a-f0-9])([a-f0-9])([a-f0-9])\z/i', $value, $match)) {
            $value = '#' . $match[1] . $match[1] . $match[2] . $match[2] . $match[3] . $match[3];
        }
        if (preg_match('/\Argb\(\s*(\d{1,3}),\s*(\d{1,3}),\s*(\d{1,3})\s*\)\z/i', $value, $match)
            && max((int) $match[1], (int) $match[2], (int) $match[3]) <= 255
        ) {
            $value = sprintf('#%02X%02X%02X', $match[1], $match[2], $match[3]);
        }
        return preg_match('/\A#[a-f0-9]{6}\z/i', $value) ? strtoupper($value) : '';
    }
}
