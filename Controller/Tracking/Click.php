<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Controller\Tracking;

use KramKit\EmailTemplates\Model\Delivery\Policy;
use KramKit\EmailTemplates\Model\Delivery\Repository;
use KramKit\EmailTemplates\Model\Delivery\Tracking;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Click implements HttpGetActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly RawFactory $raw,
        private readonly RedirectFactory $redirect,
        private readonly StoreManagerInterface $stores,
        private readonly Policy $policy,
        private readonly Repository $repository,
        private readonly Tracking $tracking,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute()
    {
        $store = $this->stores->getStore();
        $ref = $this->request->getParam('ref');
        $product = $this->request->getParam('product', '0');
        $campaign = $this->request->getParam('code', '');
        if (!$store instanceof Store || !is_string($product) || !ctype_digit($product) || strlen($product) > 10
            || (int)$product > 4294967295 || !is_string($campaign)
            || ($destination = $this->tracking->destination($store, (int)$product, $campaign)) === null
        ) {
            return $this->raw->create()->setHttpResponseCode(404)->setHeader('Cache-Control', 'private, no-store', true)
                ->setContents('');
        }
        try {
            $storeId = (int)$store->getId();
            if (Policy::validToken($ref) && $this->policy->enabled($storeId) && $this->policy->flag('clicks', $storeId)) {
                $this->repository->click($storeId, $ref, (int)$product, $campaign);
            }
        } catch (\Throwable $error) {
            $this->logger->warning('Email click signal could not be saved.', ['error_type' => $error::class]);
        }
        return $this->redirect->create()->setHttpResponseCode(302)->setUrl($destination)
            ->setHeader('Cache-Control', 'private, no-store', true)->setHeader('Referrer-Policy', 'no-referrer', true);
    }
}
