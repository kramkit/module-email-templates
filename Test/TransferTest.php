<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\AssetStorage;
use KramKit\EmailTemplates\Model\Composition;
use KramKit\EmailTemplates\Model\Design\Validator;
use KramKit\EmailTemplates\Model\Transfer\Archive;
use KramKit\EmailTemplates\Model\Transfer\Packages;
use KramKit\EmailTemplates\Model\Workspace;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\ReadInterface;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class TransferTest extends TestCase
{
    public function testRoundTrip(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'archive-');
        try {
            $bytes = "Design instructions\n";
            $members = ['manifest.json' => '{}', 'files/' . hash('sha256', $bytes) => $bytes];
            file_put_contents($path, base64_decode(Archive::encode($members), true));
            self::assertSame($members, Archive::read($path));
        } finally {
            unlink($path);
        }
    }

    public function testPackageMovesHtmlImagesAndRequiresCouponRebinding(): void
    {
        $fixture = tempnam(sys_get_temp_dir(), 'archive-');
        $root = $fixture . '-media';
        mkdir($root . '/wysiwyg', 0700, true);
        $sourceImage = $root . '/wysiwyg/cover.png';
        imagepng(imagecreatetruecolor(2, 2), $sourceImage);
        $bytes = file_get_contents($sourceImage);
        try {
            $read = $this->createStub(ReadInterface::class);
            $read->method('getAbsolutePath')->willReturn($root);
            $write = $this->createMock(WriteInterface::class);
            $filesystem = $this->createMock(Filesystem::class);
            $filesystem->expects($this->once())->method('getDirectoryRead')->with(DirectoryList::MEDIA)->willReturn($read);
            $filesystem->expects($this->once())->method('getDirectoryWrite')->with(DirectoryList::MEDIA)->willReturn($write);
            $assets = new AssetStorage($filesystem);
            $destinationImage = $assets->imageBytes($bytes);
            $write->expects($this->once())->method('writeFile')
                ->with($destinationImage['path'], $destinationImage['bytes'])->willReturn(strlen($destinationImage['bytes']));

            $doc = [
                'source' => 'sales_email_order_guest_template', 'name' => 'Design', 'scope' => 'stores', 'store_id' => 1,
                'design' => [
                    'html_source' => '<!doctype html><html><head><title>Café</title></head><body>'
                        . '<img src="@media/wysiwyg/cover.png" alt="Café"><img src="@logo" alt="Brand">'
                        . '<div data-kk-content="design"></div></body></html>',
                    'blocks' => [['type' => 'native'], ['type' => 'coupon', 'rule_id' => 42]],
                ],
                'mail' => ['attachments' => []],
            ];
            $workspace = $this->createMock(Workspace::class);
            $workspace->expects($this->once())->method('change')->with('save', $this->callback(
                static function (array $drafts) use ($destinationImage): bool {
                    $design = $drafts[0]['design'];
                    self::assertSame(0, $design['blocks'][1]['rule_id']);
                    self::assertStringContainsString('src="@media/' . $destinationImage['path'] . '"', $design['html_source']);
                    self::assertStringContainsString('src="@logo"', $design['html_source']);
                    self::assertStringContainsString('alt="Café"', $design['html_source']);
                    self::assertStringContainsString('<div data-kk-content="design"></div>', $design['html_source']);
                    return true;
                }
            ), 7)->willReturn(['ids' => [3]]);
            $packages = $this->packages($workspace, $filesystem);

            $zip = $packages->export(['document' => $doc]);
            file_put_contents($fixture, base64_decode($zip['archive'], true));
            $key = 'images/' . hash('sha256', $bytes);
            $members = Archive::read($fixture);
            self::assertSame($bytes, $members[$key]);
            $manifest = json_decode($members['manifest.json'], true, 56, JSON_THROW_ON_ERROR);
            self::assertSame(0, $manifest['designs'][0]['design']['blocks'][1]['rule_id']);
            self::assertStringContainsString('src="@media/' . $key . '"', $manifest['designs'][0]['design']['html_source']);

            // Older manifests could carry the original numeric rule ID.
            $manifest['designs'][0]['design']['blocks'][1]['rule_id'] = 42;
            $members['manifest.json'] = json_encode($manifest, JSON_THROW_ON_ERROR);
            file_put_contents($fixture, base64_decode(Archive::encode($members), true));
            $plan = $packages->inspect($fixture);
            self::assertSame(1, $plan['items'][0]['images']);
            self::assertSame(1, $plan['items'][0]['references']);
            self::assertStringContainsString('Choose a cart price rule', $plan['items'][0]['warnings'][0]);
            self::assertSame(['ids' => [3]], $packages->import($fixture, $plan['digest'], [['store_id' => 1]], 7));

            // Earlier packages left local paths in HTML source instead of including the files.
            $manifest['designs'][0]['design']['html_source'] = $doc['design']['html_source'];
            $members = ['manifest.json' => json_encode($manifest, JSON_THROW_ON_ERROR)];
            file_put_contents($fixture, base64_decode(Archive::encode($members), true));
            $legacy = $packages->inspect($fixture)['items'][0];
            self::assertSame(0, $legacy['images']);
            self::assertStringContainsString('references local HTML images without including them', $legacy['warnings'][0]);
        } finally {
            unlink($fixture);
            unlink($sourceImage);
            rmdir($root . '/wysiwyg');
            rmdir($root);
        }
    }

    private function packages(Workspace $workspace, Filesystem $filesystem): Packages
    {
        $store = $this->createStub(Store::class);
        $store->method('getCode')->willReturn('default');
        $store->method('getId')->willReturn(1);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $stores->method('getStores')->willReturn(['default' => $store]);
        $composer = $this->createStub(Composition::class);
        $composer->method('normalize')->willReturnCallback(static function (array $doc): array {
            $doc['design'] = (new Validator())->validate($doc['design'], []);
            return $doc;
        });
        return new Packages($workspace, $composer, new AssetStorage($filesystem), $filesystem, $stores);
    }

    public static function invalidMembers(): array
    {
        return [
            'traversal' => ['../manifest.json', '{}', false],
            'unknown path' => ['preview.html', 'preview', false],
            'missing digest' => ['images/a.png', 'image', false],
            'mismatched digest' => ['files/' . str_repeat('5', 64), 'modified', false],
            'symlink' => ['manifest.json', 'data', true],
            'empty manifest' => ['manifest.json', '', false],
            'oversized manifest' => ['manifest.json', str_repeat('x', 2097153), false],
        ];
    }

    #[DataProvider('invalidMembers')]
    public function testRejectsUnexpectedContents(string $name, string $bytes, bool $link): void
    {
        $path = tempnam(sys_get_temp_dir(), 'archive-');
        try {
            $zip = new ZipArchive();
            self::assertTrue($zip->open($path, ZipArchive::OVERWRITE | ZipArchive::CREATE));
            $zip->addFromString($name, $bytes);
            if ($link) {
                $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0120777 << 16);
            }
            $zip->close();
            $this->expectException(LocalizedException::class);
            Archive::read($path);
        } finally {
            unlink($path);
        }
    }
}
