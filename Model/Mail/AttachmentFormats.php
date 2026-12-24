<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Mail;

use Magento\Framework\Data\OptionSourceInterface;
use Magento\Framework\Exception\LocalizedException;

class AttachmentFormats implements OptionSourceInterface
{
    public const MAX_FILE_BYTES = 2 * 1024 * 1024;
    public const MAX_MESSAGE_BYTES = 8 * 1024 * 1024;
    public const CONFIG_ENABLED = 'kramkit_email_templates/attachments/enabled';
    public const CONFIG_FORMATS = 'kramkit_email_templates/attachments/formats';

    private const MIME = [
        'pdf' => 'application/pdf',
        'txt' => 'text/plain',
        'csv' => 'text/csv',
        'png' => 'image/png',
        'jpeg' => 'image/jpeg',
    ];

    public static function format(string $filename): string
    {
        if (!preg_match('/^[\p{L}\p{M}\p{N}_-][\p{L}\p{M}\p{N} ._-]{0,119}\.[a-zA-Z]{3,4}$/Du', $filename)) {
            throw new LocalizedException(__('Enter a valid recipient filename with an allowed extension.'));
        }
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $format = $extension === 'jpg' ? 'jpeg' : $extension;
        if (!isset(self::MIME[$format])) {
            throw new LocalizedException(__('Use a PDF, TXT, CSV, PNG or JPEG attachment.'));
        }
        return $format;
    }

    public static function mime(string $filename): string
    {
        return self::MIME[self::format($filename)];
    }

    public static function uploadName(string $filename, ?string $extension = null): string
    {
        $base = pathinfo(str_replace('\\', '/', $filename), PATHINFO_FILENAME);
        $base = preg_replace('/[^\p{L}\p{M}\p{N} ._-]/u', '-', $base) ?? '';
        $base = rtrim(mb_substr(trim($base, ' .-'), 0, 100), ' .-');
        $extension ??= strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return ($base !== '' ? $base : 'document') . '.' . $extension;
    }

    public function toOptionArray(): array
    {
        return [
            ['value' => 'pdf', 'label' => __('PDF')],
            ['value' => 'txt', 'label' => __('Plain text (TXT)')],
            ['value' => 'csv', 'label' => __('CSV')],
            ['value' => 'png', 'label' => __('PNG')],
            ['value' => 'jpeg', 'label' => __('JPEG (JPG, JPEG)')],
        ];
    }
}
