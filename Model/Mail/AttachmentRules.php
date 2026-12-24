<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Mail;

use KramKit\EmailTemplates\Model\AssetStorage;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderItemInterface;

class AttachmentRules
{
    public const MAX_ITEMS = 8;

    public function __construct(private readonly AssetStorage $assets)
    {
    }

    public function normalize(array $mail, string $source, bool $verify = true): array
    {
        $type = self::salesType($source);
        $explicit = array_key_exists('attachments', $mail);
        $pdf = !$explicit && ($mail['pdf'] ?? false) === true;
        $file = $explicit ? '' : ($mail['file'] ?? '');
        $filename = $file === '' ? '' : ($mail['filename'] ?? '');
        $items = $explicit ? $mail['attachments'] : $this->legacyItems($pdf, $file, $filename, $type);
        if (!is_array($items) || !array_is_list($items) || count($items) > self::MAX_ITEMS) {
            throw new LocalizedException(__('Use up to %1 attachments in a design.', self::MAX_ITEMS));
        }

        $bytes = 0;
        $normalized = [];
        foreach ($items as $item) {
            $rule = $this->normalizeItem($item, $source, $type);
            if ($verify && $rule['type'] === 'static') {
                $bytes += strlen($this->assets->attachment($rule['file'], $rule['filename']));
                if ($bytes > AttachmentFormats::MAX_MESSAGE_BYTES) {
                    throw new LocalizedException(__('Keep the combined attachments within 8 MB.'));
                }
            }
            $normalized[] = $rule;
        }
        return [
            'show_sku' => ($mail['show_sku'] ?? true) === true,
            'plain' => ($mail['plain'] ?? true) === true,
            'pdf' => $pdf,
            'file' => $file,
            'filename' => $filename,
            'attachments' => $normalized,
        ];
    }

    public static function salesType(string $source): ?string
    {
        return preg_match('/^sales_email_(invoice|shipment|creditmemo)(?:_guest)?_template$/D', $source, $match)
            ? $match[1]
            : null;
    }

    public static function allowsConditions(string $source): bool
    {
        return (bool)preg_match(
            '/^sales_email_(?:(?:order|invoice|shipment|creditmemo)(?:_comment)?|order_ready_for_pickup)(?:_guest)?_template$/D',
            $source
        );
    }

    public static function matches(array $rule, ?OrderInterface $order): bool
    {
        if ($rule['skus'] === [] && $rule['min_total'] === '') {
            return true;
        }
        if ($order === null) {
            return false;
        }
        $skus = [];
        if ($rule['skus']) {
            foreach ($order->getItems() ?? [] as $item) {
                if ($item instanceof OrderItemInterface) {
                    $skus[] = $item->getSku();
                }
            }
        }
        return self::mismatch($rule, $rule['min_total'] === '' ? null : $order->getGrandTotal(), $skus) === '';
    }

    /** The simulator and the transport use identical threshold and SKU comparisons. */
    public static function mismatch(array $rule, mixed $total, array $skus): string
    {
        if ($rule['min_total'] !== '' &&
            (!is_numeric($total) || !is_finite((float)$total) || (float)$total < (float)$rule['min_total'])) {
            return 'total';
        }
        if ($rule['skus']) {
            foreach ($skus as $sku) {
                if (in_array($sku, $rule['skus'], true)) {
                    return '';
                }
            }
            return 'sku';
        }
        return '';
    }

    public static function salesFilename(string $pattern, string $incrementId, string $orderIncrementId): string
    {
        $filename = strtr($pattern, [
            '{increment_id}' => self::filenameToken($incrementId),
            '{order_increment_id}' => self::filenameToken($orderIncrementId),
        ]);
        if (AttachmentFormats::format($filename) !== 'pdf') {
            throw new LocalizedException(__('Matching sales attachments require a PDF filename.'));
        }
        return $filename;
    }

