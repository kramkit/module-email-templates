<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Console\ImportTemplatesCommand;
use KramKit\EmailTemplates\Model\AssetStorage;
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
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use ZipArchive;

final class MigrationArchiveTest extends TestCase
{
    private const ORDER = 'sales_email_order_template';

    public function testReadsExportedDbFieldsVariablesAndMediaWithoutSourceExtension(): void
    {
        $template = [
            'template_id' => 80,
            'template_code' => 'Workshop receipt',
            'store_code' => 'outlet',
            'orig_template_code' => 'aw_eta_' . self::ORDER,
            'template_subject' => 'Order {{var order.increment_id}}',
            'template_text' => '<table width="620"><tr><td><h1>Your order</h1>'
                . '<p>Keep this <strong>receipt</strong>. {{aw_eta_var code="care_note"}}</p>'
                . '<img src="/media/aw_eta/images/receipt.png" alt="Workshop mark"></td></tr></table>',
        ];
        $columns = [
            'templates.json' => json_encode(['templates' => [$template]], JSON_THROW_ON_ERROR),
            'variables.json' => json_encode(['variables' => [
                ['template_id' => 80, 'code' => 'care_note', 'value' => 'À conserver.'],
                ['template_id' => 99, 'code' => 'care_note', 'value' => 'Unrelated'],
            ]], JSON_THROW_ON_ERROR),
            'attachments.json' => json_encode(['attachments' => [
                ['template_ids' => [80], 'file' => 'aw_eta/attachments/guide.txt', 'filename' => 'Care guide.txt', 'enabled' => false],
                ['template_id' => 80, 'file' => 'aw_eta/attachments/missing.txt', 'filename' => 'Missing.txt'],
            ]], JSON_THROW_ON_ERROR),
            'pub/media/aw_eta/images/receipt.png' => $this->tinyRaster(),
            'pub/media/aw_eta/attachments/guide.txt' => 'Synthetic printed instructions.',
            'unreadable.txt.bak' => 'Ignored bytes.',
        ];
        $file = $this->archive($columns);
        try {
            $reader = new VendorArchive();
            $archive = $reader->read($file, 'workshop');
            $record = reset($archive['templates']);
            self::assertCount(1, $archive['templates']);
            self::assertCount(1, $record['variables']);
            self::assertCount(2, $record['attachments']);
            self::assertStringContainsString('unreadable.txt.bak', $archive['warnings'][0]);

            $resource = $this->createStub(ResourceConnection::class);
            $config = $this->createStub(ScopeConfigInterface::class);
            $legacy = new LegacyTemplates($resource, $config);
            $selected = $legacy->summary($record['row'], 2, Catalog::EVENTS, []);
            self::assertSame(self::ORDER, $selected['source']);
            $variables = $legacy->variableValues($record['variables']);
            self::assertSame(['care_note' => 'À conserver.'], $variables['values']);

            $converter = new Converter();
            $converted = $converter->convert($record['row'], Catalog::EVENTS[self::ORDER], self::ORDER, 2, $variables['values']);
            $design = $converted['document']['design'];
            self::assertSame('Order [[order.increment_id]]', $design['subject']);
            self::assertSame('Keep this receipt. À conserver.', $design['blocks'][1]['text']);
            self::assertStringContainsString('<strong>receipt</strong>', $design['blocks'][1]['rich']['text']);

            $filesystem = $this->createMock(Filesystem::class);
            $filesystem->expects(self::never())->method('getDirectoryWrite');
            $assets = new AssetStorage($filesystem);
            $media = new MigrationMedia($filesystem, $assets);
            $images = $media->prepare($design['blocks'], fn (string $src): ?string => $reader->asset($archive['files'], $src));
            self::assertCount(1, $images['images']);
            self::assertStringStartsWith('@media/kramkit/email/', $images['blocks'][2]['src']);
            $design['blocks'] = $images['blocks'];
            (new Compiler(new Validator(), new PlainText()))->validate($design, Catalog::EVENTS[self::ORDER]['tokens']);

            $attachments = new LegacyAttachments($resource, $filesystem, $assets);
            $files = $attachments->fromRecords($record['attachments'],
                fn (string $src): ?string => $reader->asset($archive['files'], $src, true), self::ORDER);
            self::assertCount(1, $files['items']);
            self::assertSame('Care guide.txt', $files['items'][0]['rule']['filename']);
            self::assertFalse($files['items'][0]['rule']['enabled']);
            self::assertStringContainsString('Missing.txt', $files['warnings'][0]);

            $otherOrigin = $reader->read($file, 'other-shop');
            self::assertNotSame(array_key_first($archive['templates']), array_key_first($otherOrigin['templates']));
        } finally {
            unlink($file);
        }
    }

