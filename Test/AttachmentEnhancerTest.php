<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\AssetStorage;
use KramKit\EmailTemplates\Model\Mail\AttachmentFormats;
use KramKit\EmailTemplates\Model\Mail\AttachmentRules;
use KramKit\EmailTemplates\Model\Mail\Enhancer;
use KramKit\EmailTemplates\Model\Mail\Message;
use KramKit\EmailTemplates\Model\Mail\MimeComposer;
use KramKit\EmailTemplates\Model\Mail\PlainText;
use KramKit\EmailTemplates\Model\PublicationLookup;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Mail\Address;
use Magento\Framework\Mail\AddressFactory;
use Magento\Framework\Mail\EmailMessage;
use Magento\Framework\Mail\MimeMessage;
use Magento\Framework\Mail\MimeMessageInterfaceFactory;
use Magento\Framework\Mail\MimePart;
use Magento\Sales\Api\CreditmemoRepositoryInterface;
use Magento\Sales\Api\Data\InvoiceInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderItemInterface;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Api\ShipmentRepositoryInterface;
use Magento\Sales\Model\Order\Invoice as InvoiceEntity;
use Magento\Sales\Model\Order\Pdf\CreditmemoFactory;
use Magento\Sales\Model\Order\Pdf\Invoice;
use Magento\Sales\Model\Order\Pdf\InvoiceFactory;
use Magento\Sales\Model\Order\Pdf\ShipmentFactory;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mime\Part\Multipart\AlternativePart;
use Symfony\Component\Mime\Part\Multipart\MixedPart;
use Symfony\Component\Mime\Part\TextPart;

final class AttachmentEnhancerTest extends TestCase
{
    public function testConditionalFilesUseTheirRealMimeAndListOrder(): void
    {
        $lookup = $this->createStub(PublicationLookup::class);
        $lookup->method('find')->willReturn([
            'source' => 'sales_email_order_template', 'store_id' => 3, 'plain' => true,
            'attachments' => [
                ['type' => 'static', 'file' => str_repeat('a', 64), 'filename' => 'content.txt',
                    'skus' => ['BA-1'], 'min_total' => '15.00'],
                ['type' => 'static', 'file' => str_repeat('b', 64), 'filename' => 'parts.csv'],
                ['type' => 'static', 'file' => str_repeat('c', 64), 'filename' => 'disabled.txt', 'enabled' => false],
                ['type' => 'static', 'file' => str_repeat('d', 64), 'filename' => 'conditional.txt', 'skus' => ['BA-2']],
                ['type' => 'static', 'file' => str_repeat('e', 64), 'filename' => 'format.png'],
            ],
        ]);
        $assets = $this->createMock(AssetStorage::class);
        $assets->expects(self::exactly(2))->method('attachment')->willReturnMap([
            [str_repeat('a', 64), 'content.txt', 'Content'],
            [str_repeat('b', 64), 'parts.csv', "SKU,Name\n"],
        ]);
        $enhancer = $this->enhancer($lookup, $assets, $this->config('txt,csv'));
        $message = $this->message();
        $item = $this->createStub(OrderItemInterface::class);
        $item->method('getSku')->willReturn('BA-1');
        $order = $this->order();
        $order->method('getGrandTotal')->willReturn(15.00);
        $order->method('getItems')->willReturn([$item]);

        $enhancer->apply($message, ['id' => 12, 'options' => ['store' => 3], 'vars' => ['order' => $order]]);
        $body = Message::fromMagento($message)?->body();
        self::assertInstanceOf(MixedPart::class, $body);
        [$alternative, $text, $csv] = $body->getParts();
        self::assertInstanceOf(AlternativePart::class, $alternative);
        self::assertSame('text/plain', $text->getMediaType() . '/' . $text->getMediaSubtype());
        self::assertSame('text/csv', $csv->getMediaType() . '/' . $csv->getMediaSubtype());
        self::assertStringContainsString('parts.csv', $csv->toString());
    }

    public function testGlobalSwitchLeavesPlainTextAvailableWithoutReadingFiles(): void
    {
        $lookup = $this->createStub(PublicationLookup::class);
        $lookup->method('find')->willReturn([
            'source' => 'sales_email_order_template', 'store_id' => 0, 'plain' => true,
            'attachments' => [['type' => 'static', 'file' => str_repeat('a', 64), 'filename' => 'content.txt']],
        ]);
        $assets = $this->createMock(AssetStorage::class);
        $assets->expects(self::never())->method('attachment');
        $enhancer = $this->enhancer($lookup, $assets, $this->config('', false));
        $message = $this->message();
        $enhancer->apply($message, ['id' => 12, 'options' => ['store' => 3]]);
        self::assertInstanceOf(AlternativePart::class, Message::fromMagento($message)?->body());
    }

