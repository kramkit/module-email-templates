<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model;

use KramKit\EmailTemplates\Model\Library\Catalog;
use Magento\Email\Model\Template\Config;
use Magento\Email\Model\TemplateFactory;
use Magento\Framework\App\Area;
use Magento\Store\Model\App\Emulation;

class Library
{
    private ?array $available = null;

    public function __construct(
        private readonly Config $config,
        private readonly TemplateFactory $templates,
        private readonly Emulation $emulation,
        private readonly array $additionalEvents = []
    ) {
    }

    public function all(): array
    {
        if ($this->available !== null) {
            return $this->available;
        }
        $available = [];
        foreach (Catalog::EVENTS + $this->additionalEvents as $id => $event) {
            if (!isset($event['path'], $event['scope'], $event['label'], $event['heading'], $event['group'], $event['preheader'], $event['tokens'])
                || !is_array($event['tokens']) || !preg_match('~^[a-z0-9_]+/[a-z0-9_]+/[a-z0-9_]+$~D', $event['path'])
                || !in_array($event['scope'], ['stores','default'], true)
                || !preg_match('/^[a-zA-Z0-9_]{1,128}$/D', $id)) {
                throw new \Magento\Framework\Exception\LocalizedException(__('Invalid email event definition for %1.', $id));
            }
            try {
                if (
                    $this->config->getTemplateType($id) === 'html'
                    && $this->config->getTemplateArea($id) === Area::AREA_FRONTEND
                ) {
                    $available[$id] = $event;
                }
            } catch (\Magento\Email\Model\Template\Config\UnexpectedTemplateIdValueException $exception) {
                // Optional Magento modules may not be enabled.
            }
        }
        return $this->available = $available;
    }

    public function directPath(string $id): ?string
    {
        $event = Catalog::EVENTS[$id] ?? $this->additionalEvents[$id] ?? [];
        return !empty($event['direct']) ? ($event['path'] ?? null) : null;
    }

    public function load(string $source, int $storeId): array
    {
        $this->event($source);
        $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            $template = $this->templates->create();
            $template->setDesignConfig(['area' => Area::AREA_FRONTEND, 'store' => $storeId]);
            $template->loadDefault($source);
            $body = (string) $template->getTemplateText();
            $body = preg_replace('/\{\{template\s+config_path\s*=\s*["\']design\/email\/(?:header|footer)_template["\']\s*\}\}/i', '', $body);
            return [
                'body' => trim((string) $body),
                'subject' => (string) $template->getTemplateSubject(),
                'styles' => (string) $template->getTemplateStyles(),
                'variables' => (string) $template->getData('orig_template_variables'),
            ];
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
    }

    private function event(string $source): array
    {
        $events = $this->all();
        if (!isset($events[$source])) {
            throw new \Magento\Framework\Exception\LocalizedException(__('Unknown or unavailable email template.'));
        }
        return $events[$source];
    }
}
