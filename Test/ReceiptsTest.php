<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

foreach (['Policy', 'Repository', 'Providers', 'Sns', 'Receipts'] as $model) {
    require_once __DIR__ . '/../Model/Delivery/' . $model . '.php';
}

use KramKit\EmailTemplates\Model\Delivery\Policy;
use KramKit\EmailTemplates\Model\Delivery\Providers;
use KramKit\EmailTemplates\Model\Delivery\Receipts;
use KramKit\EmailTemplates\Model\Delivery\Repository;
use KramKit\EmailTemplates\Model\Delivery\Sns;
use KramKit\EmailTemplates\Model\Mail\Message;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Mail\Address;
use Magento\Framework\Mail\AddressFactory;
use Magento\Framework\Mail\EmailMessage;
use Magento\Framework\Mail\MimeMessage;
use Magento\Framework\Mail\MimeMessageInterfaceFactory;
use Magento\Framework\Mail\MimePart;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ReceiptsTest extends TestCase
{
    public function testSelectedSmtpHeadersUseOnlyTheCorrelationTokenAndKeepExistingMetadata(): void
    {
        $message = new EmailMessage(
            new MimeMessage([new MimePart('<p>Hello</p>', 'text/html')]),
            [new Address('recipient@example.com', null)],
            $this->createStub(MimeMessageInterfaceFactory::class),
            $this->createStub(AddressFactory::class),
            from: [new Address('sender@example.com', null)],
            logger: new NullLogger()
        );
        $mime = Message::fromMagento($message);
        self::assertNotNull($mime);
        $token = str_repeat('a', 64);
        $policy = $this->createStub(Policy::class);
        $policy->method('provider')->willReturn('sendgrid');
        $policy->method('setting')->willReturn('configured');
        $policy->method('token')->willReturn($token);

        $headers = new Providers($policy);
        [$provider, $reference, $values] = $headers->headers($mime, 1);
        self::assertSame('sendgrid', $provider);
        self::assertSame($token, $reference);
        self::assertSame(['unique_args' => [Providers::HEADER => $token]], json_decode($values['X-SMTPAPI'], true));
        $mime->addHeader('X-SMTPAPI', $values['X-SMTPAPI']);
        self::assertStringContainsString('X-SMTPAPI: ' . $values['X-SMTPAPI'], $message->toString());
        self::assertSame([null, null, []], $headers->headers($mime, 1));
    }

    public function testSendGridVerifiesTheRawBatchAndIgnoresUncorrelatedEvents(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $public = openssl_pkey_get_details($key)['key'];
        $timestamp = (string)time();
        $token = str_repeat('b', 64);
        $email = 'shopper@example.com';
        $body = json_encode([
            ['event' => 'delivered', 'email' => $email, Providers::HEADER => $token],
            ['event' => 'open', 'email' => $email, Providers::HEADER => $token],
            ['event' => 'bounce', 'email' => $email],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        self::assertTrue(openssl_sign($timestamp . $body, $signature, $key, OPENSSL_ALGO_SHA256));
        $headers = [
            'X-Twilio-Email-Event-Webhook-Timestamp' => $timestamp,
            'X-Twilio-Email-Event-Webhook-Signature' => base64_encode($signature),
        ];
        $request = $this->createStub(Http::class);
        $request->method('getHeader')->willReturnCallback(static fn(string $name) => $headers[$name] ?? false);
        $policy = $this->createStub(Policy::class);
        $policy->method('setting')->willReturn($public);
        $repository = $this->createMock(Repository::class);
        $repository->expects(self::once())->method('provider')->with($token, $email, 'delivered', 'sendgrid');
        $receipts = new Receipts($policy, $repository, $this->createStub(Sns::class));
        self::assertSame(403, $receipts->receive('sendgrid', $request, $body . ' '));
        self::assertSame(200, $receipts->receive('sendgrid', $request, $body));
    }

    public function testMailgunAuthenticatesAndClaimsOnlyPermanentCorrelatedEvents(): void
    {
        $key = str_repeat('c', 32);
        $timestamp = (string)time();
        $token = str_repeat('d', 50);
        $correlation = str_repeat('e', 64);
        $email = 'shopper@example.com';
        $payload = [
            'signature' => [
                'timestamp' => $timestamp, 'token' => $token,
                'signature' => hash_hmac('sha256', $timestamp . $token, $key),
            ],
            'event-data' => [
                'event' => 'failed', 'severity' => 'permanent', 'recipient' => $email,
                'user-variables' => [Providers::HEADER => $correlation],
            ],
        ];
        $policy = $this->createStub(Policy::class);
        $policy->method('providerSecret')->willReturn($key);
        $repository = $this->createMock(Repository::class);
        $repository->expects(self::once())->method('mailgunReceipt')->with($token, (int)$timestamp + 259200)
            ->willReturnCallback(static function (string $token, int $expires, callable $receive): void {
                $receive();
            });
        $repository->expects(self::once())->method('provider')->with($correlation, $email, 'bounced', 'mailgun');
        $receipts = new Receipts($policy, $repository, $this->createStub(Sns::class));
        $request = $this->createStub(Http::class);
        self::assertSame(200, $receipts->receive('mailgun', $request, json_encode($payload)));
        $payload['event-data']['severity'] = 'temporary';
        self::assertSame(200, $receipts->receive('mailgun', $request, json_encode($payload)));
        $payload['signature']['signature'] = str_repeat('0', 64);
        self::assertSame(403, $receipts->receive('mailgun', $request, json_encode($payload)));
    }

    public function testSnsVerifiesTheExactTopicAndCanonicalEnvelope(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $request = openssl_csr_new(['commonName' => 'fixture.example.com'], $key, ['digest_alg' => 'sha256']);
        $certificate = openssl_csr_sign($request, null, $key, 1, ['digest_alg' => 'sha256']);
        self::assertTrue(openssl_x509_export($certificate, $pem));
        $topic = 'arn:aws:sns:us-west-2:123456789012:Fixture';
        $signed = [
            'Message' => "Event\nData", 'MessageId' => 'fixture', 'Subject' => 'SES',
            'Timestamp' => gmdate('c'), 'TopicArn' => $topic, 'Type' => 'Notification',
        ];
        $body = '';
        foreach ($signed as $keyName => $value) {
            $body .= $keyName . "\n" . $value . "\n";
        }
        self::assertTrue(openssl_sign($body, $signature, $key, OPENSSL_ALGO_SHA256));
        $url = 'https://sns.us-west-2.amazonaws.com/SimpleNotificationService-' . str_repeat('a', 32) . '.pem';
        $event = $signed + ['SignatureVersion' => '2', 'Signature' => base64_encode($signature), 'SigningCertURL' => $url];
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::exactly(2))->method('load')->with('kramkit_email_sns_' . hash('sha256', $url))->willReturn($pem);
        $validator = new Sns($cache);
        self::assertTrue($validator->verify($event, $topic));
        $event['Message'] .= ' changed';
        self::assertFalse($validator->verify($event, $topic));
        $event['SigningCertURL'] = str_replace('sns.us-west-2.amazonaws.com', 'another.example.com', $url);
        self::assertFalse($validator->verify($event, $topic));
        self::assertFalse($validator->verify($event, $topic . '-different'));
    }
}
