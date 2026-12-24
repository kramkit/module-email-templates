<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Observer;

use KramKit\EmailTemplates\Model\Delivery\Policy;
use KramKit\EmailTemplates\Model\Delivery\Repository;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Psr\Log\LoggerInterface;

class DeliveryPurchase implements ObserverInterface
{
    public function __construct(
        private readonly Policy $policy,
        private readonly State $state,
        private readonly Repository $repository,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(Observer $observer): void
    {
        $order = $observer->getEvent()->getData('order');
        if (!$order instanceof OrderInterface || !(int)$order->getEntityId()) {
            return;
        }
        try {
            $storeId = (int)$order->getStoreId();
            $email = (string)$order->getCustomerEmail();
            if (!in_array($this->state->getAreaCode(), [Area::AREA_FRONTEND, Area::AREA_WEBAPI_REST, Area::AREA_GRAPHQL], true)
                || !Policy::validEmail($email) || !$this->policy->enabled($storeId) || !$this->policy->flag('clicks', $storeId)
                || !$this->policy->flag('purchases', $storeId)
            ) {
                return;
            }
            $products = [];
            foreach ($order->getItems() ?? [] as $item) {
                if ((int)$item->getProductId() > 0) {
                    $products[(int)$item->getProductId()] = (int)$item->getProductId();
                }
            }
            $this->repository->attribute(
                $storeId,
                $email,
                (int)$order->getEntityId(),
                array_values($products),
                $this->policy->flag('revenue', $storeId)
            );
        } catch (\Throwable $error) {
            $this->logger->warning('Email purchase attribution could not be saved.', ['error_type' => $error::class]);
        }
    }
}
