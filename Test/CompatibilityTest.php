<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\Mail\Message;
use KramKit\EmailTemplates\Model\Mail\MimeComposer;
use KramKit\EmailTemplates\Model\Mail\PlainText;
use Laminas\Mail\Message as LaminasMessage;
use Magento\Framework\Mail\Address;
use Magento\Framework\Mail\AddressFactory;
use Magento\Framework\Mail\EmailMessage;
use Magento\Framework\Mail\MimeMessage;
use Magento\Framework\Mail\MimeMessageInterfaceFactory;
use Magento\Framework\Mail\MimePart;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\AlternativePart;
use Symfony\Component\Mime\Part\Multipart\MixedPart;
use Symfony\Component\Mime\Part\TextPart;

final class CompatibilityTest extends TestCase
{
    public function testNativeMessageSerializesAndRestoresMultipartBodyAndHeader(): void
    {
        $native = new EmailMessage(
            new MimeMessage([new MimePart('<p>Café München</p>', 'text/html')]),
            [new Address('recipient@example.com', null)],
            $this->createStub(MimeMessageInterfaceFactory::class),
            $this->createStub(AddressFactory::class),
            from: [new Address('sender@example.com', 'Example Store')],
            subject: 'Order preview',
            logger: new NullLogger()
        );
        $message = Message::fromMagento($native);
        self::assertNotNull($message);
        $original = $message->body();
        self::assertInstanceOf(TextPart::class, $original);
        self::assertSame('<p>Café München</p>', $original->getBody());

        $composer = new MimeComposer(new PlainText());
        $restore = $message->replaceBody($composer->compose($original, true, [
            new DataPart('PDF content', 'Reçu.pdf', 'application/pdf'),
        ]));
        $message->addHeader('X-Example-Delivery', 'temporary-reference');
        $body = $message->body();
        self::assertInstanceOf(MixedPart::class, $body);
        self::assertInstanceOf(AlternativePart::class, $body->getParts()[0]);
        $raw = $native->toString();
        [$headers, $parts] = explode("\r\n\r\n", $raw, 2);
        self::assertStringContainsString('multipart/mixed', $headers);
        self::assertStringContainsString('X-Example-Delivery: temporary-reference', $headers);
        self::assertStringNotContainsString('Content-Transfer-Encoding: quoted-printable', $headers);
        self::assertStringContainsString('multipart/alternative', $parts);
        self::assertStringContainsString('text/plain', $parts);
        self::assertStringContainsString('text/html', $parts);
        self::assertStringContainsString('application/pdf', $parts);
        self::assertStringContainsString(base64_encode('PDF content'), $parts);

        if (!method_exists($native, 'getSymfonyMessage')) {
            $wire = LaminasMessage::fromString($native->getRawMessage());
            self::assertSame('multipart/mixed', $wire->getHeaders()->get('Content-Type')->getType());
            self::assertSame('temporary-reference', $wire->getHeaders()->get('X-Example-Delivery')->getFieldValue());
            self::assertStringContainsString(base64_encode('PDF content'), $wire->getBodyText());
        }

        $restore();
        $message->removeHeader('X-Example-Delivery');
        $restored = $native->toString();
        self::assertStringNotContainsString('X-Example-Delivery', $restored);
        self::assertStringNotContainsString('multipart/mixed', $restored);
        self::assertSame('<p>Café München</p>', $message->body()->getBody());
    }
}
