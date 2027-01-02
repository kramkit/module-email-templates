<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Studio;

use Magento\Framework\Exception\LocalizedException;

/** Convert an explicitly selected reference to a small, metadata-free JPEG in memory. */
final class ReferenceImage
{
    private const MAX_BYTES = 5242880;

    public static function upload(array $file): string
    {
        $path = $file['tmp_name'] ?? null;
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)) {
            throw new LocalizedException(__('Choose a PNG, JPEG or WebP screenshot up to 5 MB and check the server upload limit.'));
        }
        $bytes = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($bytes === false || strlen($bytes) > self::MAX_BYTES) {
            throw new LocalizedException(__('Choose a PNG, JPEG or WebP screenshot up to 5 MB and check the server upload limit.'));
        }
        return self::jpeg($bytes);
    }

    public static function jpeg(string $bytes): string
    {
        $info = strlen($bytes) <= self::MAX_BYTES ? @getimagesizefromstring($bytes) : false;
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || min($info[0], $info[1]) < 1 || max($info[0], $info[1]) > 8192 || $info[0] * $info[1] > 12000000) {
            throw new LocalizedException(__('Use a PNG, JPEG or WebP up to 5 MB and 12 megapixels, at most 8,192 pixels per side.'));
        }
        $source = @imagecreatefromstring($bytes);
        if (!$source) {
            throw new LocalizedException(__('Could not read the screenshot. Save it as a new PNG or JPEG and try again.'));
        }
        $scale = min(1, 1440 / $info[0], 2048 / $info[1]);
        $w = max(1, (int)round($info[0] * $scale));
        $h = max(1, (int)round($info[1] * $scale));
        $canvas = imagecreatetruecolor($w, $h);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        if (!imagecopyresampled($canvas, $source, 0, 0, 0, 0, $w, $h, $info[0], $info[1])) {
            throw new LocalizedException(__('Could not resize the screenshot.'));
        }
        ob_start();
        try {
            if (!imagejpeg($canvas, null, 86) || ob_get_length() === 0) {
                throw new LocalizedException(__('Could not prepare the screenshot.'));
            }
            return (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
