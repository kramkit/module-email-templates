<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Controller\Tracking;

use KramKit\EmailTemplates\Model\Delivery\Policy;
use KramKit\EmailTemplates\Model\Delivery\Repository;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Pixel implements HttpGetActionInterface
{
    private const GIF = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    public function __construct(
        private readonly RequestInterface $request,
        private readonly RawFactory $results,
        private readonly StoreManagerInterface $stores,
        private readonly Policy $policy,
        private readonly Repository $repository,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute()
    {
        $ref = $this->request->getParam('ref');
        try {
            $store = (int)$this->stores->getStore()->getId();
            if (Policy::validToken($ref) && $this->policy->enabled($store) && $this->policy->flag('opens', $store)) {
                $this->repository->open($store, $ref);
            }
        } catch (\Throwable $error) {
            $this->logger->warning('Email open signal could not be saved.', ['error_type' => $error::class]);
        }
        return $this->results->create()->setHeader('Content-Type', 'image/gif', true)
            ->setHeader('Cache-Control', 'private, no-store', true)
            ->setHeader('Referrer-Policy', 'no-referrer', true)
            ->setHeader('X-Content-Type-Options', 'nosniff', true)
            ->setContents(base64_decode(self::GIF, true));
    }
}
