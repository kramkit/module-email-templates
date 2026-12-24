<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Sales;

use DOMDocument;
use DOMElement;

/** Work with a sales fragment without reserializing the rest of the message. */
final class Html
{
    public static function fragment(string $html): DOMElement
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->loadHTML(
            '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><div id="kramkit-fragment">'
                . $html . '</div></body></html>',
            LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET
        );
        $root = $document->getElementById('kramkit-fragment');
        if (!$root instanceof DOMElement) {
            throw new \UnexpectedValueException('Expected an HTML fragment.');
        }
        // The legacy DOM parser does not insert the implicit table bodies used by native templates.
        foreach ($root->getElementsByTagName('table') as $table) {
            $body = null;
            for ($child = $table->firstElementChild; $child; $child = $next) {
                $next = $child->nextElementSibling;
                if ($child->tagName !== 'tr') {
                    $body = null;
                    continue;
                }
                if ($body === null) {
                    $body = $document->createElement('tbody');
                    $child->before($body);
                }
                $body->appendChild($child);
            }
        }
        return $root;
    }

    public static function shell(DOMElement $source): DOMElement
    {
        $element = $source->cloneNode(false);
        if (!$element instanceof DOMElement) {
            throw new \UnexpectedValueException('Expected an HTML element.');
        }
        return $element;
    }

    public static function childHtml(DOMElement $element): string
    {
        $html = '';
        foreach ($element->childNodes as $child) {
            $html .= $element->ownerDocument->saveHTML($child);
        }
        return $html;
    }

    public static function first(DOMElement $parent, string $path): ?DOMElement
    {
        return self::children($parent, $path)[0] ?? null;
    }

    public static function tableChild(DOMElement $root, string $path): ?DOMElement
    {
        foreach ($root->getElementsByTagName('table') as $table) {
            $child = self::first($table, $path);
            if ($child) {
                return $child;
            }
        }
        return null;
    }

    public static function children(DOMElement $parent, string $path): array
    {
        $matches = [$parent];
        foreach (explode('>', $path) as $selector) {
            $alternatives = array_map('trim', explode(',', $selector));
            $children = [];
            foreach ($matches as $match) {
                for ($child = $match->firstElementChild; $child; $child = $child->nextElementSibling) {
                    foreach ($alternatives as $alternative) {
                        if (self::matches($child, $alternative)) {
                            $children[] = $child;
                            break;
                        }
                    }
                }
            }
            $matches = $children;
        }
        return $matches;
    }

    public static function hasClass(DOMElement $element, string $class): bool
    {
        return in_array($class, preg_split('/[\t\n\f\r ]+/', $element->getAttribute('class')), true);
    }

    public static function containsInteractiveContent(DOMElement $element): bool
    {
        return $element->getElementsByTagName('a')->length > 0
            || $element->getElementsByTagName('button')->length > 0
            || $element->getElementsByTagName('form')->length > 0;
    }

    public static function heading(DOMElement $parent, string $label, string $tag = 'h3'): void
    {
        if ($label === '') {
            return;
        }
        $heading = $parent->ownerDocument->createElement($tag);
        $heading->textContent = $label;
        $parent->prepend($heading);
    }

    private static function matches(DOMElement $element, string $selector): bool
    {
        // Sales layouts use only direct children, with optional class or attribute selectors.
        preg_match('/^([a-z0-9]*)(?:\.([a-z0-9-]+)|\[([a-z-]+)(?:="([0-9]+)")?\])?$/D', $selector, $parts);
        if (!$parts || ($parts[1] !== '' && $parts[1] !== $element->tagName)) {
            return false;
        }
        if (!empty($parts[2])) {
            return self::hasClass($element, $parts[2]);
        }
        if (isset($parts[3])) {
            return isset($parts[4])
                ? $element->getAttribute($parts[3]) === $parts[4]
                : $element->hasAttribute($parts[3]);
        }
        return true;
    }
}
