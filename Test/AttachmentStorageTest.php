<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\AssetStorage;
use KramKit\EmailTemplates\Model\Mail\AttachmentFormats;
use KramKit\EmailTemplates\Model\Mail\AttachmentRules;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\ReadFactory;
use Magento\Framework\Filesystem\Directory\WriteFactory;
use Magento\Framework\Filesystem\DriverPool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AttachmentStorageTest extends TestCase
{
    private string $temporary;
    private AssetStorage $storage;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->temporary = sys_get_temp_dir() . '/mail-' . bin2hex(random_bytes(12));
        mkdir($this->temporary, 0700);
        $pool = new DriverPool();
        $this->filesystem = new Filesystem(new DirectoryList($this->temporary), new ReadFactory($pool), new WriteFactory($pool));
        $this->storage = new AssetStorage($this->filesystem);
    }

    protected function tearDown(): void
    {
        (new Filesystem\Driver\File())->deleteDirectory($this->temporary);
    }

    public function testFilesRoundTripWithOriginalDigestAndRecipientName(): void
    {
        $image = imagecreatetruecolor(2, 2);
        $pdf = new \Zend_Pdf();
        $pdf->pages[] = new \Zend_Pdf_Page(\Zend_Pdf_Page::SIZE_A4);
        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        ob_start();
        imagejpeg($image);
        $jpeg = ob_get_clean();

        $fixtures = [
            'Café.txt' => "Café\n",
            'parts.csv' => "SKU,Name\r\nBA-1,Café\r\n",
            'photo.JPG' => $jpeg,
            'screen.png' => $png,
            'guide.pdf' => $pdf->render(),
        ];
        foreach ($fixtures as $name => $bytes) {
            $saved = $this->storage->storeAttachment($bytes, $name);
            self::assertSame(['file' => hash('sha256', $bytes), 'filename' => $name], $saved);
            self::assertSame($bytes, $this->storage->attachment($saved['file'], $name));
        }
        self::assertCount(5, glob($this->temporary . '/var/kramkit/mail/*'));
        self::assertSame([], glob($this->temporary . '/var/kramkit/mail/*.tmp'));
        self::assertDirectoryDoesNotExist($this->temporary . '/pub');
    }

    public function testLegacyPdfRulesMigrateAndKeepOriginalOrder(): void
    {
        $legacy = "%PDF-1.4\n%%EOF";
        $id = hash('sha256', $legacy);
        mkdir($this->temporary . '/var/kramkit/mail', 0700, true);
        file_put_contents($this->temporary . '/var/kramkit/mail/' . $id . '.pdf', $legacy);
        $rules = new AttachmentRules($this->storage);
        $legacyMail = ['pdf' => true, 'file' => $id, 'filename' => 'book.pdf', 'show_sku' => false];
        $normalized = $rules->normalize($legacyMail, 'sales_email_invoice_guest_template');

        self::assertSame($legacy, $this->storage->pdf($id));
        self::assertSame($id, $normalized['file']);
        self::assertFalse($normalized['show_sku']);
        self::assertSame(['sales', 'static'], array_column($normalized['attachments'], 'type'));
        self::assertSame(['invoice.pdf', 'book.pdf'], array_column($normalized['attachments'], 'filename'));
        self::assertSame([], $rules->normalize(
            $legacyMail + ['attachments' => []],
            'sales_email_invoice_guest_template'
        )['attachments']);
    }

    #[DataProvider('invalidFiles')]
    public function testPreflightRejectsInvalidFilesWithoutWriting(string $data, string $filename): void
    {
        try {
            $this->storage->validateAttachment($data, $filename);
            self::fail('Expected validation to reject the file.');
        } catch (LocalizedException) {
            self::assertDirectoryDoesNotExist($this->temporary . '/var');
        }
    }

    public static function invalidFiles(): array
    {
        return [
            'extension' => ['content', 'guide.html'],
            'traversal' => ['content', '../guide.txt'],
            'filename control' => ['content', "one\r\ntwo.txt"],
            'image mime mismatch' => ['content', 'guide.png'],
            'pdf invalid envelope' => ["%PDF-1.4\n%%EOF", 'guide.pdf'],
            'pdf active annotation' => ["%PDF-1.4\n/Annots []\nstartxref\n0\n%%EOF", 'guide.pdf'],
            'text with binary data' => ["hello\0world", 'guide.txt'],
            'file limit' => [str_repeat('a', AttachmentFormats::MAX_FILE_BYTES + 1), 'guide.txt'],
        ];
    }

    public function testLegacyMediaAndStoreVariablesAreStagedBeforeWriting(): void
    {
        $resource = $this->createStub(\Magento\Framework\App\ResourceConnection::class);
        $db = $this->createStub(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);
        $db->method('isTableExists')->willReturnCallback(static fn(string $table): bool =>
            in_array($table, ['mt_email_attachment', 'mt_email_variable'], true));
        $db->method('describeTable')->willReturnCallback(static function (string $table): array {
            $fields = $table === 'mt_email_attachment'
                ? ['template_id', 'file_path', 'filename', 'enabled', 'store_id', 'conditions']
                : ['template_id', 'code', 'value', 'store_id'];
            return array_fill_keys($fields, ['DATA_TYPE' => 'varchar']);
        });
        $db->method('quoteIdentifier')->willReturnArgument(0);
        $query = $this->createStub(\Magento\Framework\DB\Select::class);
        foreach (['from', 'order', 'where', 'limit', 'columns'] as $method) {
            $query->method($method)->willReturnSelf();
        }
        $db->method('select')->willReturn($query);
        $db->method('fetchAll')->willReturn([
            ['file_path' => 'care.txt', 'filename' => 'instructions.txt', 'enabled' => 0],
            ['file_path' => '../outside.txt', 'filename' => 'private.txt'],
            ['file_path' => 'care.txt', 'filename' => 'conditional.txt', 'conditions' => 'unsupported'],
        ], [
            ['code' => 'greeting', 'value' => 'Hello', 'store_id' => 0],
            ['code' => 'greeting', 'value' => 'Bienvenue', 'store_id' => 3],
        ]);
        $dir = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
        $dir->writeFile('mt_email/attachments/care.txt', 'Handle with care.');
        $dir->writeFile('mt_email/outside.txt', 'Outside the approved directory.');
        $adapter = new \KramKit\EmailTemplates\Model\Migration\LegacyAttachments($resource, $this->filesystem, $this->storage);
        $plan = $adapter->identify(['template_id' => 28], 3);
        self::assertCount(2, $plan['warnings']);
        self::assertCount(1, $plan['items']);
        $rule = $plan['items'][0]['rule'];
        self::assertSame('instructions.txt', $rule['filename']);
        self::assertFalse($rule['enabled']);
        self::assertDirectoryDoesNotExist($this->temporary . '/var');
        $adapter->persist($plan['items']);
        self::assertSame('Handle with care.', $this->storage->attachment($rule['file'], $rule['filename']));
        $templates = new \KramKit\EmailTemplates\Model\Migration\LegacyTemplates(
            $resource, $this->createStub(\Magento\Framework\App\Config\ScopeConfigInterface::class)
        );
        self::assertSame(['greeting' => 'Bienvenue'], $templates->variables(28, 3)['values']);
    }

    public function testDigestMismatchIsRejected(): void
    {
        $saved = $this->storage->storeAttachment('original', 'terms.txt');
        file_put_contents($this->temporary . '/var/kramkit/mail/' . $saved['file'] . '.attachment', 'changed');
        $this->expectException(LocalizedException::class);
        $this->storage->attachment($saved['file'], $saved['filename']);
    }

    public function testDraftCapsApplyAcrossDuplicateFiles(): void
    {
        $bytes = str_repeat('a', AttachmentFormats::MAX_FILE_BYTES);
        $file = ['type' => 'static'] + $this->storage->storeAttachment($bytes, 'terms.txt');
        $rules = new AttachmentRules($this->storage);
        $this->expectExceptionMessage('Keep the combined attachments within 8 MB.');
        $rules->normalize(['attachments' => array_fill(0, 5, $file)], 'sales_email_order_template');
    }
}
