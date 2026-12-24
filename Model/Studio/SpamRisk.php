<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Studio;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/** Advisory checks on one rendered sample. Links and images are inspected as markup. */
final class SpamRisk
{
    private const PRESSURE_COPY = '~\b(?:guaranteed (?:income|profits?|returns?)|'
        . 'risk[- ]free (?:investment|profits?)|earn (?:cash|money) (?:fast|overnight)|'
        . '(?:claim|collect) your (?:cash )?prize|act now or lose out|double your money)\b~iu';

    private const SHORTENERS = ['bit.ly', 'tinyurl.com', 't.co', 'goo.gl', 'ow.ly', 'is.gd', 'cutt.ly', 'rebrand.ly'];

    public function assess(string $subject, string $html): ?array
    {
        if (trim($html) === '') {
            return null;
        }
        $dom = new DOMDocument('1.0', 'UTF-8');
        if (!$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return null;
        }

        $links = $images = $signals = [];
        $body = $this->visibleText($dom->getElementsByTagName('body')->item(0) ?? $dom, $links, $images);
        $body = preg_replace('/[\p{Z}\s]+/u', ' ', $body) ?? '';
        $add = static function (string $code, int $points, string $message, string $tip) use (&$signals): void {
            $signals[] = compact('code', 'points', 'message', 'tip');
        };
        $upper = preg_match_all('/\p{Lu}/u', $subject);
        $lower = preg_match_all('/[\p{Ll}\p{Lt}]/u', $subject);
        if ($upper >= 12 && $upper >= 4 * $lower && preg_match_all('/\p{L}{2,}/u', $subject) >= 3) {
            $add('subject_caps', 10, (string)__('Most of the subject line is in capital letters.'),
                (string)__('Use sentence case and keep capitals for names and abbreviations.'));
        }
        if (preg_match('/[!?]{3,}/u', $subject)) {
            $add('subject_punctuation', 8, (string)__('The subject line repeats exclamation or question marks.'),
                (string)__('Use a single punctuation mark where it helps the reader.'));
        }
        $subjectCopy = preg_match(self::PRESSURE_COPY, preg_replace('/[\p{Z}\s]+/u', ' ', $subject) ?? '') === 1;
        $bodyCopy = preg_match(self::PRESSURE_COPY, $body) === 1;
        if ($subjectCopy || $bodyCopy) {
            [$points, $message] = match (true) {
                $subjectCopy && $bodyCopy => [24, __('The subject and body use exaggerated promises or pressure.')],
                $subjectCopy => [18, __('The subject uses an exaggerated promise or pressure.')],
                default => [12, __('The body uses an exaggerated promise or pressure.')],
            };
            $add('pressure_copy', $points, (string)$message,
                (string)__('Describe the real offer or the next step in specific, verifiable terms.'));
        }

        $shortened = $obscured = $mismatch = false;
        foreach ($links as [$url, $label]) {
            $parts = self::webUrl($url);
            if ($parts === null) {
                continue;
            }
            $host = self::host($parts);
            $shortened = $shortened || in_array($host, self::SHORTENERS, true);
            $obscured = $obscured || isset($parts['user']) || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false;
            if (preg_match('~^((?:https?://|www\.)[^\s<>]+)~iu', trim($label), $match)) {
                $displayed = rtrim($match[1], '.,;!?)]}');
                $labelParts = self::webUrl(preg_match('~^www\.~i', $displayed) ? 'https://' . $displayed : $displayed);
                if ($labelParts !== null) {
                    $labelHost = self::host($labelParts);
                    $mismatch = $mismatch || ($host !== $labelHost && !str_ends_with($host, '.' . $labelHost));
                }
            }
        }
        if ($shortened) {
            $add('short_url', 25, (string)__('A link uses a known URL shortener.'),
                (string)__('Use the full address on a domain your customers recognize.'));
        }
        if ($obscured) {
            $add('obscured_url', 30, (string)__('A link uses an IP address or includes a username before the domain.'),
                (string)__('Link directly to a named HTTPS destination.'));
        }
        if ($mismatch) {
            $add('link_label', 32, (string)__('A visible web address differs from the link destination.'),
                (string)__('Make the displayed address match the destination, or use an accurate action label.'));
        }
        $letters = preg_match_all('/\p{L}/u', $body);
        if ($images && $letters < 60 && (count($images) >= 2 || in_array(true, $images, true))) {
            $add('image_heavy', 16, (string)__('Images carry most of the message and very little text is visible.'),
                (string)__('Put the main message and any important action in readable text.'));
        }

        $score = min(100, array_sum(array_column($signals, 'points')));
        $level = match (true) {
            $score >= 50 => 'high',
            $score >= 25 => 'moderate',
            default => 'low',
        };
        return compact('score', 'level', 'signals');
    }

    private function visibleText(DOMNode $node, array &$links, array &$images): string
    {
        if ($node instanceof DOMText) {
            return $node->nodeValue ?? '';
        }
        $tag = strtolower($node->nodeName);
        if ($node instanceof DOMElement) {
            $style = $node->getAttribute('style');
            if (in_array($tag, ['head', 'script', 'style', 'title', 'template', 'noscript'], true)
                || $node->hasAttribute('hidden')
                || preg_match('/(?:^|;)\s*(?:display\s*:\s*none|visibility\s*:\s*(?:hidden|collapse)'
                    . '|opacity\s*:\s*0(?:\.0+)?)(?:\s*!important)?\s*(?:;|$)/i', $style)) {
                return '';
            }
            if ($tag === 'img') {
                $src = trim($node->getAttribute('src'));
                $width = self::imageDimension($node, 'width');
                $height = self::imageDimension($node, 'height');
                if ($src !== '' && !preg_match('/(?:^|\s)kk-image-dark(?:\s|$)/', $node->getAttribute('class'))
                    && ($width === null || $width > 64) && ($height === null || $height > 32)) {
                    $images[$src] = ($width >= 400 || $height >= 300) || ($images[$src] ?? false);
                }
                return ' ';
            }
        }
        $text = '';
        foreach ($node->childNodes as $child) {
            $text .= $this->visibleText($child, $links, $images);
        }
        if ($tag === 'a' && $node instanceof DOMElement && $node->hasAttribute('href')) {
            $links[] = [$node->getAttribute('href'), $text];
        }
        if (in_array($tag, ['br', 'div', 'p', 'table', 'tr', 'td', 'th', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) {
            return ' ' . $text . ' ';
        }
        return $text;
    }

    private static function imageDimension(DOMElement $node, string $name): ?int
    {
        $style = $node->getAttribute('style');
        if (preg_match('/(?:^|;)\s*' . $name . '\s*:\s*(\d+)(?:px)?(?:\s*!important)?\s*(?:;|$)/i', $style, $match)) {
            return (int)$match[1];
        }
        $size = trim($node->getAttribute($name));
        return ctype_digit($size) ? (int)$size : null;
    }

    private static function webUrl(string $url): ?array
    {
        $url = trim($url);
        $parts = parse_url($url);
        if (empty($parts['host']) || !in_array(strtolower($parts['scheme'] ?? 'https'), ['http', 'https'], true)) {
            return null;
        }
        return $parts;
    }

    private static function host(array $parts): string
    {
        $host = rtrim(mb_strtolower($parts['host'], 'UTF-8'), '.');
        if (function_exists('idn_to_ascii') && preg_match('/[^\x00-\x7f]/', $host)) {
            $host = idn_to_ascii($host) ?: $host;
        }
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
