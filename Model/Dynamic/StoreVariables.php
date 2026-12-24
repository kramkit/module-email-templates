<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Dynamic;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class StoreVariables implements VariableProviderInterface
{
    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function fields(): array
    {
        return [
            'name' => (string) __('Store name'),
            'phone' => (string) __('Store phone'),
            'hours' => (string) __('Store hours'),
            'support_email' => (string) __('Support email'),
        ];
    }

    public function resolve(string $field, string $event, int $storeId, array $templateVariables): ?string
    {
        $path = match ($field) {
            'phone' => 'general/store_information/phone',
            'hours' => 'general/store_information/hours',
            'support_email' => 'trans_email/ident_support/email',
            default => '',
        };
        if ($field === 'name') {
            $store = $this->stores->getStore($storeId);
            return $store instanceof \Magento\Store\Model\Store ? (string)$store->getFrontendName() : $store->getName();
        }
        return $path !== '' ? (string) $this->config->getValue($path, ScopeInterface::SCOPE_STORE, $storeId) : null;
    }
}
