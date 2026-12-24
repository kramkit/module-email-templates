<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Controller\Adminhtml\Studio;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_EmailTemplates::edit';

    public function __construct(Action\Context $context, private readonly PageFactory $pages)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        $page = $this->pages->create();
        if ($page instanceof \Magento\Backend\Model\View\Result\Page) {
            $page->setActiveMenu('KramKit_EmailTemplates::studio');
        }
        $page->getConfig()->getTitle()->prepend(__('Email Studio'));
        return $page;
    }
}
