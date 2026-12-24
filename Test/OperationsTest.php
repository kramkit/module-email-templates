<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\LayoutFragment;
use KramKit\EmailTemplates\Model\Mail\SamplePdf;
use KramKit\EmailTemplates\Model\Studio\Assistant;
use KramKit\EmailTemplates\Model\Studio\Collaboration;
use KramKit\EmailTemplates\Model\Studio\DomainCheck;
use KramKit\EmailTemplates\Model\Studio\FileMatrix;
use KramKit\EmailTemplates\Model\Studio\LanguageService;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class OperationsTest extends TestCase
{
    public function testSyntheticDocumentsHaveConsistentPageAndCrossReference(): void
    {
        foreach (['invoice','creditmemo','shipment'] as $name) {
            $part = SamplePdf::part($name);
            self::assertSame('sample-' . $name . '.pdf', $part->getFilename());
            $body = $part->getBody();
            self::assertStringStartsWith('%PDF-1.4', $body);
            self::assertStringContainsString('SAMPLE', $body);
            self::assertStringContainsString('100000123', $body);
            preg_match('/startxref\n(\d+)\n/', $body, $offset);
            self::assertSame('xref', substr($body, (int)$offset[1], 4));
            if ($name === 'invoice') {
                self::assertStringContainsString('2 x Canvas tote', $body);
                self::assertStringContainsString('28.80', $body);
            }
        }
        $this->expectException(LocalizedException::class);
        SamplePdf::part('private');
    }

    public function testAttachmentMatrixNeverLosesUnrelatedRulesInMerge(): void
    {
        $keep = ['type'=>'static','file'=>'a','filename'=>'guide.pdf'];
        $a = ['type'=>'static','asset_id'=>5,'file'=>'b','filename'=>'policy.pdf','enabled'=>true];
        $b = array_replace($a, ['file'=>'c','enabled'=>false]);
        $old = [$keep,$a];
        self::assertSame($old, FileMatrix::merge($old, [$b], 'add'));
        self::assertSame([$keep,$b], FileMatrix::merge($old, [$b], 'merge'));
        self::assertSame([$b], FileMatrix::merge($old, [$b], 'replace'));
        self::assertSame([$keep], FileMatrix::merge($old, [$b], 'remove'));
        $this->expectException(LocalizedException::class);
        FileMatrix::merge([$a,$a], [$b], 'merge');
    }

    public function testThreeWayMergeRefusesConflictingEdits(): void
    {
        $base = ['name'=>'Example', 'mail'=>[], 'design'=>[
            'subject'=>'News', 'blocks'=>[['type'=>'text','text'=>'A'],['type'=>'text','text'=>'B']]]];
        $mine = $other = $base;
        $mine['design']['blocks'][0]['text']='Hello';
        $other['design']['blocks'][1]['text']='World';
        $combined = Collaboration::combine($base,$mine,$other);
        self::assertSame(['Hello','World'], array_column($combined['design']['blocks'],'text'));
        $other['design']['blocks'][0]['text']='Hi';
        $this->expectException(LocalizedException::class);
        Collaboration::combine($base,$mine,$other);
    }

    public function testTranslationPreservesRepeatedTokensAndWhitespace(): void
    {
        $service = $this->createMock(LanguageService::class);
        $service->expects(self::once())->method('generate')->with(self::callback(static function ($prompt) {
            return str_contains($prompt, '__KK1__') && !str_contains($prompt, 'customer.name');
        }))->willReturn(['s0'=>'Bonjour __KK0__ et __KK1__']);
        self::assertSame([' Bonjour [[customer.name]] et [[customer.name]] '],
            (new Assistant($service))->translate([' Hi [[customer.name]] and [[customer.name]] '],'fr_FR'));
    }

    public function testTranslationRefusesLostTokens(): void
    {
        $service = $this->createStub(LanguageService::class);
        $service->method('generate')->willReturn(['s0'=>'Bonjour']);
        $this->expectException(LocalizedException::class);
        (new Assistant($service))->translate(['Hello [[customer.name]]'],'fr_FR');
    }

    public function testWritingRejectsExecutableMarkup(): void
    {
        $service = $this->createStub(LanguageService::class);
        $service->method('generate')->willReturn(['subject'=>'<a>New</a>']);
        $this->expectException(LocalizedException::class);
        (new Assistant($service))->suggest('A receipt','en_US');
    }

    public function testWritingProposalRequiresBoundedPlainCopyAndValidColors(): void
    {
        $service = $this->createStub(LanguageService::class);
        $response = ['subject'=>'A note', 'preheader'=>'News','heading'=>'Greetings',
            'paragraph'=>'Thank you', 'accent'=>'#115566','surface'=>'#ffffff','ink'=>'#223344','alignment'=>'left'];
        $service->method('generate')->willReturn($response);
        self::assertSame($response, (new Assistant($service))->suggest('A receipt','en_US'));
    }

    public function testDnsUsesExactRecordFormatsAndExplainsLimits(): void
    {
        self::assertStringContainsString('Multiple records', DomainCheck::analyze('SPF', ['v=spf1 -all','V=SPF1 +all']));
        self::assertStringContainsString('permissive', DomainCheck::analyze('SPF', ['v=spf1 all']));
        self::assertStringContainsString('includes an all', DomainCheck::analyze('SPF', ['v=spf1 -all']));
        self::assertStringContainsString('revoked', DomainCheck::analyze('DKIM', ['v=DKIM1; p=']));
        self::assertStringContainsString('key record found', DomainCheck::analyze('DKIM', ['v=DKIM1; k=rsa; p=AABBCC']));
        self::assertStringContainsString('reject', DomainCheck::analyze('DMARC', ['v=DMARC1; p=reject;']));
        self::assertStringContainsString('No matching', DomainCheck::analyze('DMARC', ['v=DMARC10; p=reject;']));
    }

    public function testNestedFooterKeepsRuntimeMarkerAndSurroundingTheme(): void
    {
        $frame = '</td></tr><tr><td class="footer"><table><tr><td>One</td><td>Two</td></tr></table></td></tr></table>';
        $content = '<!--kk-dynamic:design_email_footer_template--><table class="kk-email"><tr><td>New</td></tr></table>';
        self::assertSame('</td></tr><tr><td class="footer">' . $content . '</td></tr></table>',
            LayoutFragment::insert('footer', $frame, '<body>' . $content . '</body>'));
    }

    public function testRejectsUnfamiliarSharedWrapper(): void
    {
        $this->expectException(LocalizedException::class);
        LayoutFragment::insert('header', '<table><tr><td class="other">Header</td>', '<body><table class="kk-email"></table></body>');
    }
}
