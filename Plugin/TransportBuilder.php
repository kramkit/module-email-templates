<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Plugin;

use KramKit\EmailTemplates\Model\Delivery\Recorder;
use KramKit\EmailTemplates\Model\Delivery\Variant;
use KramKit\EmailTemplates\Model\Mail\Enhancer;
use Magento\Framework\Mail\EmailMessageInterface;
use Magento\Framework\Mail\Template\TransportBuilder as Builder;

class TransportBuilder
{
    private \WeakMap $state;

    public function __construct(private Enhancer $enhancer, private Recorder $recorder, private Variant $variant)
    {
        $this->state = new \WeakMap();
    }

    public function beforeSetTemplateIdentifier(Builder $builder, $identifier): array
    {
        $state = $this->state[$builder] ?? [];
        $state['id'] = $identifier;
        $this->state[$builder] = $state;
        return [$identifier];
    }

    public function beforeSetTemplateOptions(Builder $builder, $options): array
    {
        $state = $this->state[$builder] ?? [];
        $state['options'] = $options;
        $this->state[$builder] = $state;
        return [$options];
    }

    public function beforeSetTemplateVars(Builder $builder, $vars): array
    {
        $state = $this->state[$builder] ?? [];
        $state['vars'] = $vars;
        $this->state[$builder] = $state;
        return [$vars];
    }

    public function aroundGetTransport(Builder $builder, callable $proceed)
    {
        $state = $this->state[$builder] ?? [];
        unset($this->state[$builder]);
        $transport = $proceed();
        if (is_object($transport) && is_callable([$transport, 'getMessage'])) {
            $message = $transport->getMessage();
            if ($message instanceof EmailMessageInterface) {
                $state = $this->variant->apply($message, $state);
            }
            $this->enhancer->apply($message, $state);
        }
        $this->recorder->register($transport, $state);
        return $transport;
    }
}
