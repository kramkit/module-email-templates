<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Migration;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/** Rebuild the legacy layout from inert tags. No legacy template engine is called. */
class OriginalPreview
{
    private const TAGS = [
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'colgroup', 'col', 'caption',
        'div', 'span', 'p', 'center', 'font', 'hr', 'br', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'strong', 'b', 'em', 'i', 'small', 'sub', 'sup', 'u', 's', 'ol', 'ul', 'li', 'blockquote', 'pre', 'code',
    ];
    private const DROP = ['head', 'script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'template', 'noscript'];
    private const ATTRIBUTES = ['class', 'dir', 'lang', 'align', 'valign', 'width', 'height', 'cellpadding', 'cellspacing',
        'border', 'bgcolor', 'colspan', 'rowspan', 'color', 'size', 'face', 'style'];

    public function render(array $row): array
    {
        $subject = html_entity_decode($this->scrub((string) ($row['template_subject'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $body = $this->scrub((string) ($row['template_text'] ?? ''));
        if ((int) ($row['template_type'] ?? 2) === 1) {
            $body = nl2br($this->escape($body), false);
        }
        $document = new DOMDocument();
        if (!$document->loadHTML('<?xml encoding="UTF-8">' . $body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return ['subject' => $subject, 'html' => ''];
        }
        $root = $document->getElementsByTagName('body')->item(0);
        if (!$root instanceof DOMElement) {
            return ['subject' => $subject, 'html' => ''];
        }
        $style = $this->style($root->getAttribute('style'));
        $styles = $this->stylesheet((string) ($row['template_styles'] ?? ''));
        foreach ($document->getElementsByTagName('style') as $element) {
            $styles .= $this->stylesheet($element->textContent);
        }
        $style = $style === '' ? '' : ' style="' . $this->escape($style) . '"';
        $dir = $root->getAttribute('dir') === 'rtl' || $document->documentElement->getAttribute('dir') === 'rtl'
            ? 'rtl' : 'ltr';
        return [
            'subject' => mb_substr($subject, 0, 1000),
            'html' => '<body dir="' . $dir . '"><style>' . $styles . '</style><div' . $style . '>'
                . $this->children($root) . '</div></body>',
        ];
    }

    private function children(DOMNode $node): string
    {
        $html = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $html .= $this->escape($child->data);
                continue;
            }
            if (!$child instanceof DOMElement || in_array($child->tagName, self::DROP, true)) {
                continue;
            }
            $tag = $child->tagName;
            if ($tag === 'img') {
                $label = trim($child->getAttribute('alt'));
                $html .= '<span style="color:#526174">[' . $this->escape($label ?: (string) __('Image')) . ']</span>';
                continue;
            }
            if ($tag === 'a') {
                $tag = 'span';
            }
            if (!in_array($tag, self::TAGS, true)) {
                $html .= $this->children($child);
                continue;
            }
            $attributes = '';
            foreach (self::ATTRIBUTES as $attribute) {
                $value = $child->getAttribute($attribute);
                $value = $attribute === 'style' ? $this->style($value) : $value;
                if ($value !== '' && strlen($value) <= 400) {
                    $attributes .= ' ' . $attribute . '="' . $this->escape($value) . '"';
                }
            }
            $html .= '<' . $tag . $attributes . '>';
            if (!in_array($tag, ['br', 'hr', 'col'], true)) {
                $html .= $this->children($child) . '</' . $tag . '>';
            }
        }
        return $html;
    }

    private function scrub(string $value): string
    {
        return preg_replace_callback('/\{\{\s*([^{}]{0,2048})\}\}/s', static function (array $match): string {
            if (preg_match('/\A(?:var|customvar|aw_eta_var|mtvar|mt_var)\s+\$?([a-zA-Z0-9._-]+)/i', $match[1], $named)) {
                return '[' . $named[1] . ']';
            }
            if (preg_match('/\Atrans\s+([\'"])(.*?)\1/s', $match[1], $phrase)) {
                return htmlspecialchars($phrase[2], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
            return '[…]';
        }, mb_scrub($value, 'UTF-8')) ?? '';
    }

    private function stylesheet(string $stylesheet): string
    {
        $stylesheet = preg_replace('~/\*.*?\*/~s', '', $stylesheet) ?? '';
        preg_match_all('~([^{}]+)(\{(?:[^{}]++|(?2))*\})~', $stylesheet, $rules, PREG_SET_ORDER);
        $css = '';
        foreach (array_slice($rules, 0, 80) as $rule) {
            $selector = trim($rule[1]);
            if (strlen($selector) <= 100 && preg_match('/\A[\w#. ,>:-]+\z/', $selector)) {
                $style = $this->style(substr($rule[2], 1, -1));
                if ($style !== '') {
                    $css .= $selector . '{' . $style . '}';
                }
            }
        }
        return $css;
    }

    private function style(string $style): string
    {
        $allowed = ['color', 'background-color', 'background', 'font-size', 'font-weight', 'font-style', 'font-family',
            'width', 'max-width', 'height', 'padding', 'margin', 'text-align', 'line-height', 'border', 'border-radius',
            'vertical-align', 'text-decoration'];
        $values = '';
        foreach (explode(';', $style) as $declaration) {
            [$key, $value] = array_pad(explode(':', strtolower($declaration), 2), 2, '');
            $key = trim($key);
            $value = trim($value);
            if (in_array($key, $allowed, true) && strlen($value) <= 100 && preg_match('/\A[a-z0-9# .,%_-]+\z/', $value)) {
                $values .= $key . ':' . $value . ';';
            }
        }
        return $values;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
