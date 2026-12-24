<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Migration;

use KramKit\EmailTemplates\Model\AssetStorage;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;

class MigrationMedia
{
    public function __construct(
        private readonly Filesystem $filesystem,
        private readonly AssetStorage $assets
    ) {
    }

    public function prepare(array $blocks, ?callable $readArchive = null): array
    {
        $images = $warnings = $result = [];
        $size = 0;
        foreach ($blocks as $block) {
            if ($block['type'] !== 'image' || ($block['src'] ?? '') === '@logo') {
                $result[] = $block;
                continue;
            }
            $source = $block['src'];
            $isMedia = str_starts_with($source, '@media/');
            $reference = $isMedia ? substr($source, 7) : $source;
            $bytes = $readArchive ? $readArchive($reference) : ($isMedia ? $this->readMedia($reference) : null);
            if (is_string($bytes)) {
                try {
                    $image = $this->assets->imageBytes($bytes);
                    if (!isset($images[$image['path']])) {
                        if ($size + strlen($image['bytes']) > 25165824) {
                            throw new LocalizedException(__('Keep the decoded image data within 24 MB.'));
                        }
                        $images[$image['path']] = $image['bytes'];
                        $size += strlen($image['bytes']);
                    }
                    $block['src'] = '@media/' . $image['path'];
                } catch (LocalizedException) {
                    $warnings[] = (string) __('Skipped the packaged copy of image %1 because its format or size is unsupported.', $this->label($reference));
                    if ($readArchive && $isMedia) {
                        continue;
                    }
                }
            } elseif ($isMedia) {
                $warnings[] = (string) __('Image %1 could not be copied from its original media path.', $this->label($reference));
                if ($readArchive) {
                    continue;
                }
            }
            $result[] = $block;
        }
        return ['blocks' => $result, 'images' => $images, 'warnings' => array_values(array_unique($warnings))];
    }

    public function persist(array $images): void
    {
        if (!$images) {
            return;
        }
        $directory = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
        foreach ($images as $path => $bytes) {
            $part = 'kramkit/email/' . bin2hex(random_bytes(16)) . '.tmp';
            try {
                if ($directory->writeFile($part, $bytes) !== strlen($bytes) || !$directory->renameFile($part, $path)) {
                    throw new LocalizedException(__('Could not store migrated image.'));
                }
            } finally {
                if ($directory->isFile($part)) {
                    $directory->delete($part);
                }
            }
        }
    }

    private function readMedia(string $reference): ?string
    {
        if (!preg_match('~\A(?:aw_eta|mt_email|mtemail|magetrend|wysiwyg|catalog/product|email|logo|kramkit/email)/~i', $reference)) {
            return null;
        }
        $root = realpath($this->filesystem->getDirectoryRead(DirectoryList::MEDIA)->getAbsolutePath());
        $path = $root !== false ? realpath($root . '/' . $reference) : false;
        if ($path === false || $path !== $root . '/' . $reference || !is_file($path)) {
            return null;
        }
        $bytes = @file_get_contents($path, false, null, 0, 4194305);
        return is_string($bytes) && strlen($bytes) <= 4194304 ? $bytes : null;
    }

    private function label(string $reference): string
    {
        return mb_substr((string) basename((string) parse_url($reference, PHP_URL_PATH)), 0, 140);
    }
}
