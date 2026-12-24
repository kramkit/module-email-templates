<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Block\Products;
use KramKit\EmailTemplates\Model\Dynamic\Commerce;
use KramKit\EmailTemplates\Model\Dynamic\Coupons;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Review\Model\ResourceModel\Review\CollectionFactory as ReviewCollection;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order\StatusFactory;
use Magento\Sales\Model\ResourceModel\Order\Status\History\CollectionFactory as HistoryCollection;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class CommerceTest extends TestCase
{
    public function testSyntheticOffersDisplayExampleCodesWithoutReadingStoreOrRules(): void
    {
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::never())->method('getStore');
        $coupons = $this->createMock(Coupons::class);
        $coupons->expects(self::never())->method('code');
        $commerce = $this->commerce($stores, $coupons);
        $row = '<tr><td>Offer' . Commerce::CONTENT . '</td></tr>';
        $slot = Commerce::slot(['type' => 'coupon', 'rule_id' => 3], $row);
        self::assertSame('<tr><td>Offer<p><strong>EXAMPLE-OFFER</strong></p></td></tr>',
            $commerce->render($slot, 2, ['kk_simulation' => []]));
        self::assertSame('', $commerce->render($slot, 2, ['kk_simulation' => [], 'kk_scenario' => 'minimal']));
    }

    public function testActualSalesPreviewHidesEligibleCodeAndLiveRenderEscapesDirectiveSyntax(): void
    {
        $store = $this->createStub(Store::class);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $coupons = $this->createMock(Coupons::class);
        $coupons->expects(self::exactly(2))->method('code')->with(3, $store, 4, 25)
            ->willReturn('WELCOME<&>{{test}}');
        $order = $this->createStub(OrderInterface::class);
        $order->method('getStoreId')->willReturn(2);
        $order->method('getCustomerGroupId')->willReturn(4);
        $order->method('getCustomerId')->willReturn(25);
        $commerce = $this->commerce($stores, $coupons);
        $slot = Commerce::slot(['type' => 'coupon', 'rule_id' => 3], Commerce::CONTENT);
        self::assertSame('<p><strong>EXAMPLE-OFFER</strong></p>',
            $commerce->render($slot, 2, ['order' => $order, 'kk_sales_preview' => true]));
        self::assertSame('<p><strong>WELCOME&lt;&amp;&gt;&#123;&#123;test&#125;&#125;</strong></p>',
            $commerce->render($slot, 2, ['order' => $order]));
        self::assertSame('', $commerce->render($slot, 3, ['order' => $order]));
    }

    private function commerce(StoreManagerInterface $stores, Coupons $coupons): Commerce
    {
        return new Commerce(
            $stores,
            $this->createStub(Products::class),
            $coupons,
            $this->createStub(ReviewCollection::class),
            $this->createStub(HistoryCollection::class),
            $this->createStub(StatusFactory::class),
            $this->createStub(TimezoneInterface::class),
            $this->createStub(ScopeConfigInterface::class),
            new NullLogger()
        );
    }
}
