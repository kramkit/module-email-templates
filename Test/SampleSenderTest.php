<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

require_once __DIR__ . '/../Model/SampleSender.php';

use KramKit\EmailTemplates\Model\SampleSender;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;

final class SampleSenderTest extends TestCase
{
    public function testRejectsMultipleRecipientsBeforeAccessingTransport(): void
    {
        $sender = (new \ReflectionClass(SampleSender::class))->newInstanceWithoutConstructor();
        $this->expectException(LocalizedException::class);
        $sender->send("first@example.com,second@example.com", 1, ['subject' => 'Preview', 'html' => '<p>Hello</p>']);
    }

    public function testDisabledStoreStopsBeforeTransportCreation(): void
    {
        $sender = (new \ReflectionClass(SampleSender::class))->newInstanceWithoutConstructor();
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::once())->method('isSetFlag')
            ->with('system/smtp/disable', ScopeInterface::SCOPE_STORE, 2)->willReturn(true);
        (new \ReflectionProperty(SampleSender::class, 'config'))->setValue($sender, $config);
        $this->expectException(LocalizedException::class);
        $sender->send('test@example.com', 2, ['subject' => 'Preview', 'html' => '<p>Hello</p>']);
    }
}