    public function testKeepsTheSameIdentityWhenTemplateContentIsReExported(): void
    {
        $original = $this->archive(['template.json' => json_encode([
            'id' => 41, 'name' => 'Original', 'subject' => 'Daily update', 'html' => '<p>First line</p>',
        ], JSON_THROW_ON_ERROR)]);
        $revised = $this->archive(['data/templates.json' => json_encode(['template_data' => [
            ['id' => 41, 'name' => 'Renamed', 'subject' => 'New daily update', 'html' => '<p>Revised line</p>'],
        ]], JSON_THROW_ON_ERROR)]);
        try {
            $reader = new VendorArchive();
            $first = $reader->read($original, 'shop');
            $next = $reader->read($revised, 'shop');
            self::assertNotSame($first['digest'], $next['digest']);
            self::assertSame(array_key_first($first['templates']), array_key_first($next['templates']));
        } finally {
            unlink($original);
            unlink($revised);
        }
    }

    public function testReadsWrappedSingleRecordWithNestedAndSeparatelyLinkedValues(): void
    {
        $file = $this->archive([
            'exports/receipt.json' => json_encode(['data' => [
                'id' => 80,
                'name' => 'Workshop order, Berlin',
                'source' => self::ORDER,
                'html' => '<p>{{var paper}} {{var counter}} {{var courtesy}}</p>'
                    . '<img src="graphics/Ein%20Gru%C3%9F.png" alt="Workshop sign">',
                'store_id' => 6,
                'variables' => [
                    'paper' => ['value' => 'Papier'],
                    'counter' => ['plain_value' => 'Empfang', 'store_id' => 6],
                ],
                'attachments' => ['file' => 'attachments/handout.txt', 'filename' => 'Handout.txt'],
            ]], JSON_THROW_ON_ERROR),
            'relationships.json' => json_encode([
                'variable_data' => [
                    ['template_ids' => '["80", "82"]', 'code' => 'counter', 'value' => 'Global counter'],
                    ['template_code' => 'Workshop order, Berlin', 'code' => 'courtesy', 'value' => 'Danke'],
                ],
                'attachment_data' => [
                    ['template_code' => 'Workshop order, Berlin', 'file' => 'attachments/conditions.txt'],
                    ['template_code' => 'Other order', 'file' => 'attachments/unrelated.txt'],
                ],
            ], JSON_THROW_ON_ERROR),
            'export/graphics/Ein Gruß.png' => $this->tinyRaster(),
            'attachments/handout.txt' => 'Synthetic handout.',
            'attachments/conditions.txt' => 'Synthetic workshop conditions.',
        ]);
        try {
            $reader = new VendorArchive();
            $archive = $reader->read($file, 'workshop');
            self::assertSame([], $archive['warnings']);
            self::assertCount(1, $archive['templates']);
            $record = reset($archive['templates']);
            $resource = $this->createStub(ResourceConnection::class);
            $filesystem = $this->createMock(Filesystem::class);
            $filesystem->expects(self::never())->method('getDirectoryWrite');
            $assets = new AssetStorage($filesystem);
            $variables = (new LegacyTemplates($resource, $this->createStub(ScopeConfigInterface::class)))
                ->variableValues($record['variables'], $record['row']['archived_store_id']);
            self::assertSame(['paper' => 'Papier', 'counter' => 'Empfang', 'courtesy' => 'Danke'], $variables['values']);
            self::assertSame([], $variables['warnings']);
            $result = (new Converter())->convert(
                $record['row'], Catalog::EVENTS[self::ORDER], self::ORDER, 2, $variables['values'], true
            );
            $blocks = $result['document']['design']['blocks'];
            self::assertSame('Papier Empfang Danke', $blocks[0]['text']);
            $media = (new MigrationMedia($filesystem, $assets))->prepare(
                $blocks, fn (string $src): ?string => $reader->asset($archive['files'], $src)
            );
            self::assertCount(1, $media['images']);
            self::assertSame([], $media['warnings']);
            self::assertStringStartsWith('@media/kramkit/email/', $media['blocks'][1]['src']);

            $attachments = (new LegacyAttachments($resource, $filesystem, $assets))->fromRecords(
                $record['attachments'], fn (string $path): ?string => $reader->asset($archive['files'], $path, true), self::ORDER
            );
            self::assertSame(['Handout.txt', 'conditions.txt'], array_column(array_column($attachments['items'], 'rule'), 'filename'));
            self::assertSame([], $attachments['warnings']);
        } finally {
            unlink($file);
        }
    }

