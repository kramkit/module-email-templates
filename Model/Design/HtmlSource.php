<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Design;

use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Magento\Framework\Exception\LocalizedException;

final class HtmlSource
{
    private const SLOT = 'data-kk-content';
    private const TAGS = [
        'html', 'head', 'body', 'meta', 'title', 'style', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th',
        'caption', 'colgroup', 'col', 'div', 'span', 'p', 'center', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'a', 'img', 'br', 'hr', 'strong', 'b', 'em', 'i', 'u', 's', 'del', 'small', 'sup', 'sub', 'blockquote',
        'ul', 'ol', 'li', 'code', 'pre', 'address',
    ];
    private const VOID = ['meta', 'col', 'img', 'br', 'hr'];
    private const SLOT_ANCESTORS = ['body', 'div', 'center', 'table', 'tbody', 'thead', 'tfoot', 'tr', 'td', 'th'];
    private const SIZED = ['table', 'td', 'th', 'colgroup', 'col', 'img', 'hr'];

    public static function normalize(mixed $source, callable $validateCopy, callable $validateAddress): string
    {
        if (!is_string($source) || strlen($source) > 30000 || !mb_check_encoding($source, 'UTF-8')
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]|\{\{|\}\}/u', $source)
            || !preg_match('/\A\s*<!doctype\s+html>\s*<html\b/i', $source)
            || !preg_match('/<head\s*>/i', $source)
            || !preg_match('~</body>\s*</html>\s*\z~i', $source)
            || !preg_match('/<body(?:\s[^>]*)?>/i', $source)) {
            throw new LocalizedException(__('Enter a complete HTML document up to 30,000 bytes, without Magento directives.'));
        }
        $source = trim(str_replace(["\r\n", "\r"], "\n", $source));
        $document = self::parse($source);
        $slots = 0;
        $count = 0;
        self::validate($document->documentElement, $validateCopy, $validateAddress, $slots, $count);
        if ($slots !== 1) {
            throw new LocalizedException(__('Keep exactly one empty design or event content placeholder.'));
        }

