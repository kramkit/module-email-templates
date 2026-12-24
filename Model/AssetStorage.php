<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model;

use KramKit\EmailTemplates\Model\Mail\AttachmentFormats;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;

/** Public raster images and private, content-addressed attachments. */
class AssetStorage
{
    private const ATTACHMENT_DIR = 'kramkit/mail/';

    public function __construct(private readonly Filesystem $filesystem)
    {
    }

    public function upload(array $file, string $kind): array
    {
        $tmp = $file['tmp_name'] ?? '';
        if (
            ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($tmp) || !is_uploaded_file($tmp)
            || filesize($tmp) > AttachmentFormats::MAX_FILE_BYTES
        ) {
            throw new LocalizedException(__('Choose a file up to 2 MB and check the server upload limit.'));
        }
        $data = (string)file_get_contents($tmp, false, null, 0, AttachmentFormats::MAX_FILE_BYTES + 1);
        if ($kind === 'attachment') {
            return $this->storeAttachment($data, AttachmentFormats::uploadName((string)($file['name'] ?? '')));
        }
        if ($kind === 'pdf') {
            return $this->storeAttachment($data, AttachmentFormats::uploadName((string)($file['name'] ?? ''), 'pdf'));
        }
        if ($kind !== 'image') {
            throw new LocalizedException(__('Choose a supported upload type.'));
        }
        ['path' => $path, 'bytes' => $bytes] = $this->imageBytes($data);
        $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)->writeFile($path, $bytes);
        return ['src' => '@media/' . $path];
    }

    /** Generate a local PNG without disclosing the destination to a third party. */
    public function qr(string $destination): array
    {
        if (!Design\Validator::isHttpsUrl($destination) || strlen($destination) > 512) {
            throw new LocalizedException(__('Enter a public HTTPS destination of up to 512 characters.'));
        }
        $code = new \Endroid\QrCode\QrCode($destination);
        $png = (new \Endroid\QrCode\Writer\PngWriter())->write($code)->getString();
        ['path' => $path, 'bytes' => $bytes] = $this->imageBytes($png);
        $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)->writeFile($path, $bytes);
        return ['src' => '@media/' . $path, 'url' => $destination];
    }

    public function imageBytes(string $data): array
    {
        if ($data === '' || strlen($data) > 4194304) {
            throw new LocalizedException(__('Choose a JPG, PNG or WebP image up to 4 MB.'));
        }
        $size = @getimagesizefromstring($data);
        if (
            !$size || !in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || $size[0] * $size[1] > 8000000 || !($image = @imagecreatefromstring($data))
        ) {
            throw new LocalizedException(__('Choose a JPG, PNG or WebP image up to 8 megapixels.'));
        }
        $jpeg = $size[2] === IMAGETYPE_JPEG;
        imagesavealpha($image, true);
        ob_start();
        try {
            $jpeg ? imagejpeg($image, null, 90) : imagepng($image);
            $bytes = (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (!$bytes || strlen($bytes) > 4194304) {
            throw new LocalizedException(__('Resize the image before uploading it.'));
        }
        $path = 'kramkit/email/' . hash('sha256', $bytes) . ($jpeg ? '.jpg' : '.png');
        return ['path' => $path, 'bytes' => $bytes];
    }

    public function pdf(string $id): string
    {
        return $this->attachment($id, 'document.pdf');
    }

    public function attachment(string $id, string $filename): string
    {
        $format = AttachmentFormats::format($filename);
        if (!preg_match('/^[a-f0-9]{64}$/D', $id)) {
            throw new LocalizedException(__('Upload the attachment again.'));
        }
        $dir = $this->filesystem->getDirectoryRead(DirectoryList::VAR_DIR);
        $path = self::ATTACHMENT_DIR . $id . '.attachment';
        $legacy = !$dir->isFile($path) && $format === 'pdf';
        if ($legacy) {
            $path = self::ATTACHMENT_DIR . $id . '.pdf';
        }
        if (!$dir->isFile($path)) {
            throw new LocalizedException(__('Upload the attachment again.'));
        }
        $stream = $dir->openFile($path);
        try {
            $data = $stream->read(AttachmentFormats::MAX_FILE_BYTES + 1);
        } finally {
            $stream->close();
        }
        if (!hash_equals($id, hash('sha256', $data))) {
            throw new LocalizedException(__('The attachment has changed. Upload the file again.'));
        }
        if ($legacy) {
            $this->checkPdf($data, true);
        } else {
            $this->validateAttachment($data, $filename);
        }
        return $data;
    }

    public function storeAttachment(string $bytes, string $filename): array
    {
        $this->validateAttachment($bytes, $filename);
        $id = hash('sha256', $bytes);
        $path = self::ATTACHMENT_DIR . $id . '.attachment';
        $temporary = self::ATTACHMENT_DIR . bin2hex(random_bytes(16)) . '.tmp';
        $dir = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
        try {
            if ($dir->writeFile($temporary, $bytes) !== strlen($bytes) || !$dir->renameFile($temporary, $path)) {
                throw new LocalizedException(__('The attachment could not be stored.'));
            }
        } finally {
            if ($dir->isFile($temporary)) {
                $dir->delete($temporary);
            }
        }
        return ['file' => $id, 'filename' => $filename];
    }

    public function validateAttachment(string $bytes, string $filename): void
    {
        $format = AttachmentFormats::format($filename);
        if ($bytes === '' || strlen($bytes) > AttachmentFormats::MAX_FILE_BYTES) {
            throw new LocalizedException(__('Choose a nonempty attachment up to 2 MB.'));
        }
        if ($format === 'pdf') {
            $this->checkPdf($bytes);
        } elseif ($format === 'txt' || $format === 'csv') {
            if (
                !mb_check_encoding($bytes, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $bytes)
                || str_starts_with($bytes, '%PDF-')
            ) {
                throw new LocalizedException(__('Use UTF-8 text or CSV for this attachment.'));
            }
        } else {
            $png = $format === 'png';
            $size = @getimagesizefromstring($bytes);
            if (
                !$size || $size[2] !== ($png ? IMAGETYPE_PNG : IMAGETYPE_JPEG)
                || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > 8000000
                || !str_ends_with($bytes, $png ? "\0\0\0\0IEND\xAE\x42\x60\x82" : "\xFF\xD9")
                || !@imagecreatefromstring($bytes)
            ) {
                throw new LocalizedException(__('Use a valid PNG or JPEG up to 8 megapixels.'));
            }
        }
    }

    private function checkPdf(string $data, bool $legacy = false): void
    {
        if (
            strlen($data) > AttachmentFormats::MAX_FILE_BYTES || !str_starts_with($data, '%PDF-')
            || !str_ends_with(rtrim($data), '%%EOF')
            || preg_match('~/[(]?(?:JavaScript|JS|OpenAction|Launch|EmbeddedFile|RichMedia|Encrypt)\b~i', $data)
        ) {
            throw new LocalizedException(__('Use a trusted, non-interactive PDF up to 2 MB.'));
        }
        if ($legacy) {
            return;
        }
        // Reject compressed object dictionaries and interactive features. Name escapes
        // are decoded before screening, even when they occur inside stream data.
        $decoded = preg_replace_callback('/#([0-9a-f]{2})/i', static fn(array $m): string => chr(hexdec($m[1])), $data);
        if (
            !preg_match('/^%PDF-(?:1\.[0-7]|2\.0)[\r\n]/D', $data)
            || !preg_match('/\bstartxref[ \t\r\n]+([0-9]{1,7})[ \t\r\n]+%%EOF[ \t\r\n]*\z/D', $data, $xref)
            || !$this->hasCrossReference($data, (int)$xref[1])
            || preg_match(
                '~/(?:A|AA|AcroForm|Action|Annots|Collection|EF|EmbeddedFiles?|Encrypt|Filespec|ImportData|'
                . 'JavaScript|JS|Launch|Movie|ObjStm|OpenAction|RichMedia|Sound|SubmitForm|XFA)\b~i',
                $decoded ?? ''
            ) !== 0
        ) {
            throw new LocalizedException(__('Use a trusted, flattened PDF with no interactive features.'));
        }
    }

    private function hasCrossReference(string $data, int $offset): bool
    {
        if ($offset <= 0 || $offset >= strlen($data)) {
            return false;
        }
        $reference = substr($data, $offset);
        if (preg_match('/^xref[ \t\r\n]/', $reference)) {
            return true;
        }
        // A cross-reference stream keeps its leading dictionary visible.
        $header = explode('stream', $reference, 2)[0];
        return (bool)preg_match('/^\d+\s+\d+\s+obj\s*<</', $header)
            && (bool)preg_match('~/Type\s*/XRef\b~', $header);
    }
}