    public function testVerificationReportsValidatedAssetsAndContinuesAfterAnAmbiguousImage(): void
    {
        $rows = [];
        foreach (['Workshop confirmation' => 'media/images/mark.png', 'Outlet confirmation' => 'stamp.png'] as $name => $image) {
            $rows[] = [
                'template_id' => 42 + count($rows),
                'template_code' => $name,
                'orig_template_code' => self::ORDER,
                'template_subject' => 'Order {{var order.increment_id}}',
                'template_text' => '<p>Thank you.</p><img src="' . $image . '" alt="Workshop mark">'
                    . '{{layout handle="sales_email_order_items" order_id=$order_id area="frontend"}}',
            ];
        }
        $raster = $this->tinyRaster();
        $file = $this->archive([
            'templates.json' => json_encode($rows, JSON_THROW_ON_ERROR),
            'attachments.json' => json_encode([['template_id' => 42, 'file' => 'files/guide.txt']], JSON_THROW_ON_ERROR),
            'media/images/mark.png' => $raster,
            'first/stamp.png' => $raster,
            'second/stamp.png' => $raster,
            'files/guide.txt' => 'Synthetic care instructions.',
        ]);
        try {
            $resource = $this->createMock(ResourceConnection::class);
            $resource->expects(self::never())->method('getConnection');
            $filesystem = $this->createMock(Filesystem::class);
            $filesystem->expects(self::never())->method('getDirectoryWrite');
            $assets = new AssetStorage($filesystem);
            $library = $this->createStub(Library::class);
            $library->method('all')->willReturn(Catalog::EVENTS);
            $store = $this->createStub(Store::class);
            $store->method('getId')->willReturn(3);
            $stores = $this->createStub(StoreManagerInterface::class);
            $stores->method('getStore')->willReturn($store);
            $stores->method('getStores')->willReturn([3 => $store]);
            $composition = $this->createMock(Composition::class);
            $composition->expects(self::exactly(3))->method('normalize')->with(self::isArray(), false)->willReturnArgument(0);
            $composition->expects(self::exactly(3))->method('preview')->with(self::callback(static fn (array $doc): bool =>
                $doc['mail']['attachments'] === []), 0)->willReturn([
                    'html' => '<p>Synthetic message</p>', 'subject' => 'Order 100000123', 'warnings' => [],
                ]);
            $workspace = $this->createMock(Workspace::class);
            $workspace->expects(self::never())->method('change');
            $importer = new Importer(
                $resource, new LegacyTemplates($resource, $this->createStub(ScopeConfigInterface::class)),
                new LegacyAttachments($resource, $filesystem, $assets), $library, $stores, new Converter(),
                $composition, $workspace, new VendorArchive(), new MigrationMedia($filesystem, $assets), new OriginalPreview()
            );
            $command = new CommandTester(new ImportTemplatesCommand($importer, $stores));
            self::assertSame(1, $command->execute(['--store' => 'outlet', '--archive' => $file, '--verify' => true]));
            $display = $command->getDisplay();
            self::assertStringContainsString('verified  draft -  images 1  attachments 1', $display);
            self::assertStringContainsString('review-required  draft -  images 0  attachments 0', $display);
            self::assertStringContainsString('Image stamp.png could not be copied', $display);
            self::assertStringContainsString('Reviewed 2 template(s). 1 failed or need review.', $display);
            self::assertStringNotContainsString('Synthetic message', $display);

            $selected = $importer->archiveScan($file, 3)['items'][0]['key'];
            self::assertSame(0, $command->execute([
                '--store' => 'outlet', '--archive' => $file, '--archive-key' => [$selected], '--verify' => true,
            ]));
            $this->expectException(LocalizedException::class);
            $this->expectExceptionMessage('The archive or template selection changed');
            $importer->archiveVerify($file, str_repeat('0', 64), $selected, 3);
        } finally {
            unlink($file);
        }
    }

