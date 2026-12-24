<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Transfer;

use Magento\Framework\Exception\LocalizedException;
use ZipArchive;

/** Read only named, bounded data members. No ZIP path is ever passed to the filesystem. */
final class Archive
{
    public const MAX_UPLOAD = 26 * 1024 * 1024;
    private const MAX_TOTAL = 24 * 1024 * 1024;
    private const MAX_COUNT = 128;

    public static function check(string $key, int $size, int $count, int $total): void
    {
        $limit = match (true) {
            $key === 'manifest.json' => 2097152,
            (bool)preg_match('~^images/[0-9a-f]{64}$~D', $key) => 4194304,
            (bool)preg_match('~^files/[0-9a-f]{64}$~D', $key) => 2097152,
            default => 0,
        };
        if ($size < 1 || $size > $limit || $count > self::MAX_COUNT || $total > self::MAX_TOTAL) {
            throw new LocalizedException(__('Invalid member or package limit exceeded. Use up to 128 entries and 24 MB total.'));
        }
    }

    public static function encode(array $members): string
    {
        $path = tempnam(sys_get_temp_dir(), 'email-');
        if (!$path) {
            throw new LocalizedException(__('Temporary storage is unavailable.'));
        }
        try {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
                throw new LocalizedException(__('Cannot create the package.'));
            }
            $total = 0;
            try {
                foreach ($members as $key => $bytes) {
                    $total += strlen($bytes);
                    self::check($key, strlen($bytes), count($members), $total);
                    if (!$zip->addFromString($key, $bytes)) {
                        throw new LocalizedException(__('Cannot add a file to the package.'));
                    }
                }
            } finally {
                $closed = $zip->close();
            }
            if (!$closed || !($bytes = file_get_contents($path))) {
                throw new LocalizedException(__('Cannot finish the package.'));
            }
            return base64_encode($bytes);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public static function read(string $path): array
    {
        $zip = new ZipArchive();
        if (!is_file($path) || filesize($path) > self::MAX_UPLOAD
            || $zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new LocalizedException(__('Choose a valid Email Studio ZIP up to 26 MB.'));
        }
        try {
            $members = [];
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                $key = $entry['name'] ?? '';
                $size = $entry['size'] ?? 0;
                $total += $size;
                self::check($key, $size, $zip->numFiles, $total);
                if (isset($members[$key]) || ($entry['encryption_method'] ?? 0) !== 0
                    || !$zip->getExternalAttributesIndex($i, $os, $attr)
                    || ($os === ZipArchive::OPSYS_UNIX && !in_array(($attr >> 16) & 0170000, [0, 0100000], true))) {
                    throw new LocalizedException(__('Remove duplicate, linked or encrypted entries.'));
                }
                $bytes = $zip->getFromIndex($i, $size + 1);
                if ($bytes === false || strlen($bytes) !== $size
                    || ($key !== 'manifest.json' && !hash_equals(basename($key), hash('sha256', $bytes)))) {
                    throw new LocalizedException(__('The package contains a damaged file.'));
                }
                $members[$key] = $bytes;
            }
            return $members;
        } finally {
            $zip->close();
        }
    }
}
