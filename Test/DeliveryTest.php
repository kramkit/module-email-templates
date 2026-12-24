<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

foreach (['Policy', 'Providers', 'Repository', 'SalesContext', 'Tracking', 'Recorder', 'Resend', 'Experiments', 'Manager'] as $model) {
    require_once __DIR__ . '/../Model/Delivery/' . $model . '.php';
}
require_once __DIR__ . '/../Model/PublicationLookup.php';
require_once __DIR__ . '/../Controller/Tracking/Postmark.php';

use KramKit\EmailTemplates\Controller\Tracking\Postmark;
use KramKit\EmailTemplates\Model\Delivery\Experiments;
use KramKit\EmailTemplates\Model\Delivery\Manager;
use KramKit\EmailTemplates\Model\Delivery\Providers;
use KramKit\EmailTemplates\Model\Delivery\Policy;
use KramKit\EmailTemplates\Model\Delivery\Recorder;
use KramKit\EmailTemplates\Model\Delivery\Repository;
use KramKit\EmailTemplates\Model\Delivery\Resend;
use KramKit\EmailTemplates\Model\Delivery\SalesContext;
use KramKit\EmailTemplates\Model\Delivery\Tracking;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Mail\Address;
use Magento\Framework\Mail\AddressFactory;
use Magento\Framework\Mail\EmailMessage;
use Magento\Framework\Mail\MimeMessage;
use Magento\Framework\Mail\MimeMessageInterfaceFactory;
use Magento\Framework\Mail\MimePart;
use Magento\Framework\Mail\TransportInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\AlternativePart;
use Symfony\Component\Mime\Part\Multipart\MixedPart;
use Symfony\Component\Mime\Part\TextPart;

final class DeliveryTest extends TestCase
{
    public function testTransportFailureKeepsOriginalExceptionAndStoresOnlyDeliveryMetadata(): void
    {
        $policy = $this->policy(['enabled']);
        $sales = $this->createStub(SalesContext::class);
        $sales->method('store')->willReturn(3);
        $sales->method('describe')->willReturn([
            'published' => false, 'source' => 'sales_email_invoice_template',
            'order_id' => 7, 'order_number' => '000007', 'entity_id' => 8, 'email' => 'person@example.com',
        ]);
        $db = $this->createMock(Repository::class);
        $db->expects(self::once())->method('start')->with(self::callback(static function (array $rows): bool {
            self::assertCount(1, $rows);
            self::assertSame('p***@e***', $rows[0]['recipient_mask']);
            self::assertSame(1, $rows[0]['resendable']);
            self::assertSame(8, $rows[0]['entity_id']);
            self::assertStringNotContainsString('person@example.com', json_encode($rows));
            self::assertArrayNotHasKey('subject', $rows[0]);
            return true;
        }), [])->willReturn([2]);
        $db->expects(self::once())->method('finish')->with([2], 'failed');
        $addresses = $this->createStub(AddressFactory::class);
        $addresses->method('create')->willReturnCallback(
            static fn(array $data): Address => new Address($data['email'], $data['name'])
        );
        $message = new EmailMessage(
            new MimeMessage([new MimePart('<p>Private message</p>', 'text/html')]),
            [new Address('person@example.com', 'Personal Name')],
            $this->createStub(MimeMessageInterfaceFactory::class),
            $addresses,
            logger: new NullLogger()
        );
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('getMessage')->willReturn($message);
        $recorder = new Recorder($policy, $sales, $db, $this->createStub(Tracking::class), new NullLogger(), new Providers($policy));
        $recorder->register($transport, ['id' => 12]);
        $error = new \RuntimeException('private SMTP details');
        try {
            $recorder->send($transport, static fn() => throw $error);
            self::fail('Transport error should reach the caller.');
        } catch (\RuntimeException $caught) {
            self::assertSame($error, $caught);
        }
    }

    public function testPublicTrackingRetainsMultipartAndSkipsConfidentialOrExternalLinks(): void
    {
        $policy = $this->policy(['opens', 'clicks', 'purchases', 'revenue']);
        $store = $this->createStub(Store::class);
        $store->method('getBaseUrl')->willReturn('https://shop.example/fr/');
        $store->method('getCode')->willReturn('fr');
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStore')->with(3)->willReturn($store);
        $tracking = new Tracking($policy, $stores);
        $product = 'https://shop.example/fr/catalog/product/view/id/10/';
        $secret = $product . '?token=private';
        $reset = 'https://shop.example/fr/customer/account/resetPassword/?token=private';
        $external = 'https://outside.example/catalog/product/view/id/10/';
        $markup = '<html><body><table><tr data-kk-track-block="0"><td><table><tr><td>' . implode('', array_map(
            static fn(string $url): string => '<a href="' . $url . '">Link</a>',
            [$product, $secret, $reset, $external]
        )) . '</td></tr></table></td></tr></table></body></html>';
        $plain = new TextPart('Fallback text');
        $file = new DataPart('PDF content', 'invoice.pdf', 'application/pdf');
        $mime = new MixedPart(new AlternativePart($plain, (new TextPart($markup, 'UTF-8', 'html'))->setDisposition('inline')), $file);

        [$modified, $open, $links] = $tracking->prepare($mime, 3);

        $parts = $modified->getParts();
        [$renderedPlain, $renderedHtml] = $parts[0]->getParts();
        self::assertSame($plain, $renderedPlain);
        self::assertSame($file, $parts[1]);
        self::assertCount(1, $links);
        self::assertSame(10, $links[0]['product_id']);
        self::assertSame('0', $links[0]['block_path']);
        self::assertSame('kramkit_recommendations', $links[0]['campaign']);
        self::assertTrue(Policy::validToken($open));
        self::assertStringContainsString('kkmailtrack/tracking/pixel', $renderedHtml->getBody());
        self::assertStringContainsString('kkmailtrack/tracking/click', $renderedHtml->getBody());
        self::assertStringContainsString('href="' . $secret . '"', $renderedHtml->getBody());
        self::assertStringContainsString('href="' . $reset . '"', $renderedHtml->getBody());
        self::assertStringContainsString('href="' . $external . '"', $renderedHtml->getBody());
        self::assertStringNotContainsString('href="' . $product . '"', $renderedHtml->getBody());
        self::assertSame($product . '?utm_source=store&utm_medium=email&utm_campaign=spring',
            $tracking->destination($store, 10, 'spring'));
        self::assertNull($tracking->destination($store, 0, 'https://outside.example/'));
    }