    public function testDuplicateAttachmentRowsKeepTheFileDisabledWhenStatesDisagree(): void
    {
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->expects(self::never())->method('getDirectoryWrite');
        $attachments = new LegacyAttachments($this->createStub(ResourceConnection::class), $filesystem, new AssetStorage($filesystem));
        $file = ['file' => 'files/guide.txt', 'filename' => 'Care guide.txt'];
        $result = $attachments->fromRecords(
            [$file + ['enabled' => true], $file + ['enabled' => false], $file + ['enabled' => false]],
            static fn (string $path): ?string => $path === 'files/guide.txt' ? 'Synthetic care instructions.' : null,
            self::ORDER
        );
        self::assertCount(1, $result['items']);
        self::assertFalse($result['items'][0]['rule']['enabled']);
        self::assertCount(1, $result['warnings']);
        self::assertStringContainsString('duplicate attachment records disagree', $result['warnings'][0]);
    }

    public function testRejectsDuplicateTemplateIdentitiesBeforeImport(): void
    {
        $original = ['template_id' => 41, 'template_code' => 'Receipt', 'template_text' => '<p>First line</p>'];
        $duplicate = ['template_code' => 'Another receipt'] + $original;
        $file = $this->archive(['templates.json' => json_encode([$original, $duplicate], JSON_THROW_ON_ERROR)]);
        try {
            $this->expectException(LocalizedException::class);
            $this->expectExceptionMessage('duplicate template identities');
            (new VendorArchive())->read($file);
        } finally {
            unlink($file);
        }
    }

    public function testAmbiguousTemplateCodeAndIdAssociationsRequireAnUnambiguousScope(): void
    {
        $body = ['template_text' => '<p>Thank you.</p>'];
        $file = $this->archive(['templates.json' => json_encode([
            'templates' => [
                ['template_id' => 80, 'template_code' => 'Workshop receipt', 'store_id' => 2] + $body,
                ['template_id' => 81, 'template_code' => 'Workshop receipt', 'store_id' => 3] + $body,
                ['template_id' => 80, 'template_code' => 'Outlet receipt', 'store_id' => 4] + $body,
            ],
            'variables' => [
                ['template_code' => 'Workshop receipt', 'code' => 'shared', 'value' => 'Ambiguous'],
                ['template_code' => 'Workshop receipt', 'code' => 'workshop', 'store_id' => 2, 'value' => 'Matched'],
                ['template_id' => 81, 'code' => 'unique', 'value' => 'Matched'],
            ],
            'attachments' => [
                ['template_id' => 80, 'file' => 'files/ambiguous.txt'],
                ['template_id' => 80, 'file' => 'files/outlet.txt', 'store_id' => 4],
            ],
        ], JSON_THROW_ON_ERROR)]);
        try {
            $archive = (new VendorArchive())->read($file);
            $templates = array_values($archive['templates']);
            self::assertCount(3, $templates);
            self::assertCount(1, $archive['warnings']);
            self::assertStringContainsString('matches multiple templates', $archive['warnings'][0]);
            self::assertSame(['workshop'], array_column($templates[0]['variables'], 'code'));
            self::assertSame([], $templates[0]['attachments']);
            self::assertSame(['unique'], array_column($templates[1]['variables'], 'code'));
            self::assertSame([], $templates[1]['attachments']);
            self::assertSame([], $templates[2]['variables']);
            self::assertSame(['files/outlet.txt'], array_column($templates[2]['attachments'], 'file'));
        } finally {
            unlink($file);
        }
    }