    private function legacyItems(bool $pdf, mixed $file, mixed $filename, ?string $type): array
    {
        $items = [];
        if ($pdf) {
            $items[] = ['type' => 'sales', 'filename' => $type . '.pdf'];
        }
        if ($file !== '') {
            if (!is_string($filename) || AttachmentFormats::format($filename) !== 'pdf') {
                throw new LocalizedException(__('Choose a valid PDF attachment.'));
            }
            $items[] = ['type' => 'static', 'file' => $file, 'filename' => $filename];
        }
        return $items;
    }

    private function normalizeItem(mixed $item, string $source, ?string $type): array
    {
        if (!is_array($item) || !in_array($item['type'] ?? null, ['static', 'sales'], true)) {
            throw new LocalizedException(__('Choose an attachment type.'));
        }
        $name = $item['name'] ?? '';
        $filename = $item['filename'] ?? '';
        $enabled = $item['enabled'] ?? true;
        if (
            !is_string($name) || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 80
            || preg_match('/[\p{C}<>]/u', $name) || !is_string($filename) || !is_bool($enabled)
        ) {
            throw new LocalizedException(__('Enter a valid attachment name and recipient filename.'));
        }
        $skus = $this->normalizeSkus($item['skus'] ?? []);
        $total = $item['min_total'] ?? '';
        if (is_int($total) || is_float($total)) {
            $total = (string)$total;
        }
        if (!is_string($total) || ($total !== '' && !preg_match('/^[0-9]{1,12}(?:\.[0-9]{1,4})?$/D', $total))) {
            throw new LocalizedException(__('Enter a nonnegative minimum order total with up to four decimal places.'));
        }
        if (($skus !== [] || $total !== '') && !self::allowsConditions($source)) {
            throw new LocalizedException(__('Attachment conditions require a sales email event.'));
        }

        $file = $item['file'] ?? '';
        if ($item['type'] === 'sales') {
            if ($type === null) {
                throw new LocalizedException(__('Automatic PDFs require a new invoice, shipment or credit memo event.'));
            }
            // Validate the longest expansion before the draft can be published.
            self::salesFilename($filename, str_repeat('X', 32), str_repeat('X', 32));
        } else {
            if (!is_string($file) || !preg_match('/^[a-f0-9]{64}$/D', $file)) {
                throw new LocalizedException(__('Upload the attachment before saving.'));
            }
            AttachmentFormats::format($filename);
        }

        $normalized = [
            'type' => $item['type'], 'name' => trim($name), 'enabled' => $enabled,
            'filename' => $filename, 'skus' => $skus, 'min_total' => $total,
        ];
        if ($item['type'] === 'static' && isset($item['asset_id'], $item['asset_version'])) {
            foreach (['asset_id', 'asset_version'] as $field) {
                if (!is_int($item[$field]) || $item[$field] < 1) {
                    throw new LocalizedException(__('Choose a valid library attachment.'));
                }
                $normalized[$field] = $item[$field];
            }
        }
        return $item['type'] === 'static' ? $normalized + ['file' => $file] : $normalized;
    }

    private function normalizeSkus(mixed $skus): array
    {
        if (is_string($skus)) {
            if (strlen($skus) > 64 * 32 * 4) {
                throw new LocalizedException(__('Use up to 32 SKUs per attachment.'));
            }
            $skus = preg_split('/[,\r\n]+/', $skus);
        }
        if (!is_array($skus) || !array_is_list($skus) || count($skus) > 32) {
            throw new LocalizedException(__('Use up to 32 SKUs per attachment.'));
        }
        $result = [];
        foreach ($skus as $sku) {
            if (
                !is_string($sku) || !mb_check_encoding($sku, 'UTF-8') || mb_strlen($sku) > 64
                || preg_match('/[\p{C},]/u', $sku)
            ) {
                throw new LocalizedException(__('Enter valid, comma-separated SKUs up to 64 characters each.'));
            }
            $sku = trim($sku);
            if ($sku !== '' && !in_array($sku, $result, true)) {
                $result[] = $sku;
            }
        }
        return $result;
    }

    private static function filenameToken(string $value): string
    {
        $value = preg_replace('/[^\p{L}\p{M}\p{N}_-]/u', '-', $value) ?? '';
        return mb_substr($value, 0, 32) ?: 'document';
    }
}
