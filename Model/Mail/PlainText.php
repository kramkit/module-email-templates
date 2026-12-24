<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Mail;

class PlainText
{
    public function convert(string $html): string
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new \DOMDocument('1.0', 'UTF-8');
            $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $text = $this->render($dom);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $text = str_replace("\u{00a0}", ' ', $text);
        $text = preg_replace('/[^\S\n]+/u', ' ', $text);
        $text = preg_replace('/ *\n */u', "\n", $text);
        $text = preg_replace('/\n{3,}/u', "\n\n", $text);
        return trim($text);
    }

    private function render(\DOMNode $node, ?int $item = null): string
    {
        if ($node instanceof \DOMText) {
            return $node->nodeValue ?? '';
        }
        if ($node instanceof \DOMComment || $node instanceof \DOMProcessingInstruction) {
            return '';
        }
        $tag = strtolower($node->nodeName);
        if (in_array($tag, ['head', 'style', 'script', 'title'], true)) {
            return '';
        }
        if ($tag === 'img' && $node instanceof \DOMElement) {
            return preg_match('/(?:^|\s)kk-image-dark(?:\s|$)/', $node->getAttribute('class'))
                ? '' : $node->getAttribute('alt');
        }
        $text = '';
        $position = 1;
        foreach ($node->childNodes as $child) {
            $number = $tag === 'ol' && strtolower($child->nodeName) === 'li' ? $position++ : null;
            $text .= $this->render($child, $number);
        }
        if ($tag === 'a' && $node instanceof \DOMElement) {
            $href = trim($node->getAttribute('href'));
            if (
                $href !== '' && preg_match('~^(https?://|mailto:|tel:)~i', $href)
                && !preg_match('/[\x00-\x20\x7f]/', $href) && trim($text) !== $href
            ) {
                $text .= ' <' . $href . '>';
            }
        }
        if ($tag === 'li') {
            return "\n" . ($item === null ? '- ' : $item . '. ') . trim($text);
        }
        if ($tag === 'td' || $tag === 'th') {
            return trim($text) . "\t";
        }
        if (in_array($tag, ['br', 'p', 'div', 'tr', 'table', 'ul', 'ol', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) {
            return "\n" . $text . "\n";
        }
        return $text;
    }
}
