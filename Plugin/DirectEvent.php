<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Plugin;

use KramKit\EmailTemplates\Model\Library;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Store\Model\ScopeInterface;

/** Resolve explicitly registered string template IDs after Magento has supplied the store. */
class DirectEvent
{
    private \WeakMap $pending;

    public function __construct(private readonly Library $library, private readonly ScopeConfigInterface $config)
    {
        $this->pending = new \WeakMap();
    }

    public function beforeSetTemplateIdentifier(TransportBuilder $builder, $identifier): void
    {
        $state = $this->pending[$builder] ?? [];
        $state['path'] = is_string($identifier) ? $this->library->directPath($identifier) : null;
        $this->pending[$builder] = $state;
    }

    public function beforeSetTemplateOptions(TransportBuilder $builder, $options): void
    {
        $state = $this->pending[$builder] ?? [];
        $state['store'] = $options['store'] ?? null;
        $this->pending[$builder] = $state;
    }

    public function beforeGetTransport(TransportBuilder $builder): void
    {
        $state = $this->pending[$builder] ?? [];
        unset($this->pending[$builder]);
        if (empty($state['path']) || empty($state['store'])) {
            return;
        }
        $id = (string)$this->config->getValue($state['path'], ScopeInterface::SCOPE_STORE, $state['store']);
        if (ctype_digit($id) && (int)$id > 0) {
            $builder->setTemplateIdentifier((int)$id);
            unset($this->pending[$builder]);
        }
    }
}
