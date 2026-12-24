<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Plugin;

use KramKit\EmailTemplates\Model\Dynamic\Runtime;
use Magento\Email\Model\Template;

class DynamicTemplate
{
    public function __construct(private readonly Runtime $runtime)
    {
    }

    public function aroundGetProcessedTemplate(Template $template, callable $next, array $vars = []): string
    {
        $original = (string) $template->getTemplateText();
        $source = Runtime::source($original);
        if ($source === '') {
            return $this->runtime->within([], static fn () => $next($vars));
        }
        [$content, $vars, $scope] = $this->runtime->prepare($original, $source, (int) $template->getDesignConfig()->getData('store'), $vars, true);
        $template->setTemplateText($content);
        try {
            return $this->runtime->within($scope, static fn () => $next($vars));
        } finally {
            $template->setTemplateText($original);
        }
    }

    public function aroundGetProcessedTemplateSubject(Template $template, callable $next, array $vars): string
    {
        $source = Runtime::source((string) $template->getTemplateText());
        if ($source !== '') {
            [, $vars] = $this->runtime->prepare((string) $template->getTemplateSubject(), $source,
                (int) $template->getDesignConfig()->getData('store'), $vars, false);
        }
        return $next($vars);
    }
}