    #[DataProvider('invoiceContexts')]
    public function testSalesPdfRequiresMatchingTemplateContextAndPersistedOrder(
        int $templateStore,
        int $variableOrder,
        int $persistedOrder,
        int $persistedStore,
        bool $readsRepository,
        bool $includesPdf,
        int $generatedSize = 0
    ): void {
        $lookup = $this->createStub(PublicationLookup::class);
        $lookup->method('find')->willReturn([
            'source' => 'sales_email_invoice_template', 'store_id' => $templateStore,
            'attachments' => [['type' => 'sales', 'filename' => 'bill-{increment_id}-{order_increment_id}.pdf']],
        ]);
        $candidate = $this->createStub(InvoiceInterface::class);
        $candidate->method('getEntityId')->willReturn(29);
        $candidate->method('getOrderId')->willReturn($variableOrder);
        $candidate->method('getStoreId')->willReturn(3);
        $persisted = $this->createStub(InvoiceEntity::class);
        $persisted->method('getEntityId')->willReturn(29);
        $persisted->method('getOrderId')->willReturn(17);
        $persisted->method('getStoreId')->willReturn(3);
        $persisted->method('getOrder')->willReturn($this->order($persistedOrder, $persistedStore));
        $persisted->method('getIncrementId')->willReturn('INV-29');
        $repository = $this->createMock(InvoiceRepositoryInterface::class);
        $repository->expects($readsRepository ? self::once() : self::never())->method('get')
            ->with(29)->willReturn($persisted);
        $pdfFactory = $this->createMock(InvoiceFactory::class);
        $pdfFactory->expects($includesPdf ? self::once() : self::never())->method('create')
            ->willReturnCallback(function () use ($persisted, $generatedSize): Invoice {
                $generator = $this->createMock(Invoice::class);
                $pdf = new \Zend_Pdf();
                if ($generatedSize) {
                    $pdf = $this->createStub(\Zend_Pdf::class);
                    $pdf->method('render')->willReturn('%PDF-1.4' . str_repeat(' ', $generatedSize) . '%%EOF');
                }
                $generator->expects(self::once())->method('getPdf')->with([$persisted])->willReturn($pdf);
                return $generator;
            });
        $enhancer = $this->enhancer($lookup, $this->createStub(AssetStorage::class), $this->config('pdf'), $repository, $pdfFactory);
        $message = $this->message();

        if ($generatedSize > AttachmentFormats::MAX_MESSAGE_BYTES) {
            $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
            $this->expectExceptionMessage('Keep the combined attachments within 8 MB.');
        }
        $enhancer->apply($message, [
            'id' => 12, 'options' => ['store' => 3],
            'vars' => ['order' => $this->order(), 'order_id' => 17, 'invoice' => $candidate, 'invoice_id' => 29],
        ]);
        $body = Message::fromMagento($message)?->body();
        if ($includesPdf) {
            self::assertInstanceOf(MixedPart::class, $body);
            $part = $body->getParts()[1];
            self::assertSame('application/pdf', $part->getMediaType() . '/' . $part->getMediaSubtype());
            self::assertStringContainsString('bill-INV-29-ORD-17.pdf', $part->toString());
        } else {
            self::assertInstanceOf(TextPart::class, $body);
        }
    }

    public static function invoiceContexts(): array
    {
        return [
            'matching' => [3, 17, 17, 3, true, true],
            'generated PDF over upload limit' => [3, 17, 17, 3, true, true, 2600000],
            'generated PDF over message limit' => [3, 17, 17, 3, true, true, 8388609],
            'store publication' => [4, 17, 17, 3, false, false],
            'variable order mismatch' => [3, 49, 17, 3, false, false],
            'persisted order mismatch' => [3, 17, 49, 3, true, false],
            'persisted store mismatch' => [3, 17, 17, 4, true, false],
        ];
    }

    private function order(int $id = 17, int $store = 3): OrderInterface
    {
        $order = $this->createStub(OrderInterface::class);
        $order->method('getEntityId')->willReturn($id);
        $order->method('getStoreId')->willReturn($store);
        $order->method('getIncrementId')->willReturn('ORD-' . $id);
        return $order;
    }

    private function message(): EmailMessage
    {
        return new EmailMessage(
            new MimeMessage([new MimePart('<p>Hello</p>', 'text/html')]),
            [new Address('recipient@example.com', null)],
            $this->createStub(MimeMessageInterfaceFactory::class),
            $this->createStub(AddressFactory::class),
            logger: new NullLogger()
        );
    }

    private function config(string $formats, bool $enabled = true): ScopeConfigInterface
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('isSetFlag')->with(AttachmentFormats::CONFIG_ENABLED)->willReturn($enabled);
        $config->method('getValue')->with(AttachmentFormats::CONFIG_FORMATS, ScopeInterface::SCOPE_STORE, 3)->willReturn($formats);
        return $config;
    }

    private function enhancer(
        PublicationLookup $lookup,
        AssetStorage $assets,
        ScopeConfigInterface $config,
        ?InvoiceRepositoryInterface $invoices = null,
        ?InvoiceFactory $invoicePdf = null
    ): Enhancer {
        return new Enhancer(
            $lookup,
            $assets,
            $invoices ?? $this->createStub(InvoiceRepositoryInterface::class),
            $this->createStub(ShipmentRepositoryInterface::class),
            $this->createStub(CreditmemoRepositoryInterface::class),
            $invoicePdf ?? $this->createStub(InvoiceFactory::class),
            $this->createStub(ShipmentFactory::class),
            $this->createStub(CreditmemoFactory::class),
            new MimeComposer(new PlainText()),
            new AttachmentRules($assets),
            $config
        );
    }
}
