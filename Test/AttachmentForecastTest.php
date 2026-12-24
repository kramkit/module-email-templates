<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\Mail\AttachmentForecast;
use KramKit\EmailTemplates\Model\Mail\AttachmentFormats;
use KramKit\EmailTemplates\Model\Mail\AttachmentRules;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;

final class AttachmentForecastTest extends TestCase
{
    public function testStorePolicyAndConditions(): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::exactly(3))->method('isSetFlag')->with(AttachmentFormats::CONFIG_ENABLED)->willReturn(true);
        $config->expects(self::exactly(3))->method('getValue')
            ->with(AttachmentFormats::CONFIG_FORMATS, ScopeInterface::SCOPE_STORE, 3)->willReturn('txt,pdf');
        $rule = ['type' => 'static', 'enabled' => true, 'skus' => ['T-01'], 'min_total' => '50.25', 'filename' => 'file.txt'];
        $doc = ['store_id' => 3, 'mail' => ['attachments' => [
            $rule, ['enabled' => false] + $rule, ['filename' => 'file.png'] + $rule,
            ['type' => 'sales', 'filename' => 'bill-{increment_id}-{order_increment_id}.pdf'] + $rule,
        ]]];
        $forecast = new AttachmentForecast($config);
        $results = $forecast->evaluate($doc, 'a, T-01', '50.25');
        self::assertSame([true, false, false, true], array_column($results, 'match'));
        self::assertSame('bill-DOC-104-ORD-123.pdf', $results[3]['filename']);
        self::assertSame('No matching SKU.', $forecast->evaluate($doc, 't-01', '100')[0]['reason']);
        self::assertSame('Below the minimum order total.', $forecast->evaluate($doc, 'T-01', '50.2499')[0]['reason']);
        self::assertSame('', AttachmentRules::mismatch($rule, 50.25, ['T-01']));
        $this->expectException(LocalizedException::class);
        $forecast->evaluate($doc, 'T-01', '-0.5');
    }
}
