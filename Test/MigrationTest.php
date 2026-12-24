<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Console\ImportTemplatesCommand;
use KramKit\EmailTemplates\Model\Compiler;
use KramKit\EmailTemplates\Model\Composition;
use KramKit\EmailTemplates\Model\Design\Validator;
use KramKit\EmailTemplates\Model\Library;
use KramKit\EmailTemplates\Model\Library\Catalog;
use KramKit\EmailTemplates\Model\Mail\PlainText;
use KramKit\EmailTemplates\Model\Migration\Converter;
use KramKit\EmailTemplates\Model\Migration\Importer;
use KramKit\EmailTemplates\Model\Migration\LegacyAttachments;
use KramKit\EmailTemplates\Model\Migration\LegacyTemplates;
use KramKit\EmailTemplates\Model\Migration\MigrationMedia;
use KramKit\EmailTemplates\Model\Migration\OriginalPreview;
use KramKit\EmailTemplates\Model\Migration\VendorArchive;
use KramKit\EmailTemplates\Model\Workspace;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class MigrationTest extends TestCase
{
    private const ORDER = 'sales_email_order_template';

    public function testOnlyAnUnmodifiedStoreTemplateUsesOneNativeBlock(): void
    {
        $native = ['body' => '<p>Thank you.</p>', 'subject' => 'Order placed', 'styles' => 'p { color: #333; }'];
        $row = ['template_code' => 'Receipt', 'template_subject' => $native['subject'],
            'template_text' => '{{template config_path="design/email/header_template"}}'
                . $native['body'] . '{{template config_path="design/email/footer_template"}}',
            'template_styles' => $native['styles']];
        $convert = static fn(array $record) => (new Converter())->convert(
            $record, Catalog::EVENTS[self::ORDER], self::ORDER, 1, native: $native
        );
        $exact = $convert($row);
        self::assertSame([], $exact['warnings']);
        self::assertSame([['type' => 'native']], $exact['document']['design']['blocks']);
        self::assertSame('', $exact['document']['design']['subject']);
        foreach (['template_subject' => 'Custom subject', 'template_styles' => '',
            'template_text' => '<p>Custom paragraph</p>'] as $field => $value) {
            $editing = $convert([$field => $value] + $row)['document']['design'];
            self::assertNotSame([['type' => 'native']], $editing['blocks']);
            self::assertSame($field === 'template_subject' ? $value : $native['subject'], $editing['subject']);
        }
    }

    public function testConvertsSalesCopyAndKeepsMagentoDetailsInAnEditableDraft(): void
    {
        $row = [
            'template_id' => 741,
            'template_code' => 'Atelier receipt',
            'template_subject' => '{{trans "Commande %number" number=$order.getIncrementId()}}',
            'template_styles' => 'h1 {color:#135; font-size:26px} @media only screen {h1{color:#FFF}}',
            'template_text' => <<<'HTML'
<!doctype html>
<html lang="fr"><body style="font-family:Georgia;background:#eef">
<table bgcolor="#fff" width="640"><tr><td>
<p class="preheader" style="display:none">Votre commande {{var order.getIncrementId()}}</p>
<h1>Reçu pour {{var order.getCustomerName()|escape}}</h1>
<p>Bonjour <strong>à tous</strong> !</p>
<p style="color:rgb(17,34,51);text-align:center;padding:8px 0">{{mtvar code="closing_note"}}</p>
<a style="color:#fff;background-color:#234567" href="{{store url="customer/account"}}">Mon compte</a>
{{layout handle="mt_email_order_items" order_id=$order_id}}
<img src="{{media url="wysiwyg/atelier/cord.png"}}" width="280" alt="Cordage">
</td></tr></table></body></html>
HTML,
        ];
        $event = Catalog::EVENTS[self::ORDER];
        $result = (new Converter())->convert(
            $row,
            $event,
            self::ORDER,
            1,
            ['closing_note' => 'À bientôt, ありがとう']
        );
        $design = $result['document']['design'];
        self::assertSame('Commande [[order.increment_id]]', $design['subject']);
        self::assertSame('Votre commande [[order.increment_id]]', $design['preheader']);
        self::assertSame('Georgia', $design['theme']['font']);
        self::assertSame(640, $design['theme']['width']);
        self::assertSame('#EEEEFF', $design['theme']['background']);
        self::assertSame(['heading', 'text', 'text', 'button', 'native', 'image'], array_column($design['blocks'], 'type'));
        self::assertSame('Reçu pour [[order_data.customer_name]]', $design['blocks'][0]['text']);
        self::assertSame('#113355', $design['blocks'][0]['color']);
        self::assertSame('Bonjour à tous !', $design['blocks'][1]['text']);
        self::assertSame('À bientôt, ありがとう', $design['blocks'][2]['text']);
        self::assertSame('#112233', $design['blocks'][2]['color']);
        self::assertSame('@account', $design['blocks'][3]['url']);
        self::assertSame('#234567', $design['blocks'][3]['background']);
        self::assertSame('@media/wysiwyg/atelier/cord.png', $design['blocks'][5]['src']);
        self::assertSame(280, $design['blocks'][5]['size']);

        $compiler = new Compiler(new Validator(), new PlainText());
        $native = ['body' => '<table class="email-items"><tr><td>Verified native row</td></tr></table>'];
        $compiled = $compiler->render($design, $event['tokens'], $native);
        self::assertStringContainsString('Verified native row', $compiled['html']);
        self::assertStringNotContainsString('mt_email_order_items', $compiled['html']);
        self::assertNotEmpty($result['warnings']);
    }

    public function testDropsUnsupportedCodeExpressionsAndConditionalCopy(): void
    {
        $event = Catalog::EVENTS[self::ORDER];
        $result = (new Converter())->convert([
            'template_id' => 742,
            'template_code' => 'Untrusted example',
            'template_subject' => 'Receipt {{if order.getCanShip()}}hidden subject{{else}}alternate subject{{/if}} {{var arbitrary.method()}}',
            'template_text' => <<<'HTML'
<script>alert("unsafe-code")</script>
{{if order.getCanShip()}}<p>Hidden copy</p>{{depend nested}}hidden twice{{/depend}}{{/if}}
<p>Visible {{block class="Custom\Danger"}} and &lcub;&lcub;var text&rcub;&rcub;</p>
<a href="javascript:alert(1)" onclick="alert(2)">Run</a>
<img src="data:image/svg+xml,bad" alt="bad">
<img src="{{media url="wysiwyg/../../../secret.png"}}" alt="private">
<a href="https://example.com/%257btest%257d">Encoded URL</a>
HTML,
        ], $event, self::ORDER, 1);

        $design = $result['document']['design'];
        $compiler = new Compiler(new Validator(), new PlainText());
        $normalized = $compiler->validate($design, $event['tokens']);
        $copy = implode(' ', array_column($normalized['blocks'], 'text'));
        self::assertSame('Receipt', $design['subject']);
        self::assertSame(['text', 'text', 'text', 'native'], array_column($normalized['blocks'], 'type'));
        self::assertStringContainsString('Visible', $copy);
        self::assertStringContainsString('Encoded URL', $copy);
        self::assertStringNotContainsString('Hidden', $copy);
        self::assertStringNotContainsString('unsafe-code', $copy);
        self::assertStringNotContainsString('var text', $copy);
        self::assertGreaterThanOrEqual(5, count($result['warnings']));
    }

    public function testSummaryUsesEffectiveStoreConfigurationBeforeOriginalCode(): void
    {
        $events = Catalog::EVENTS;
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(static fn (string $path, string $scope, int $store): ?string =>
            $store === 2 && $path === $events[self::ORDER]['path'] ? '728' : null);
        $legacy = new LegacyTemplates($this->createStub(ResourceConnection::class), $config);
        $row = [
            'template_id' => 728, 'template_code' => 'Atelier', 'orig_template_code' => 'sales_email/invoice/template',
            'mt_store_id' => 2,
        ];

        $inferred = $legacy->summary($row, 2, $events);
        self::assertSame(self::ORDER, $inferred['source']);
        self::assertSame([self::ORDER, 'sales_email_invoice_template'], $inferred['sources']);
        self::assertCount(1, $inferred['warnings']);

        $unassigned = $legacy->summary($row, 4, $events);
        self::assertSame('sales_email_invoice_template', $unassigned['source']);
        self::assertSame(4, $unassigned['store_id']);
        self::assertCount(1, $unassigned['warnings']);
    }

    public function testVariableScopesUseTheStoreValueAndRejectConflictingOrDynamicOverrides(): void
    {
        $legacy = new LegacyTemplates($this->createStub(ResourceConnection::class), $this->createStub(ScopeConfigInterface::class));
        $result = $legacy->variableValues([
            ['code' => 'greeting', 'value' => 'Bonjour', 'store_id' => 2],
            ['code' => 'greeting', 'value' => 'Hello'],
            ['code' => 'greeting', 'value' => 'Guten Tag', 'store_id' => 4],
            ['code' => 'phone', 'value' => 'Global phone'],
            ['code' => 'phone', 'value' => 'One phone', 'store_id' => 2],
            ['code' => 'phone', 'value' => 'Another phone', 'store_id' => 2],
            ['code' => 'phone', 'value' => 'Another phone', 'store_id' => 2],
            ['code' => 'instructions', 'value' => 'Global instructions'],
            ['code' => 'instructions', 'provider' => 'external-provider', 'store_id' => 2],
        ], 2);
        self::assertSame(['greeting' => 'Bonjour'], $result['values']);
        self::assertCount(3, $result['warnings']);
        self::assertStringContainsString('conflict in the same store view', implode(' ', $result['warnings']));
    }

    public function testPreviewValidatesDocumentWithoutSavingDraftOrAttachment(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $workspace = $this->createMock(Workspace::class);
        $workspace->expects(self::never())->method('change');
        $legacy = $this->createMock(LegacyTemplates::class);
        $legacy->expects(self::once())->method('get')->with(733, false)->willReturn([
            'template_id' => 733,
            'template_code' => 'Parcel correspondence',
            'template_text' => '<p>Thanks for your purchase.</p>',
        ]);
        $legacy->method('summary')->willReturn(['source' => self::ORDER, 'warnings' => []]);
        $legacy->method('variables')->willReturn(['values' => [], 'warnings' => []]);
        $assets = $this->createMock(LegacyAttachments::class);
        $assets->expects(self::never())->method('persist');
        $assets->method('identify')->willReturn(['items' => [
            ['rule' => ['filename' => 'care.txt', 'enabled' => true], 'bytes' => 'Synthetic fixture'],
        ], 'warnings' => []]);
        $library = $this->createStub(Library::class);
        $library->method('all')->willReturn(Catalog::EVENTS);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([2 => $this->createStub(Store::class)]);
        $composition = $this->createMock(Composition::class);
        $composition->expects(self::once())->method('normalize')->with(self::isArray(), false)
            ->willReturnArgument(0);

        $media = $this->createStub(MigrationMedia::class);
        $media->method('prepare')->willReturnCallback(static fn (array $blocks): array =>
            ['blocks' => $blocks, 'images' => [], 'warnings' => []]);
        $importer = new Importer($resource, $legacy, $assets, $library, $stores, new Converter(), $composition, $workspace,
            new VendorArchive(), $media, new OriginalPreview());
        $preview = $importer->preview(733, 2);
        self::assertSame(2, $preview['document']['store_id']);
        self::assertSame([], $preview['document']['mail']['attachments']);
        self::assertSame([['filename' => 'care.txt', 'enabled' => true]], $preview['attachments']);
        self::assertNotEmpty($preview['warnings']);
        self::assertStringNotContainsString('Synthetic fixture', json_encode($preview, JSON_THROW_ON_ERROR));
    }

    private function command(Importer $importer, StoreManagerInterface $stores): ImportTemplatesCommand
    {
        $state = $this->createStub(\Magento\Framework\App\State::class);
        $state->method('emulateAreaCode')->willReturnCallback(static function ($area, $run) {
            self::assertSame('frontend', $area);
            return $run();
        });
        return new ImportTemplatesCommand($importer, $stores, $state);
    }

    public function testCommandDefaultsToReadOnlyForAnExplicitDestination(): void
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(3);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::once())->method('getStore')->with('outlet')->willReturn($store);
        $importer = $this->createMock(Importer::class);
        $importer->expects(self::never())->method('scan');
        $importer->expects(self::never())->method('import');
        $importer->expects(self::once())->method('plan')->with(733, 3, self::ORDER, true)->willReturn([
            'id' => 28, 'status' => 'protected', 'source' => self::ORDER, 'warnings' => [], 'images' => 2, 'attachments' => 0,
        ]);

        $tester = new CommandTester($this->command($importer, $stores));
        $tester->execute([
            '--store' => 'outlet', '--template-id' => ['733'], '--source' => self::ORDER, '--refresh' => true,
        ]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Dry run', $tester->getDisplay());
        self::assertStringContainsString('protected  draft 28', $tester->getDisplay());
        self::assertStringContainsString('images 2  attachments 0', $tester->getDisplay());
    }

    public static function renderOutcomes(): array
    {
        return ['rendered' => [false], 'rendering failed' => [true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('renderOutcomes')]
    public function testVerificationRendersWithSyntheticDataAndExposesOnlyAuditMetadata(bool $renderFails): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $workspace = $this->createMock(Workspace::class);
        $workspace->expects(self::never())->method('change');
        $legacy = $this->createStub(LegacyTemplates::class);
        $legacy->method('get')->willReturn([
            'template_id' => 733, 'template_code' => 'Private source title',
            'template_subject' => 'Receipt',
            'template_text' => '<p>Private source body {{var unknown_field}}</p>',
        ]);
        $legacy->method('summary')->willReturn(['source' => self::ORDER, 'warnings' => []]);
        $legacy->method('variables')->willReturn(['values' => [], 'warnings' => []]);
        $assets = $this->createMock(LegacyAttachments::class);
        $assets->expects(self::never())->method('persist');
        $assets->method('identify')->willReturn(['items' => [], 'warnings' => ['Attachment needs review.']]);
        $media = $this->createMock(MigrationMedia::class);
        $media->expects(self::never())->method('persist');
        $media->method('prepare')->willReturnCallback(static fn (array $blocks): array =>
            ['blocks' => $blocks, 'images' => [], 'warnings' => ['Image needs review.']]);
        $library = $this->createStub(Library::class);
        $library->method('all')->willReturn(Catalog::EVENTS);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([2 => $this->createStub(Store::class)]);
        $composition = $this->createMock(Composition::class);
        $composition->method('normalize')->willReturnArgument(0);
        $composition->expects(self::once())->method('preview')->with(self::callback(static fn (array $doc): bool =>
            $doc['mail']['attachments'] === []), 0)->willReturnCallback(static function () use ($renderFails): array {
                if ($renderFails) {
                    throw new \RuntimeException('Private source body in rendering failure');
                }
                return ['html' => '<p>Private rendered body [[unresolved]]</p>', 'subject' => 'Receipt',
                    'warnings' => ['Rendered output needs review.']];
            });
        $importer = new Importer($resource, $legacy, $assets, $library, $stores, new Converter(), $composition,
            $workspace, new VendorArchive(), $media, new OriginalPreview());
        $result = $importer->verify(733, 2);
        self::assertSame('review-required', $result['status']);
        $report = json_encode($result, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('unknown_field', $report);
        self::assertStringContainsString('Attachment needs review', $report);
        self::assertStringContainsString('Image needs review', $report);
        self::assertStringContainsString($renderFails ? 'could not be rendered' : 'unresolved placeholders', $report);
        self::assertStringNotContainsString('Private', $report);
    }

    public function testVerificationAuditsEverySelectedRecordAndFailsForReviewWarnings(): void
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(3);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $importer = $this->createMock(Importer::class);
        $importer->expects(self::never())->method('import');
        $importer->expects(self::never())->method('plan');
        $seen = [];
        $importer->expects(self::exactly(2))->method('verify')->willReturnCallback(
            static function (int $id, int $storeId, string $source) use (&$seen): array {
                $seen[] = $id;
                self::assertSame(3, $storeId);
                return ['id' => 0, 'source' => $source, 'attachments' => 0, 'images' => 0,
                    'status' => $id === 733 ? 'review-required' : 'verified',
                    'warnings' => $id === 733 ? ['Unsupported placeholder needs review.'] : []];
            }
        );
        $tester = new CommandTester($this->command($importer, $stores));
        self::assertSame(1, $tester->execute([
            '--store' => 'outlet', '--template-id' => ['733', '734'], '--source' => self::ORDER, '--verify' => true,
        ]));
        self::assertSame([733, 734], $seen);
        self::assertStringContainsString('synthetic event data', $tester->getDisplay());
        self::assertStringContainsString('Reviewed 2 template(s). 1 failed or need review.', $tester->getDisplay());
    }

    public function testVerificationRejectsApplyBeforeResolvingStoreOrSource(): void
    {
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::never())->method('getStore');
        $importer = $this->createMock(Importer::class);
        $importer->expects(self::never())->method('import');
        $tester = new CommandTester($this->command($importer, $stores));
        self::assertSame(2, $tester->execute(['--store' => 'default', '--verify' => true, '--apply' => true]));
    }

    public function testVerificationFailsWhenScanFindsNoSourceTemplates(): void
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(3);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $importer = $this->createStub(Importer::class);
        $importer->method('scan')->willReturn([]);
        $tester = new CommandTester($this->command($importer, $stores));
        self::assertSame(1, $tester->execute(['--store' => 'outlet', '--verify' => true]));
    }


    public function testArchiveVerificationContinuesAfterPrivateFailureWithoutApplying(): void
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(3);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $importer = $this->createMock(Importer::class);
        $importer->expects(self::never())->method('archiveImport');
        $importer->expects(self::never())->method('archivePlan');
        $first = str_repeat('a', 64);
        $second = str_repeat('b', 64);
        $importer->method('archiveScan')->willReturn([
            'digest' => 'digest', 'warnings' => [],
            'items' => [['key' => $first, 'name' => 'First'], ['key' => $second, 'name' => 'Second']],
        ]);
        $seen = [];
        $importer->expects(self::exactly(2))->method('archiveVerify')->willReturnCallback(
            static function (string $path, string $digest, string $key) use ($first, &$seen): array {
                $seen[] = $key;
                if ($key === $first) {
                    throw new \RuntimeException('Private source body in renderer exception');
                }
                return ['id' => 0, 'source' => self::ORDER, 'status' => 'verified',
                    'attachments' => 0, 'images' => 0, 'warnings' => []];
            }
        );
        $tester = new CommandTester($this->command($importer, $stores));
        self::assertSame(1, $tester->execute([
            '--store' => 'outlet', '--archive' => '/private/templates.zip', '--origin' => 'shop', '--verify' => true,
        ]));
        self::assertSame([$first, $second], $seen);
        self::assertStringNotContainsString('Private source body', $tester->getDisplay());
        self::assertStringContainsString('Reviewed 2 template(s). 1 failed or need review.', $tester->getDisplay());
    }

}
