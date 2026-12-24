<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\Sales\Formatter;
use KramKit\EmailTemplates\Model\Sales\Html;
use KramKit\EmailTemplates\Model\Sales\ItemRenderer;
use KramKit\EmailTemplates\Model\Sales\Settings;
use Magento\Sales\Block\Order\Email\Invoice\Items as InvoiceItems;
use Magento\Sales\Block\Order\Email\Shipment\Items as ShipmentItems;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice\Item as InvoiceItem;
use Magento\Sales\Model\Order\Item as OrderItem;
use Magento\Sales\Model\Order\Shipment\Item as ShipmentItem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SalesTest extends TestCase
{
    #[DataProvider('sources')]
    public function testSectionsFollowMerchantOrderAndKeepNativeDetails(string $kind, string $suffix): void
    {
        $native = self::native($kind);
        $settings = [
            'order' => ['items', 'payment', 'summary'],
            'hidden' => ['billing', 'delivery'],
            'items' => ['sku' => false, 'quantity' => false, 'amount' => false, 'unit_price' => true],
            'hidden_totals' => ['discount', 'tax'],
            'labels' => ['summary' => 'Récapitulatif & 更新', 'total_grand_total' => 'Final amount'],
        ];
        $source = 'sales_email_' . $kind . '_' . $suffix . 'template';
        $template = Formatter::prepare($native, $settings, $source);
        self::assertNotSame($native, $template);
        $output = Formatter::render(self::synthesize($template), $template);
        self::assertStringNotContainsString('kramkit-sales', $output);
        self::assertStringNotContainsString('data-kramkit-section', $output);
        self::assertStringNotContainsString('TOTE-01', $output);
        self::assertStringNotContainsString('item-qty', $output);
        self::assertStringNotContainsString('item-price', $output);
        self::assertStringNotContainsString('Billing address', $output);
        self::assertStringNotContainsString('Local delivery', $output);
        self::assertStringContainsString('Shipping address', $output);
        self::assertStringContainsString('Please leave at reception.', $output);
        self::assertStringContainsString('https://example.com/account', $output);
        self::assertStringContainsString('Récapitulatif &amp; 更新', $output);
        self::assertLessThan(strpos($output, 'Card ending in 0421'), strpos($output, 'Canvas tote'));
        self::assertLessThan(strpos($output, 'Document #123'), strpos($output, 'Card ending in 0421'));
        if ($kind === 'shipment') {
            self::assertStringContainsString('https://example.com/track', $output);
            self::assertStringNotContainsString('order-totals', $output);
            self::assertStringNotContainsString('Unit price excl. tax', $output);
        } else {
            self::assertStringContainsString('Unit price excl. tax: $12.00', $output);
            self::assertStringContainsString('Final amount', $output);
            self::assertStringNotContainsString('class="discount"', $output);
            self::assertStringNotContainsString('class="totals-tax"', $output);
        }
    }

    public function testVirtualDocumentsAndCustomTemplateFallback(): void
    {
        $source = 'sales_email_order_template';
        $native = self::native('order');
        self::assertSame($native, Formatter::prepare($native, [], $source));
        $custom = str_replace('order-details', 'my-details', $native);
        self::assertSame($custom, Formatter::prepare($custom, ['layout' => 'stacked'], $source));
        $template = Formatter::prepare($native, ['layout' => 'stacked'], $source);
        $output = Formatter::render(self::synthesize($template, true), $template);
        self::assertStringNotContainsString('Shipping address', $output);
        self::assertStringNotContainsString('Local delivery', $output);
        self::assertStringContainsString('Billing address', $output);
        $unrecognized = str_replace('class="item-info"', 'class="other-item-cell"', self::synthesize($template));
        $output = Formatter::render($unrecognized, $template);
        self::assertStringContainsString('class="other-item-cell"', $output);
        self::assertStringContainsString('class="email-summary"', $output);
        self::assertStringNotContainsString('data-kramkit-section', $output);
    }

    public function testSettingsAreBoundedAndMerchantTextIsEscaped(): void
    {
        $settings = Settings::normalize([
            'order' => ['shipping', 'invalid', 'shipping'],
            'hidden' => [0, 'payment', null],
            'labels' => [
                'payment' => '<img src=x onerror=alert(1)>',
                'billing' => '{{var payment_html|raw}}',
                'item_sku' => 'Artikel & "Ref."',
                'items' => str_repeat('a', 81),
            ],
        ]);
        self::assertSame('shipping', $settings['order'][0]);
        self::assertSame(['payment'], $settings['hidden']);
        self::assertSame(['item_sku' => 'Artikel & "Ref."'], $settings['labels']);
        $template = Formatter::prepare(self::native('order'), $settings, 'sales_email_order_template');
        $output = Formatter::render(self::synthesize($template), $template);
        self::assertStringContainsString('Artikel &amp; "Ref.": TOTE-01', $output);
        self::assertStringNotContainsString('onerror', $output);
        self::assertSame($settings, Settings::decode(Settings::encode('order', $settings))['sales']);
        self::assertSame([], Settings::decode('invalid'));
    }

    public function testHidingItemsPreservesTheirNativeGiftMessage(): void
    {
        $template = Formatter::prepare(self::native('order'), ['hidden' => ['items']], 'sales_email_order_template');
        $rendered = str_replace(
            '</tbody><tfoot class="order-totals">',
            '<tr><td class="item-extra" colspan="3"><table class="message-gift"><tr><td>Enjoy the gift!</td>'
                . '</tr></table></td></tr></tbody><tfoot class="order-totals">',
            self::synthesize($template)
        );
        $output = Html::fragment(Formatter::render($rendered, $template));
        $xpath = new \DOMXPath($output->ownerDocument);
        self::assertSame(0, $xpath->query('.//*[@class="product-name"]', $output)->length);
        self::assertSame('Enjoy the gift!', $xpath->query('.//*[@class="message-gift"]', $output)->item(0)->textContent);
        self::assertSame(1, $xpath->query('.//*[@class="order-totals"]', $output)->length);
    }

    public function testMovableSectionsKeepNativeActionsAndRenderEachDetailOnce(): void
    {
        $source = 'sales_email_shipment_template';
        $native = self::native('shipment');
        $template = '<section id="items">' . Formatter::slot('items') . '</section>'
            . Formatter::prepare($native, [], $source, ['items', 'payment'])
            . '<section id="payment">' . Formatter::slot('payment') . '</section>';
        $output = Formatter::render(self::synthesize($template), $template);
        self::assertSame(1, substr_count($output, 'Canvas tote'));
        self::assertSame(1, substr_count($output, 'Card ending in 0421'));
        self::assertLessThan(strpos($output, 'https://example.com/account'), strpos($output, 'Canvas tote'));
        self::assertLessThan(strpos($output, 'Card ending in 0421'), strpos($output, 'https://example.com/track'));
        self::assertStringContainsString('Billing address', $output);
        self::assertStringNotContainsString('kk-sales-slot', $output);
    }

    public function testUnsupportedRenderedMarkupKeepsSalesDetailsAtTheirNativePosition(): void
    {
        $source = 'sales_email_order_template';
        $template = Formatter::slot('items') . Formatter::prepare(self::native('order'), [], $source, ['items']);
        $result = Formatter::render(str_replace('class="item-info"', 'class="other-item-cell"', self::synthesize($template)), $template);
        self::assertSame(1, substr_count($result, 'Canvas tote'));
        self::assertLessThan(strpos($result, 'Canvas tote'), strpos($result, 'Document #123'));
        self::assertStringNotContainsString('kk-sales-slot', $result);
    }

    public function testRendererUsesDocumentAmountsAndLeavesShipmentAmountsOut(): void
    {
        $options = [
            'items' => ['line_total' => true, 'tax' => true],
            'labels' => ['item_line_total' => 'Recorded subtotal', 'item_tax' => 'Recorded tax'],
        ];
        $order = $this->createStub(Order::class);
        $order->method('formatPriceTxt')->willReturnCallback(static fn(float $amount): string => 'EUR ' . $amount);
        $orderItem = $this->createStub(OrderItem::class);
        $orderItem->method('isChildrenCalculated')->willReturn(false);
        $invoiceItem = $this->createStub(InvoiceItem::class);
        $invoiceItem->method('getOrderItem')->willReturn($orderItem);
        $invoiceItem->method('getRowTotal')->willReturn(13.5);
        $invoiceItem->method('getTaxAmount')->willReturn(1.25);
        $invoice = $this->createMock(InvoiceItems::class);
        $invoice->method('getOrder')->willReturn($order);
        $invoice->expects($this->once())->method('getData')->with('kramkit_sales')
            ->willReturn(Settings::encode('invoice', $options));
        $rows = '<tr><td class="item-info"><p class="product-name">Wool coat</p></td>'
            . '<td class="item-qty">1</td><td class="item-price">EUR 14.75</td></tr>';
        $renderer = new ItemRenderer();
        $output = $renderer->afterGetItemHtml($invoice, $rows, $invoiceItem);
        self::assertStringContainsString('Recorded subtotal: EUR 13.5', $output);
        self::assertStringContainsString('Recorded tax: EUR 1.25', $output);
        self::assertStringContainsString('class="item-price">EUR 14.75', $output);

        $shipment = $this->createMock(ShipmentItems::class);
        $shipment->method('getOrder')->willReturn($order);
        $shipment->expects($this->once())->method('getData')->with('kramkit_sales')
            ->willReturn(Settings::encode('shipment', $options));
        $shipmentItem = $this->createStub(ShipmentItem::class);
        $shipmentItem->method('getOrderItem')->willReturn($orderItem);
        self::assertSame($rows, $renderer->afterGetItemHtml($shipment, $rows, $shipmentItem));
    }

    public static function sources(): iterable
    {
        foreach (['order', 'invoice', 'creditmemo', 'shipment'] as $kind) {
            yield $kind . ' registered' => [$kind, ''];
            yield $kind . ' guest' => [$kind, 'guest_'];
        }
    }

    private static function native(string $kind): string
    {
        $handle = $kind === 'order' ? 'sales_email_order_items' : 'sales_email_order_' . $kind . '_items';
        $tracking = $kind === 'shipment' ? '{{layout handle="sales_email_order_shipment_track"}}' : '';
        return '<table><tr class="email-intro"><td><a href="https://example.com/account">Your account</a></td></tr>'
            . '<tr class="email-summary"><td><h1>Document #123</h1></td></tr>'
            . '<tr class="email-information"><td><p>Please leave at reception.</p>' . $tracking
            . '<table class="order-details"><tr><td><h3>Billing</h3>{{var formattedBillingAddress|raw}}</td>'
            . '{{depend physical}}<td><h3>Shipping</h3>{{var formattedShippingAddress|raw}}</td>{{/depend}}</tr>'
            . '<tr><td><h3>Payment</h3>{{var payment_html|raw}}</td>'
            . '{{depend physical}}<td><h3>Delivery</h3>{{var order.shipping_description}}</td>{{/depend}}</tr></table>'
            . '{{layout handle="' . $handle . '" area="frontend"}}</td></tr></table>';
    }

    private static function synthesize(string $template, bool $virtual = false): string
    {
        $template = preg_replace('~\{\{depend physical\}\}(.*?)\{\{/depend\}\}~s', $virtual ? '' : '$1', $template);
        $template = preg_replace_callback(
            '~\{\{layout\b[^{}]*\}\}~',
            static fn(array $match): string => Formatter::sampleLayout($match[0], ''),
            $template
        );
        $template = preg_replace('~\{\{trans "([^"]+)"\}\}~', '$1', $template);
        return strtr($template, [
            '{{var formattedBillingAddress|raw}}' => 'Billing address',
            '{{var formattedShippingAddress|raw}}' => 'Shipping address',
            '{{var payment_html|raw}}' => 'Card ending in 0421',
            '{{var order.shipping_description}}' => 'Local delivery',
        ]);
    }
}