    public function testResendAccessAndSensitivityAreCheckedBeforePersistence(): void
    {
        $access = $this->createStub(AuthorizationInterface::class);
        $access->method('isAllowed')->willReturnCallback(static fn(string $resource): bool =>
            in_array($resource, ['KramKit_EmailTemplates::resend', 'Magento_Sales::actions_view', 'Magento_Sales::email'], true));
        $resend = (new \ReflectionClass(Resend::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Resend::class, 'access'))->setValue($resend, $access);
        self::assertTrue($resend->allowed('sales_email_order_guest_template'));
        self::assertFalse($resend->allowed('sales_email_invoice_template'));
        self::assertFalse($resend->allowed('customer_password_reset_password_template'));
        self::assertFalse($resend->allowed('newsletter_subscription_confirm_email_template'));

        $repo = $this->createMock(Repository::class);
        $repo->expects(self::never())->method('original');
        $deliveryAccess = $this->createMock(AuthorizationInterface::class);
        $deliveryAccess->method('isAllowed')->with('KramKit_EmailTemplates::delivery')->willReturn(true);
        $manager = new Manager($repo, $this->policy(), $resend, $deliveryAccess, $this->createStub(Experiments::class));
        $this->expectException(LocalizedException::class);
        $manager->run('delivery_resend', ['id' => 2, 'confirm' => 'true'], 4);
    }

    public function testPostmarkValidatesSecretAndProcessesOnlyReceiptMetadata(): void
    {
        $secret = str_repeat('a', 40);
        $ref = str_repeat('b', 64);
        $payload = json_encode([
            'RecordType' => 'Bounce', 'Metadata' => ['kramkit-delivery' => $ref],
            'Email' => 'person@example.com', 'Content' => 'Private message',
        ]);
        $policy = $this->policy([], $secret);
        $repo = $this->createMock(Repository::class);
        $repo->expects(self::once())->method('provider')->with($ref, 'person@example.com', 'bounced');
        $request = $this->createMock(Http::class);
        $request->method('isSecure')->willReturn(true);
        $request->method('getHeader')->with('X-KramKit-Postmark-Secret')->willReturn($secret);
        $request->method('getContent')->willReturn($payload);
        // Generated Magento result factories are unavailable in a source-only test.
        $results = $this->resultFactory();
        $controller = new Postmark($request, $results, $policy, $repo, new NullLogger());
        self::assertTrue($controller->validateForCsrf($request));
        self::assertInstanceOf(Raw::class, $controller->execute());
        $other = $this->createStub(Http::class);
        $other->method('isSecure')->willReturn(false);
        self::assertFalse($controller->validateForCsrf($other));
    }

    public function testSearchKeysKeepInternationalPartAndNormalizeDomain(): void
    {
        $policy = $this->policy();
        self::assertTrue(Policy::validEmail('Élodie@Exemple.fr'));
        self::assertSame($policy->recipientHash('Élodie@EXEMPLE.FR'), $policy->recipientHash('Élodie@exemple.fr'));
        self::assertNotSame($policy->recipientHash('Élodie@exemple.fr'), $policy->recipientHash('élodie@exemple.fr'));
        self::assertFalse(Policy::validEmail("one@example.com\r\nBcc: other@example.com"));
    }

    private function policy(array $flags = [], string $secret = ''): Policy
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnCallback(static fn(string $key): bool =>
            in_array(substr($key, strrpos($key, '/') + 1), $flags, true));
        $config->method('getValue')->willReturnCallback(static fn(string $key): string =>
            str_ends_with($key, 'postmark_secret') ? $secret : '30');
        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('hash')->willReturnCallback(static fn(string $value): string => hash('sha256', $value));
        $encryptor->method('decrypt')->willReturnArgument(0);
        return new Policy($config, $encryptor);
    }

    private function resultFactory(): RawFactory
    {
        if (!class_exists(RawFactory::class)) {
            require_once __DIR__ . '/DeliveryResultFactory.php';
        }
        $factory = $this->createStub(RawFactory::class);
        $factory->method('create')->willReturn(new Raw());
        return $factory;
    }
}
