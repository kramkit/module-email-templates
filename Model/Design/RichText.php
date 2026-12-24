<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Design;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

final class RichText
{
    private const INLINE = ['strong', 'b', 'em', 'i', 'u', 's', 'span', 'br'];
    private const FLOW = ['p', 'div', 'ol', 'ul', 'li', 'blockquote'];
    private const FONTS = ['Arial', 'Georgia', 'Tahoma', 'Trebuchet MS', 'Verdana'];

    public static function normalize(
        mixed $markup,
        Phrase $label,
        string $scope,
        callable $text,
        callable $address
    ): string {
        if (!is_string($markup) || strlen($markup) > 16000 || !mb_check_encoding($markup, 'UTF-8')) {
            throw new LocalizedException(__('%1 must contain up to 16,000 bytes of valid HTML.', $label));
        }
        $root = self::parse($markup, $label);
        $count = 0;
        $characters = 0;
        self::validateChildren($root, $label, $scope, false, 0, $count, $characters, $text, $address);
        if ($characters > 4000) {
            throw new LocalizedException(__('%1 must contain up to 4,000 text characters.', $label));
        }

        $normalized = self::serializeChildren($root);
        if (strlen($normalized) > 16000) {
            throw new LocalizedException(__('%1 must contain up to 16,000 bytes of valid HTML.', $label));
        }

        return $normalized;
    }

    /** The fragment has already been normalized. */
    public static function render(
        string $markup,
        callable $text,
        callable $address,
        callable $link
    ): array {
        $root = self::parse($markup, __('Rich text'));
        [$html, $plain] = self::renderChildren($root, $text, $address, $link);

        return [$html, trim($plain)];
    }

    /** Replace stored image references, preserving the rest of the normalized rich fragment. */
    public static function mapImages(string $markup, callable $transform): string
    {
        $root = self::parse($markup, __('Rich text'));
        foreach ($root->getElementsByTagName('img') as $image) {
            $image->setAttribute('src', $transform($image->getAttribute('src')));
        }

        return self::serializeChildren($root);
    }

    private static function parse(string $markup, Phrase $label): DOMElement
    {
        if (str_contains($markup, '<!') || str_contains($markup, '<?')) {
            throw new LocalizedException(__('%1 contains an unsupported HTML declaration or comment.', $label));
        }

        $markup = preg_replace_callback('/&([a-z][a-z0-9]+);/i', static function ($match) {
            if (in_array($match[1], ['amp', 'lt', 'gt', 'quot', 'apos'], true)) {
                return $match[0];
            }
            $decoded = html_entity_decode($match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');

            return $decoded === $match[0] ? $match[0] : self::escape($decoded);
        }, $markup);
        $markup = preg_replace('~<(br|img)((?:[^<>"\']|"[^"]*"|\'[^\']*\')*?)(?<!/)>~i', '<$1$2/>', $markup);
        $document = new DOMDocument();
        if (!$document->loadXML('<?xml version="1.0" encoding="UTF-8"?><rich>' . $markup . '</rich>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new LocalizedException(__('%1 must use balanced HTML tags and quoted attributes.', $label));
        }

        return $document->documentElement;
    }

    private static function validateChildren(
        DOMElement $parent,
        Phrase $label,
        string $scope,
        bool $inLink,
        int $depth,
        int &$count,
        int &$characters,
        callable $text,
        callable $address
    ): void {
        if ($depth > 12) {
            throw new LocalizedException(__('%1 contains too many levels of nested formatting.', $label));
        }
        $isList = in_array($parent->tagName, ['ul', 'ol'], true);
        $canContainFlow = in_array($parent->tagName, ['rich', 'div', 'li', 'blockquote'], true);

        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMText && (!$isList || trim($child->data) === '')) {
                $text($child->data);
                $characters += mb_strlen($child->data);
                continue;
            }

            if (!$child instanceof DOMElement) {
                throw new LocalizedException(__('%1 contains unsupported HTML or nesting.', $label));
            }
            $tag = $child->tagName;
            $isFlow = in_array($tag, self::FLOW, true);
            if (
                ++$count > 300 || $tag === '' || $child->namespaceURI !== null
                || ($isList !== ($tag === 'li'))
                || ($isFlow && ($scope !== 'flow' || (!$canContainFlow && $tag !== 'li')))
                || ($tag === 'a' && ($inLink || $scope === 'label'))
                || ($tag === 'img' && $scope !== 'flow')
                || (!$isFlow && !in_array($tag, [...self::INLINE, 'a', 'img'], true))
            ) {
                throw new LocalizedException(__('%1 contains unsupported HTML or nesting.', $label));
            }

            $allowed = match ($tag) {
                'a' => ['href'],
                'img' => ['src', 'alt', 'width'],
                'span', 'p', 'div', 'li', 'blockquote' => ['style'],
                default => [],
            };
            foreach ($child->attributes as $attribute) {
                if (!in_array($attribute->name, $allowed, true) || $attribute->namespaceURI !== null) {
                    throw new LocalizedException(__('%1 contains an unsupported HTML attribute.', $label));
                }
            }

            if ($tag === 'a' || $tag === 'img') {
                $attr = $tag === 'a' ? 'href' : 'src';
                $url = $address($child->getAttribute($attr), $tag === 'img');
                if ($url === '') {
                    throw new LocalizedException(__('%1 needs an address for each link and image.', $label));
                }
                $child->setAttribute($attr, $url);
            }

            if ($tag === 'img') {
                $alt = $child->getAttribute('alt');
                $text($alt, false);
                $characters += mb_strlen($alt);
                $child->setAttribute('alt', $alt);
                if ($child->hasAttribute('width') && !preg_match('/\A(?:[1-9][0-9]{0,2}|1200|1[01][0-9]{2})\z/', $child->getAttribute('width'))) {
                    throw new LocalizedException(__('%1 image width must be from 1 to 1200 pixels.', $label));
                }
            } elseif ($child->hasAttribute('style')) {
                $style = self::style($child->getAttribute('style'), $label, $isFlow);
                if ($style === '') {
                    $child->removeAttribute('style');
                } else {
                    $child->setAttribute('style', $style);
                }
            }
            if (!in_array($tag, ['img', 'br'], true)) {
                self::validateChildren($child, $label, $scope, $inLink || $tag === 'a',
                    $depth + 1, $count, $characters, $text, $address);
            } elseif ($child->hasChildNodes()) {
                throw new LocalizedException(__('%1 contains unsupported content inside a line break or image.', $label));
            }
        }
    }

