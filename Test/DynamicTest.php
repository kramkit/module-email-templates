<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\Compiler;
use KramKit\EmailTemplates\Model\Design\Validator;
use KramKit\EmailTemplates\Model\Dynamic\Context;
use KramKit\EmailTemplates\Model\Dynamic\RecordSearch;
use KramKit\EmailTemplates\Model\Dynamic\Rules;
use KramKit\EmailTemplates\Model\Dynamic\Runtime;
use KramKit\EmailTemplates\Model\Dynamic\Settings;
use KramKit\EmailTemplates\Model\Dynamic\StoreVariables;
use KramKit\EmailTemplates\Model\Dynamic\Tracking;
use KramKit\EmailTemplates\Model\Dynamic\VariableProviderInterface;
use KramKit\EmailTemplates\Model\Dynamic\Variables;
use KramKit\EmailTemplates\Model\Mail\PlainText;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Config;
use Magento\Sales\Model\Order\Item;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Shipment;
use Magento\Sales\Model\Order\Shipment\Track;
use Magento\Shipping\Helper\Data as Shipping;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class DynamicTest extends TestCase
{
    private const SOURCE = 'sales_email_shipment_template';

    public function testNestedGroupsAndKnownEmptyValuesAreDistinctFromMissingFields(): void
    {
        $rules = Rules::normalize(['mode' => 'all', 'children' => [
            ['field' => 'order_total', 'operator' => 'gte', 'value' => '100'],
            ['mode' => 'any', 'children' => [
                ['field' => 'sku', 'operator' => 'contains', 'value' => 'SAC-ÉTÉ'],
                ['field' => 'category', 'operator' => 'contains', 'value' => '22'],
            ]],
            ['field' => 'coupon', 'operator' => 'empty'],
        ]]);
        self::assertTrue(Rules::matches($rules, ['order_total' => '100.0000', 'sku' => ['SAC-ÉTÉ'], 'coupon' => '']));
        self::assertTrue(Rules::matches($rules, ['order_total' => 130, 'category' => ['22'], 'coupon' => '']));
        self::assertFalse(Rules::matches($rules, ['order_total' => '105', 'sku' => ['SAC-ÉTÉ']]));
        self::assertFalse(Rules::matches($rules, ['order_total' => '100.0000', 'sku' => ['sac-été'], 'coupon' => '']));
        $this->expectException(LocalizedException::class);
        Rules::normalize(['mode' => 'any', 'children' => [['field' => 'order_total', 'operator' => 'contains', 'value' => '10']]]);
    }

    public function testMaintainsOrderFactsAndScopedTrackingWithEncodedNumber(): void
    {
        $order = $this->createStub(Order::class);
        $address = $this->createStub(Address::class);
        $payment = $this->createStub(Payment::class);
        $item = $this->createStub(Item::class);
        $track = $this->createStub(Track::class);
        $shipment = $this->createStub(Shipment::class);
        $address->method('getCountryId')->willReturn('PT');
        $payment->method('getMethod')->willReturn('stripe');
        $item->method('getSku')->willReturn('SAC-ÉTÉ');
        $item->method('getProductId')->willReturn(98);
        $track->method('getCarrierCode')->willReturn('ups');
        $track->method('getTrackNumber')->willReturn('parcel#12/76');
        $order->method('getBillingAddress')->willReturn($address);
        $order->method('getGrandTotal')->willReturn('123.5000');
        $order->method('getItems')->willReturn([$item]);
        $order->method('getOrderCurrencyCode')->willReturn('EUR');
        $order->method('getPayment')->willReturn($payment);
        $order->method('getShippingMethod')->willReturn('custom_export');
        $order->method('getStatus')->willReturn('processing');
        $order->method('getCustomerGroupId')->willReturn(8);
        $shipment->method('getTracks')->willReturn([$track]);
        $vars = ['order' => $order, 'shipment' => $shipment];
        $resource = $this->createStub(ResourceConnection::class);
        $adapter = $this->createStub(AdapterInterface::class);
        $select = $this->createMock(Select::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnCallback(static fn ($name) => $name);
        $adapter->method('select')->willReturn($select);
        $adapter->method('fetchCol')->willReturn([17]);
        $select->method('distinct')->willReturnSelf();
        $select->method('from')->willReturnSelf();
        $select->expects(self::once())->method('where')->with('product_id IN (?)', [98])->willReturnSelf();
        $context = new Context($resource);
        $facts = $context->facts($vars, self::SOURCE, ['sku', 'category', 'tracking'], ['8']);
        self::assertSame([
            'customer_group' => 8, 'order_total' => '123.5000', 'country' => 'PT', 'currency' => 'EUR',
            'payment' => 'stripe', 'shipping' => 'custom_export', 'status' => 'processing', 'coupon' => '',
            'customer_type' => 'registered', 'segment' => 'b2b', 'sku' => ['SAC-ÉTÉ'], 'category' => ['17'], 'tracking' => 'yes',
        ], $facts);
        $runtime = $this->runtime($context, ['tracking' => [
            ['type' => 'carrier', 'code' => 'ups', 'url' => 'https://carrier.example/track/{number}'],
            ['type' => 'method', 'code' => 'custom_export', 'url' => 'https://store.example/track/{number}'],
        ]]);
        [, $prepared, $scope] = $runtime->prepare(Runtime::trackingLink('{{var kk_tracking.url|escape}}'), self::SOURCE, 2, $vars, true);
        self::assertSame('https://store.example/track/parcel%2312%2F76', $prepared['kk_tracking']['url']);
        self::assertSame('', $runtime->trackUrl($track));
        self::assertSame($prepared['kk_tracking']['url'], $runtime->within($scope, fn () => $runtime->trackUrl($track)));
        self::assertSame('', $runtime->trackUrl($track));
    }

    public function testCompiledConditionsAndTrackingApplyToNestedRowsAndSimulation(): void
    {
        $parent = ['mode' => 'all', 'children' => [['field' => 'country', 'operator' => 'is', 'value' => 'GB']]];
        $child = ['mode' => 'all', 'children' => [['field' => 'currency', 'operator' => 'is', 'value' => 'EUR']]];
        $compiler = new Compiler(new Validator(), new PlainText());
        $compiled = $compiler->render(['subject' => 'Thanks from [[kk_global.signature]]', 'blocks' => [
            ['type' => 'button', 'text' => 'Track parcel', 'url' => '@tracking'],
            ['type' => 'text', 'text' => 'Special delivery region', 'rules' => $parent],
            ['type' => 'text', 'text' => 'Standard information'],
        ]], [], ['source' => self::SOURCE]);
        self::assertSame(self::SOURCE, Runtime::source($compiled['html']));
        self::assertStringContainsString('kk_tracking.url', $compiled['html']);
        $context = new Context($this->createStub(ResourceConnection::class));
        $runtime = $this->runtime($context, ['variables' => Variables::normalize([['code' => 'signature', 'value' => 'Atelier']])]);
        [$result, $vars] = $runtime->prepare($compiled['html'], self::SOURCE, 1, ['kk_simulation' => ['country' => 'PT']], true);
        self::assertStringNotContainsString('Special delivery region', $result);
        self::assertStringContainsString('Standard information', $result);
        self::assertStringContainsString('Track parcel', $result);
        self::assertSame('https://example.com/preview/tracking', $vars['kk_tracking']['url']);
        self::assertStringNotContainsString('kk-condition', $result);
        [$missingTrack] = $runtime->prepare($compiled['html'], self::SOURCE, 1, ['kk_simulation' => ['tracking' => 'no']], true);
        self::assertStringNotContainsString('Track parcel', $missingTrack);
        [, $vars] = $runtime->prepare($compiled['subject'], self::SOURCE, 1, ['kk_simulation' => []], false);
        self::assertSame(['signature' => 'Atelier'], $vars['kk_global']);
        [, $vars] = $runtime->prepare('{{var kk_global.unknown|escape}}', self::SOURCE, 1, [], false);
        self::assertSame(['unknown' => ''], $vars['kk_global']);
        $nested = Runtime::conditional('first' . Runtime::conditional('child', $child) . 'last', $parent);
        self::assertSame('firstlast', $runtime->prepare($nested, self::SOURCE, 1, ['kk_simulation' => []], true)[0]);
        self::assertSame('', $runtime->prepare($nested, self::SOURCE, 1, ['kk_simulation' => ['country' => 'PT']], true)[0]);
    }

    public function testVariableProviderUsesFallbackAndEventPermission(): void
    {
        $provider = new class implements VariableProviderInterface {
            public function fields(): array
            {
                return ['tagline' => 'Tagline'];
            }
            public function resolve(string $field, string $event, int $storeId, array $templateVariables): ?string
            {
                return $storeId === 3 ? 'Livraison & suivi' : null;
            }
        };
        $variables = new Variables($this->createStub(StoreVariables::class), new NullLogger(), ['atelier' => $provider]);
        $rows = Variables::normalize([['code' => 'tagline', 'provider' => 'atelier.tagline', 'fallback' => 'Atelier', 'events' => [self::SOURCE]]]);
        self::assertSame(['tagline' => 'Livraison & suivi'], $variables->resolve($rows, self::SOURCE, 3, [], ['tagline']));
        self::assertSame(['tagline' => 'Atelier'], $variables->resolve($rows, self::SOURCE, 2, [], ['tagline']));
        self::assertSame([], $variables->resolve($rows, 'sales_email_order_template', 3, [], ['tagline']));
    }

    public function testAllTrackingPresetsAcceptAParcelNumberAndRejectCredentialsOrHostSubstitution(): void
    {
        foreach (Tracking::PRESETS as $url) {
            $mapping = Tracking::normalize([['type' => 'carrier', 'code' => 'carrier', 'url' => $url]]);
            self::assertStringContainsString('KK%2F123', Tracking::link($mapping, '', 'carrier', 'KK/123'));
        }
        $this->expectException(LocalizedException::class);
        Tracking::normalize([['type' => 'carrier', 'code' => 'carrier', 'url' => 'https://{number}.example.org/track']]);
    }

    public function testRecordSearchAlwaysScopesToEventStoreAndGuestAndSelectsNoPrivateColumns(): void
    {
        $resource = $this->createStub(ResourceConnection::class);
        $adapter = $this->createStub(AdapterInterface::class);
        $select = $this->createMock(Select::class);
        $config = $this->createStub(Config::class);
        $config->method('getStatuses')->willReturn(['complete' => 'Complete']);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnCallback(static fn ($name) => $name);
        $adapter->method('select')->willReturn($select);
        $select->expects(self::once())->method('from')->with(['doc' => 'sales_invoice'], ['entity_id', 'increment_id', 'created_at'])->willReturnSelf();
        $select->expects(self::once())->method('joinInner')->with(['sale' => 'sales_order'], 'sale.entity_id = doc.order_id', ['order_increment' => 'increment_id', 'status'])->willReturnSelf();
        $conditions = [];
        $select->method('where')->willReturnCallback(static function ($field, $value) use (&$conditions, $select) {
            $conditions[$field] = $value;
            return $select;
        });
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $adapter->method('fetchAll')->willReturn([['entity_id' => 10, 'increment_id' => 'INV_10']]);
        $search = new RecordSearch($resource, $config);
        $output = $search->search('sales_email_invoice_guest_template', 3, [
            'increment' => 'INV_', 'email' => 'example@example.org', 'status' => 'complete', 'to' => '2026-03-20',
        ]);
        self::assertSame([
            'doc.store_id = ?' => 3, 'sale.store_id = ?' => 3, 'sale.customer_is_guest = ?' => 1,
            "doc.increment_id LIKE ? ESCAPE '!'" => 'INV!_%', 'sale.customer_email = ?' => 'example@example.org',
            'sale.status = ?' => 'complete', 'doc.created_at < ?' => '2026-03-21 00:00:00',
        ], $conditions);
        self::assertSame([['entity_id' => 10, 'increment_id' => 'INV_10']], $output['records']);
    }

    private function runtime(Context $context, array $settings): Runtime
    {
        $repository = $this->createStub(Settings::class);
        $repository->method('read')->willReturn(['settings' => $settings]);
        $logger = new NullLogger();
        $commerce = $this->createStub(\KramKit\EmailTemplates\Model\Dynamic\Commerce::class);
        $commerce->method('render')->willReturnArgument(0);
        return new Runtime($repository, $context, new Variables($this->createStub(StoreVariables::class), $logger),
            $this->createStub(Shipping::class), $logger, $commerce);
    }
}
