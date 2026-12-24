<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Dynamic;

use Magento\Framework\DataObject;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\SalesRule\Model\ResourceModel\Coupon\Usage;
use Magento\SalesRule\Model\ResourceModel\Rule\CollectionFactory;
use Magento\SalesRule\Model\Rule;
use Magento\SalesRule\Model\Rule\CustomerFactory;
use Magento\Store\Model\Store;

/** Read the primary code of an active specific-coupon rule. Never generate or reserve codes. */
class Coupons
{
    public function __construct(
        private readonly CollectionFactory $rules,
        private readonly CustomerFactory $usageByRule,
        private readonly Usage $usageByCoupon,
        private readonly TimezoneInterface $timezone
    ) {
    }

    public function code(int $ruleId, Store $store, int $groupId, int $customerId): string
    {
        if ($ruleId < 1) {
            return '';
        }
        $collection = $this->rules->create()->addWebsiteGroupDateFilter(
            (int) $store->getWebsiteId(),
            $groupId,
            $this->timezone->scopeDate($store)->format('Y-m-d')
        );
        $rule = $collection->addFieldToFilter('main_table.rule_id', $ruleId)->getFirstItem();
        if (!$rule instanceof Rule || (int) $rule->getData('coupon_type') !== Rule::COUPON_TYPE_SPECIFIC
            || $rule->getData('use_auto_generation')) {
            return '';
        }

        $coupon = $rule->getPrimaryCoupon();
        $limit = (int) $coupon->getUsageLimit();
        $date = (string) $coupon->getExpirationDate();
        if (!$coupon->getId() || ($limit && (int) $coupon->getTimesUsed() >= $limit)
            || ($date !== '' && strtotime($date . ' UTC') <= time())
        ) {
            return '';
        }

        if ($customerId) {
            $ruleLimit = (int) $rule->getUsesPerCustomer();
            if ($ruleLimit && (int) $this->usageByRule->create()
                ->loadByCustomerRule($customerId, $ruleId)->getTimesUsed() >= $ruleLimit
            ) {
                return '';
            }
            $couponLimit = (int) $coupon->getUsagePerCustomer();
            if ($couponLimit) {
                $usage = new DataObject();
                $this->usageByCoupon->loadByCustomerCoupon($usage, $customerId, (int) $coupon->getId());
                if ((int) $usage->getData('times_used') >= $couponLimit) {
                    return '';
                }
            }
        }
        return trim((string) $coupon->getCode());
    }
}