    public function testMissingOrContradictoryReferencesNeverAttachToTheWrongDraft(): void
    {
        $file = $this->archive(['export.json' => json_encode([
            'templates' => [
                ['template_id' => 80, 'template_code' => 'Counter', 'template_text' => '<p>Receipt</p>'],
                ['template_id' => 81, 'template_code' => 'Outlet', 'template_text' => '<p>Other receipt</p>'],
            ],
            'variables' => [['code' => 'notice', 'value' => 'No template']],
            'attachments' => [['template_id' => 80, 'template_code' => 'Outlet', 'file' => 'notice.txt']],
        ], JSON_THROW_ON_ERROR)]);
        try {
            $archive = (new VendorArchive())->read($file);
            self::assertCount(2, $archive['warnings']);
            self::assertStringContainsString('no template reference', $archive['warnings'][0]);
            self::assertStringContainsString('ID and code disagree', $archive['warnings'][1]);
            foreach ($archive['templates'] as $record) {
                self::assertSame([], $record['variables']);
                self::assertSame([], $record['attachments']);
            }
        } finally {
            unlink($file);
        }
    }

    public function testRejectsAnUnsafeArchiveMemberBeforeReadingTemplates(): void
    {
        $file = $this->archive(['../notes.json' => '{}']);
        try {
            $this->expectException(LocalizedException::class);
            $this->expectExceptionMessage('invalid');
            (new VendorArchive())->read($file);
        } finally {
            unlink($file);
        }
    }

    public function testOriginalPreviewRebuildsStaticLayoutWithInactiveLinksAndImages(): void
    {
        $preview = (new OriginalPreview())->render([
            'template_subject' => '{{trans "Order update"}} {{var order.increment_id}}',
            'template_text' => '<table width="620"><tr onclick="danger()"><td><strong>Original</strong>'
                . '{{var order.increment_id}} <a href="https://example.com/">Details</a>'
                . '<img alt="Shop logo" src="https://example.com/tracking.png">'
                . '<script>danger()</script><iframe src="https://example.com/">No</iframe></td></tr></table>',
            'template_styles' => 'strong{color:#334455;background:url(https://example.com/hidden)}',
        ]);
        self::assertSame('Order update [order.increment_id]', $preview['subject']);
        self::assertStringContainsString('<table width="620">', $preview['html']);
        self::assertStringContainsString('<strong>Original</strong>[order.increment_id]', $preview['html']);
        self::assertStringContainsString('[Shop logo]', $preview['html']);
        self::assertStringContainsString('strong{color:#334455;}', $preview['html']);
        self::assertStringNotContainsString('example.com', $preview['html']);
        self::assertStringNotContainsString('danger()', $preview['html']);
    }

    private function archive(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'email-migration-');
        self::assertIsString($path);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($entries as $name => $bytes) {
            self::assertTrue($zip->addFromString($name, $bytes));
        }
        self::assertTrue($zip->close());
        return $path;
    }

    private function tinyRaster(): string
    {
        $image = imagecreatetruecolor(8, 8);
        imagefilledrectangle($image, 0, 0, 7, 7, imagecolorallocate($image, 41, 58, 88));
        ob_start();
        try {
            imagepng($image);
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