    private static function style(string $style, Phrase $label, bool $isFlow): string
    {
        $rules = [];
        foreach (explode(';', trim($style, " ;\t\n\r")) as $declaration) {
            if ($declaration === '') {
                continue;
            }
            [$property, $value] = array_pad(array_map('trim', explode(':', $declaration, 2)), 2, '');
            $valid = match ($property) {
                'color' => preg_match('/\A#[0-9a-f]{6}\z/i', $value),
                'font-family' => in_array($value, self::FONTS, true),
                'font-size' => preg_match('/\A(?:1[0-9]|[2-5][0-9]|60)px\z/', $value),
                'text-align' => $isFlow && in_array($value, ['left', 'center', 'right', 'justify'], true),
                default => false,
            };
            if (!$valid) {
                throw new LocalizedException(__('%1 contains unsupported text formatting.', $label));
            }
            $rules[$property] = $property === 'color' ? strtolower($value) : $value;
        }

        return Styles::serialize($rules);
    }

    private static function serializeChildren(DOMElement $node): string
    {
        $result = '';
        foreach ($node->childNodes as $child) {
            $result .= $child instanceof DOMText
                ? self::escape($child->data)
                : self::tag($child, self::serializeChildren($child), self::attributes($child));
        }

        return $result;
    }

    private static function renderChildren(DOMElement $node, callable $text, callable $address, callable $link): array
    {
        $html = '';
        $plain = '';
        $position = 0;
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $html .= $text($child->data, 'html');
                $plain .= $text($child->data, 'plain');
                continue;
            }
            if (!$child instanceof DOMElement) {
                continue;
            }
            $tag = $child->tagName;
            $attrs = self::attributes($child);
            [$content, $part] = self::renderChildren($child, $text, $address, $link);
            if ($tag === 'a') {
                $destination = $child->getAttribute('href');
                $attrs['href'] = $address($destination, false);
                $part = $link($part, $destination);
            } elseif ($tag === 'img') {
                $attrs['src'] = $address($child->getAttribute('src'), true);
                $attrs['alt'] = $text($child->getAttribute('alt'), 'attribute');
                $attrs['style'] = 'border:0;max-width:100%;height:auto;';
                $part = $text($child->getAttribute('alt'), 'plain');
                if ($attrs['src'] === '') {
                    $plain .= $part;
                    continue;
                }
            } elseif ($tag === 'li') {
                $part = ($node->tagName === 'ol' ? ++$position . '. ' : '• ') . trim($part);
            }
            $html .= self::tag($child, $content, $attrs, true);
            $plain .= match ($tag) {
                'br' => "\n",
                'li', 'p', 'div', 'blockquote', 'ol', 'ul' => "\n" . trim($part) . "\n",
                default => $part,
            };
        }

        return [$html, $plain];
    }

    private static function tag(DOMElement $node, string $content, array $attributes, bool $compiled = false): string
    {
        $tag = $node->tagName;
        $html = '<' . $tag;
        foreach ($attributes as $key => $value) {
            // Generated Magento address directives can contain double quotes.
            $quote = $compiled && in_array($key, ['href', 'src'], true) ? "'" : '"';
            $html .= ' ' . $key . '=' . $quote . $value . $quote;
        }

        return in_array($tag, ['br', 'img'], true)
            ? $html . ($compiled ? '>' : '/>')
            : $html . '>' . $content . '</' . $tag . '>';
    }

    private static function attributes(DOMElement $node): array
    {
        $attributes = [];
        foreach ($node->attributes as $attribute) {
            $attributes[$attribute->name] = self::escape($attribute->value);
        }

        return $attributes;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
