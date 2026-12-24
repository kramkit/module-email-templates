<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

require_once __DIR__ . '/../Model/Mail/PlainText.php';
require_once __DIR__ . '/../Model/Mail/MimeComposer.php';

use KramKit\EmailTemplates\Model\Mail\Message;
use KramKit\EmailTemplates\Model\Mail\MimeComposer;
use KramKit\EmailTemplates\Model\Mail\PlainText;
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

final class MailTest extends TestCase
{
    public function testPlainTextKeepsResetLinkAndRemovesHeadAndScripts(): void
    {
        $text = (new PlainText())->convert('<html><head><title>Hidden</title><style>x{}</style></head><body><!-- secret --><p>Hello &amp; welcome</p><script>hidden()</script><a href="https://example.test/reset?token=abc&amp;x=1">Reset password</a><ul><li>One</li><li>Two</li></ul><table><tr><td>A</td><td>B</td></tr></table></body></html>');
        self::assertStringContainsString('Hello & welcome', $text);
        self::assertStringContainsString('Reset password <https://example.test/reset?token=abc&x=1>', $text);
        self::assertStringContainsString("- One\n- Two", $text);
        self::assertStringContainsString('A B', $text);
        self::assertStringNotContainsString('hidden', strtolower($text));
        self::assertStringNotContainsString('secret', $text);
    }

    public function testMagentoHtmlPartIsPreservedInMultipartMessage(): void
    {
        $html = '<p>Welcome &amp; enjoy</p>';
        $native = new EmailMessage(
            new MimeMessage([new MimePart($html, 'text/html')]),
            [new Address('recipient@example.com', null)],
            $this->createStub(MimeMessageInterfaceFactory::class),
            $this->createStub(AddressFactory::class),
            logger: new NullLogger()
        );
        $message = Message::fromMagento($native);
        self::assertNotNull($message);
        $original = $message->body();
        self::assertInstanceOf(TextPart::class, $original);
        $composer = new MimeComposer(new PlainText());
        $message->replaceBody($composer->compose($original, true, [new DataPart('%PDF-1.4', 'guide.pdf', 'application/pdf')]));
        $mixed = $message->body();
        self::assertInstanceOf(MixedPart::class, $mixed);
        $parts = $mixed->getParts();
        self::assertInstanceOf(AlternativePart::class, $parts[0]);
        self::assertSame($original, $parts[0]->getParts()[1]);
        self::assertSame($html, $original->getBody());
        self::assertStringContainsString('guide.pdf', $parts[1]->toString());
        self::assertSame($original, $composer->compose($original, false, []));
    }
}
