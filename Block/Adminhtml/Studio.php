<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Block\Adminhtml;

use KramKit\EmailTemplates\Model\Library;
use KramKit\EmailTemplates\Model\Workspace;
use Magento\Backend\Block\Template;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Studio extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly AuthorizationInterface $access,
        private readonly Library $library,
        private readonly Workspace $workspace,
        private readonly StoreManagerInterface $stores,
        private readonly ScopeConfigInterface $config,
        private readonly \Magento\Backend\Model\Auth\Session $session,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function settings(): string
    {
        $stores = [];
        foreach ($this->stores->getStores() as $store) {
            $stores[] = [
                'id' => (int)$store->getId(),
                'name' => $store->getName(),
                'locale' => $this->config->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $store),
            ];
        }
        $permissions = [];
        foreach (['publish', 'upload', 'test', 'orders', 'delete', 'transfer', 'migrate', 'library', 'dynamic', 'delivery', 'resend', 'approve', 'schedule', 'team', 'experiments', 'assistance'] as $name) {
            $permissions[$name] = $this->access->isAllowed('KramKit_EmailTemplates::' . $name);
        }
        $permissions['migrate'] = $permissions['migrate'] && $permissions['upload'] && $this->access->isAllowed('Magento_Email::template');
        $permissions['orders'] = $permissions['orders'] && $this->access->isAllowed('Magento_Sales::actions_view');
        $permissions['experiments'] = $permissions['experiments'] && $permissions['delivery'] && $permissions['publish'];
        $permissions['revenue'] = $permissions['delivery'] && $this->access->isAllowed('Magento_Sales::actions_view');
        $permissions['assistance'] = $permissions['assistance'] && $this->config->isSetFlag('kramkit_email_templates/assistance/enabled');
        return json_encode(['KramKit_EmailTemplates/js/studio' => [
            'admin' => (int)$this->session->getUser()?->getId(),
            'advancedEditor' => $this->config->isSetFlag('kramkit_email_templates/studio/advanced_editor'),
            'assistanceProvider' => $permissions['assistance']
                ? match ($this->config->getValue('kramkit_email_templates/assistance/provider')) {
                    'gemini' => 'Google Gemini', 'ollama' => 'Ollama', default => '',
                } : '',
            'events' => $this->library->all(), 'stores' => $stores, 'can' => $permissions,
            'list' => $this->workspace->listing(), 'url' => $this->getUrl('kkmail/studio/action', ['_query' => ['isAjax' => 1]]),
        ]], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }
}
