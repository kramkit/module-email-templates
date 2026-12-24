<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Plugin;

use KramKit\EmailTemplates\Model\Sales\Formatter;
use Magento\Email\Model\Template;

class ItemDetails
{
    /** Apply sales controls before the text alternative is generated. */
    public function afterGetProcessedTemplate(Template $subject, string $result): string
    {
        $template = (string) $subject->getTemplateText();
        $result = Formatter::render($result, $template);
        $marker = 'data-kramkit-hide-sku="1"';
        if (!str_contains($result, $marker) || !str_contains($template, $marker)) {
            return $result;
        }
        return preg_replace('~<p\b[^>]*\bclass=["\x27]sku["\x27][^>]*>[^<]*</p>~i', '', $result) ?? $result;
    }
}
