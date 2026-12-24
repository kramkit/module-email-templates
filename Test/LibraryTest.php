<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\Library;
use KramKit\EmailTemplates\Model\Library\Catalog;
use Magento\Email\Model\Template\Config;
use Magento\Email\Model\TemplateFactory;
use Magento\Store\Model\App\Emulation;
use PHPUnit\Framework\TestCase;

final class LibraryTest extends TestCase
{
    public function testCatalogHasOnlySafeTokensAndCompleteEvents(): void
    {
        self::assertArrayHasKey('sales_email_order_guest_template', Catalog::EVENTS);
        self::assertArrayHasKey('customer_password_forgot_email_template', Catalog::EVENTS);
        foreach (Catalog::EVENTS as $event) {
            self::assertNotEmpty($event['path']);
            self::assertContains($event['scope'], ['stores', 'websites', 'default', 'manual']);
            foreach ($event['tokens'] as $token => $label) {
                self::assertMatchesRegularExpression('/^[a-zA-Z_]\w*(?:\.[a-zA-Z_]\w*)*$/', $token);
                self::assertNotEmpty($label);
            }
        }
    }

    public function testRegisteredIntegrationCanProvideFictionalSampleAndDirectPath(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getTemplateType')->willReturn('html');
        $config->method('getTemplateArea')->willReturn('frontend');
        $id = 'workshop_booking_confirmation';
        $event = [
            'label' => 'Booking confirmation', 'group' => 'Bookings', 'path' => 'workshop/email/confirmation',
            'scope' => 'stores', 'heading' => 'Booking confirmed', 'preheader' => 'Your workshop details',
            'tokens' => ['booking_ref' => 'Booking reference'], 'sample' => ['booking_ref' => 'DEMO-104'], 'direct' => true,
        ];
        $library = new Library($config, $this->createStub(TemplateFactory::class), $this->createStub(Emulation::class),
            [$id => $event, 'sales_email_order_template' => $event]);
        self::assertSame($event, $library->all()[$id]);
        self::assertSame($event['path'], $library->directPath($id));
        self::assertNull($library->directPath('sales_email_order_template'));
        self::assertNull($library->directPath('unknown_extension'));
    }

    public function testOnlyFrontendHtmlTemplatesAreAvailable(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getTemplateType')->willReturnCallback(static fn(string $id) =>
            $id === 'sales_email_order_template' ? 'text' : 'html');
        $config->method('getTemplateArea')->willReturnCallback(static fn(string $id) =>
            $id === 'sales_email_order_guest_template' ? 'adminhtml' : 'frontend');
        $library = new Library($config, $this->createStub(TemplateFactory::class), $this->createStub(Emulation::class));
        self::assertArrayNotHasKey('sales_email_order_template', $library->all());
        self::assertArrayNotHasKey('sales_email_order_guest_template', $library->all());
        self::assertCount(count(Catalog::EVENTS) - 2, $library->all());
    }
}