        return $source;
    }

    public static function usesEventOnly(string $source): bool
    {
        return (bool) (new \DOMXPath(self::parse($source)))->query('//div[@data-kk-content="event"]')->length;
    }

    /** Replace image references in a validated document while keeping the editable HTML. */
    public static function mapImages(string $source, callable $transform): string
    {
        $document = self::parse($source);
        $changed = false;
        foreach ($document->getElementsByTagName('img') as $image) {
            if (!$image->hasAttribute('src')) {
                continue;
            }
            $before = $image->getAttribute('src');
            $after = $transform($before);
            if ($before !== $after) {
                $image->setAttribute('src', $after);
                $changed = true;
            }
        }

        return $changed ? "<!doctype html>\n" . $document->saveHTML($document->documentElement) : $source;
    }

    /**
     * Source previously validated by normalize(). Callbacks insert only trusted fragments or escaped values.
     */
    public static function render(
        string $source,
        array $theme,
        string $header,
        string $intro,
        array $content,
        callable $copy,
        callable $address
    ): string {
        $document = self::parse($source);
        return "<!doctype html>\n" . self::element($document->documentElement, $theme, $header, $intro, $content, $copy, $address);
    }

    private static function parse(string $source): DOMDocument
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $document = new DOMDocument('1.0', 'UTF-8');
            $success = $document->loadHTML('<?xml encoding="UTF-8">' . $source, LIBXML_NONET);
            if (!$success || !$document->documentElement || libxml_get_errors()) {
                throw new LocalizedException(__('Correct the HTML markup and check that all elements are supported.'));
            }

            return $document;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function validate(
        DOMNode $node,
        callable $copy,
        callable $address,
        int &$slots,
        int &$count,
        int $depth = 0
    ): void {
        if (++$count > 1600 || $depth > 32) {
            throw new LocalizedException(__('Simplify the HTML structure before saving.'));
        }
        if ($node instanceof DOMText) {
            $copy($node->nodeValue);
            return;
        }
        if ($node instanceof DOMComment) {
            if (preg_match('/\[if\b|\[endif\b/i', $node->nodeValue)) {
                throw new LocalizedException(__('HTML source cannot contain conditional comments.'));
            }
            return;
        }
        if (!$node instanceof DOMElement || !in_array($node->tagName, self::TAGS, true)) {
            throw new LocalizedException(__('The HTML element "%1" is unavailable.', $node->nodeName));
        }
        $tag = $node->tagName;
        if ($node->hasAttribute(self::SLOT)) {
            self::slot($node);
            ++$slots;
            return;
        }
        foreach ($node->attributes as $attribute) {
            self::attribute($tag, $attribute->name, $attribute->value, $copy, $address);
        }
        if (in_array($tag, ['meta', 'title', 'style'], true) && $node->parentNode->nodeName !== 'head') {
            throw new LocalizedException(__('Place metadata, title and styles in the HTML head.'));
        }
        if ($tag === 'style') {
            Styles::parse($node->textContent, true);
            return;
        }
        foreach ($node->childNodes as $child) {
            self::validate($child, $copy, $address, $slots, $count, $depth + 1);
        }
    }

    private static function slot(DOMElement $node): void
    {
        if ($node->tagName !== 'div' || $node->attributes->length !== 1 || $node->hasChildNodes()
            || !in_array($node->getAttribute(self::SLOT), ['design', 'event'], true)
            || !in_array($node->parentNode->nodeName, ['body', 'div', 'center', 'td', 'th'], true)) {
            throw new LocalizedException(__('Use an empty div with a design or event content placeholder.'));
        }
        for ($parent = $node->parentNode; $parent; $parent = $parent->parentNode) {
            if ($parent->nodeName === 'body') {
                return;
            }
            if (!in_array($parent->nodeName, self::SLOT_ANCESTORS, true)) {
                break;
            }
        }

        throw new LocalizedException(__('Place the event content in a visible body or table cell.'));
    }

    private static function attribute(string $tag, string $key, string $value, callable $copy, callable $address): void
    {
        $valid = match ($key) {
            'style' => $tag !== 'head' && $tag !== 'html' && $tag !== 'meta'
                && ($value === '' || (bool) Styles::declarations($value, true)),
            'class' => (bool) preg_match('/\Aemail-[a-z][a-z0-9-]{0,40}(?: email-[a-z][a-z0-9-]{0,40}){0,7}\z/', $value),
            'dir' => in_array($value, ['ltr', 'rtl'], true),
            'lang' => (bool) preg_match('/\A[a-z]{2,3}(?:-[a-z0-9]{2,8}){0,3}\z/i', $value),
            'role' => $tag === 'table' && $value === 'presentation',
            'width', 'height' => in_array($tag, self::SIZED, true)
                && (bool) preg_match('/\A(?:[1-9][0-9]{0,3}|[1-9][0-9]?%|100%)\z/', $value),
            'align' => in_array($value, ['left', 'center', 'right'], true),
            'valign' => in_array($value, ['top', 'middle', 'bottom', 'baseline'], true),
            'cellpadding', 'cellspacing', 'border' => $tag === 'table' && (bool) preg_match('/\A[0-9]{1,2}\z/', $value),
            'colspan', 'rowspan' => in_array($tag, ['td', 'th'], true) && (bool) preg_match('/\A[1-9][0-9]?\z/', $value),
            'bgcolor' => (bool) preg_match('/\A#[0-9a-f]{6}\z/i', $value),
            'alt' => $tag === 'img',
            'title', 'aria-label' => true,
            'href' => $tag === 'a' && $value !== '' && $value !== '@tracking'
                && !str_contains(rawurldecode($value), '[[') && $address($value, false) !== '',
            'src' => $tag === 'img' && !str_contains(rawurldecode($value), '[[') && $address($value, true) !== '',
            'type' => $tag === 'style' && $value === 'text/css',
            'charset' => $tag === 'meta' && strcasecmp($value, 'UTF-8') === 0,
            'name' => $tag === 'meta' && $value === 'viewport',
            'content' => $tag === 'meta' && $value === 'width=device-width, initial-scale=1',
            default => false,
        };
        if (!$valid) {
            throw new LocalizedException(__('The attribute "%1" is unavailable on HTML element "%2".', $key, $tag));
        }
        if (in_array($key, ['alt', 'title', 'aria-label'], true)) {
            $copy($value);
        }
    }

    private static function element(
        DOMElement $node,
        array $theme,
        string $header,
        string $intro,
        array $content,
        callable $copy,
        callable $address
    ): string {
        $tag = $node->tagName;
        if ($node->hasAttribute(self::SLOT)) {
            return $content[$node->getAttribute(self::SLOT)];
        }
        if ($tag === 'style') {
            return '<style>' . Styles::stylesheet(Styles::parse($node->textContent, true)) . '</style>';
        }
        // The compiler supplies the supported charset and viewport once in the shared head.
        if ($tag === 'meta' && ($node->hasAttribute('charset') || $node->getAttribute('name') === 'viewport')) {
            return '';
        }
        $attributes = [];
        foreach ($node->attributes as $attribute) {
            $attributes[$attribute->name] = $attribute->value;
        }
        if ($tag === 'body') {
            $classes = $attributes['class'] ?? '';
            $attributes['class'] = $classes === '' ? 'kk-email' : 'kk-email ' . $classes;
            $attributes['dir'] ??= $theme['direction'];
            $attributes['style'] = Styles::serialize(array_replace([
                'margin' => '0',
                'background-color' => $theme['background'],
                'color' => $theme['ink'],
                'font-family' => Styles::font($theme),
                '-webkit-text-size-adjust' => '100%',
                '-ms-text-size-adjust' => '100%',
                'padding' => '0',
            ], self::bodyStyles($node, $classes), empty($attributes['style']) ? [] : Styles::declarations($attributes['style'], true)));
        }
        if ($tag === 'html') {
            $attributes['dir'] ??= $theme['direction'];
        }
        $html = '<' . $tag;
        foreach ($attributes as $name => $value) {
            $encoded = match ($name) {
                'src', 'href' => $address($value),
                'alt', 'title', 'aria-label' => $copy($value, true),
                default => self::escape($value),
            };
            $html .= " $name=\"$encoded\"";
        }
        $html .= '>';
        if (in_array($tag, self::VOID, true)) {
            return $html;
        }
        $html .= match ($tag) {
            'head' => $header,
            'body' => $intro,
            default => '',
        };
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $html .= self::element($child, $theme, $header, $intro, $content, $copy, $address);
            } elseif ($child instanceof DOMText) {
                $html .= $copy($child->nodeValue, false);
            }
        }

        return $html . '</' . $tag . '>';
    }

    private static function bodyStyles(DOMElement $body, string $classes): array
    {
        if ($classes === '') {
            return [];
        }
        // The usual descendant selectors cannot match the body that carries the scope class.
        $selectors = array_map(static fn(string $class): string => '.' . $class, explode(' ', $classes));
        $declarations = [];
        foreach ($body->ownerDocument->getElementsByTagName('style') as $style) {
            foreach (Styles::parse($style->textContent, true) as $selector => $properties) {
                if (in_array($selector, $selectors, true)) {
                    $declarations = array_replace($declarations, $properties);
                }
            }
        }

        return $declarations;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
