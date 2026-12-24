<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Migration;

use KramKit\EmailTemplates\Model\AssetStorage;
use KramKit\EmailTemplates\Model\Mail\AttachmentFormats;
use KramKit\EmailTemplates\Model\Mail\AttachmentRules;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;

class LegacyAttachments
{
    private const TABLES = [
        'aw_eta_attachment', 'aw_eta_attachments', 'aw_eta_email_attachment',
        'mt_email_attachment', 'mt_email_attachments', 'mtemail_attachment', 'mtemail_attachments',
        'mt_attachment', 'mt_attachments', 'magetrend_email_attachment', 'magetrend_email_attachments',
    ];
    private const RELATIONS = [
        'aw_eta_attachment_template', 'aw_eta_attachment_email_template', 'aw_eta_template_attachment',
        'mt_email_attachment_template', 'mt_attachment_template', 'mtemail_attachment_template',
    ];
    private const ROOTS = [
        'aw_eta/attachments', 'mt_email/attachments', 'mt_email/attachment', 'mtemail/attachments',
        'mtemail/attachment', 'mt_attachment', 'mt_attachments', 'magetrend/attachments',
        'magetrend/email/attachment', 'magetrend/email/attachments',
    ];
    private const CONDITIONS = ['conditions', 'conditions_serialized', 'condition', 'sku', 'skus', 'min_total', 'customer_group_ids'];
    private const PATHS = ['file_path', 'path', 'file', 'filename', 'file_name'];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Filesystem $filesystem,
        private readonly AssetStorage $assets
    ) {
    }

    /** @return array{items: list<array{rule: array, bytes: ?string}>, warnings: list<string>} */
    public function identify(array $legacy, int $storeId, string $source = ''): array
    {
        $id = (int) $legacy['template_id'];
        $db = $this->resource->getConnection();
        $rows = $warnings = [];
        foreach (['mt_attachment', 'mt_attachments', 'aw_eta_attachment_ids', 'attachment_ids', 'attachments'] as $column) {
            if ($this->hasValue($legacy[$column] ?? null)) {
                $warnings[] = (string) __('The original template has attachment references. Check unmatched attachments manually.');
                break;
            }
        }

        foreach (self::TABLES as $name) {
            $table = $this->resource->getTableName($name);
            if (!$db->isTableExists($table)) {
                continue;
            }

            $description = $db->describeTable($table);
            $columns = array_keys($description);
            $link = $this->column($columns, ['template_id', 'email_template_id', 'template_ids', 'email_template_ids']);
            $pathColumns = array_keys(array_filter($description, static fn (array $column): bool =>
                !preg_match('/blob|binary/i', (string) ($column['DATA_TYPE'] ?? ''))));
            $path = $this->column($pathColumns, self::PATHS);
            if ($path === null && !in_array('type', $columns, true) && !in_array('attachment_type', $columns, true)) {
                $warnings[] = (string) __('Skipped attachment table %1 because its file storage is unsupported.', $name);
                continue;
            }

            $optional = array_intersect(['store_id', 'store_ids', 'is_active', 'enabled', 'status', 'type', 'attachment_type',
                'recipient_filename', 'attachment_file_name', 'display_filename', 'filename', 'file_name', 'name',
                'sort_order', ...self::CONDITIONS], $pathColumns);
            $selection = array_values(array_unique(array_filter([$path, ...$optional])));
            $select = $db->select()->from($table, $selection)->limit(41);
            if (in_array('sort_order', $columns, true)) {
                $select->order('sort_order ASC');
            }
            if ($path !== null) {
                $select->order($path);
            }
            if ($link === null) {
                $attachmentId = $this->column($columns, ['attachment_id', 'id']);
                $relations = $attachmentId === null ? null : $this->relation($name, $id);
                if ($relations === null) {
                    $warnings[] = (string) __('Skipped attachment table %1 because its template associations are unsupported.', $name);
                    continue;
                }
                $select->where($db->quoteIdentifier($attachmentId) . ' IN (?)', $relations);
            } else {
                $field = $db->quoteIdentifier($link);
                if (str_ends_with($link, '_ids')) {
                    $select->where("FIND_IN_SET(?, REPLACE(REPLACE(REPLACE(REPLACE($field, ' ', ''), '[', ''), ']', ''), '\"', '')) > 0", (string) $id);
                } else {
                    $select->where("$field = ?", $id);
                }
            }
            if (in_array('store_id', $columns, true)) {
                $select->where('(store_id IS NULL OR store_id IN (?))', [0, $storeId]);
            }

            $matches = $db->fetchAll($select);
            if (count($matches) > 40) {
                $warnings[] = (string) __('Skipped rows beyond the 40-row limit in %1.', $name);
            }
            foreach (array_slice($matches, 0, 40) as $row) {
                $row['file_path'] = (string) ($row[$path] ?? '');
                if ($path === 'filename' || $path === 'file_name') {
                    unset($row[$path]);
                }
                $rows[] = $row;
            }
        }

        $result = $this->fromRecords($rows, $this->read(...), $source, $storeId);
        $result['warnings'] = array_values(array_unique([...$warnings, ...$result['warnings']]));
        return $result;
    }

    public function fromRecords(array $rows, callable $read, string $source, ?int $storeId = null): array
    {
        $items = $warnings = [];
        $size = 0;
        if (count($rows) > 200) {
            $warnings[] = (string) __('Skipped attachment records beyond the 200-row limit.');
        }
        foreach (array_slice($rows, 0, 200) as $index => $row) {
            $path = $this->string($row, self::PATHS);
            $name = $this->string($row, ['recipient_filename', 'attachment_file_name', 'display_filename', 'filename', 'file_name']);
            $name = AttachmentFormats::uploadName(mb_scrub($name !== '' ? $name : basename($path)));
            $label = $path !== '' || $name !== 'document.' ? $name : (string) __('Attachment %1', $index + 1);
            $storeIds = $row['store_ids'] ?? $row['store_id'] ?? [];
            $storeIds = is_array($storeIds) ? $storeIds : explode(',', (string) $storeIds);
            $storeIds = array_values(array_filter(array_map(static fn ($value) => is_scalar($value) ? trim((string) $value) : '', $storeIds),
                static fn (string $value): bool => $value !== ''));
            if ($storeId !== null && $storeIds && !array_intersect(['0', (string) $storeId], $storeIds)) {
                $warnings[] = (string) __('Skipped %1 because it belongs to another store view.', $label);
                continue;
            }
            foreach (self::CONDITIONS as $condition) {
                if ($this->hasValue($row[$condition] ?? null)) {
                    $warnings[] = (string) __('Skipped %1 because it has legacy attachment rules.', $label);
                    continue 2;
                }
            }
            $type = strtolower($this->string($row, ['type', 'attachment_type']));
            $type = preg_replace('/[ -]+/', '_', $type) ?? '';
            $state = $row['is_active'] ?? $row['enabled'] ?? $row['status'] ?? true;
            $enabled = is_scalar($state) && $state !== false
                && !in_array(strtolower((string) $state), ['0', 'false', 'disabled', 'inactive'], true);
            $bytes = null;
            if (in_array($type, ['', 'file', 'static', 'upload', 'custom_file'], true)) {
                $bytes = $read($path);
                if (!is_string($bytes)) {
                    $warnings[] = (string) __('Skipped %1 because the referenced local file is missing, unsafe or too large.', $label);
                    continue;
                }
                try {
                    $this->assets->validateAttachment($bytes, $name);
                } catch (LocalizedException) {
                    $warnings[] = (string) __('Skipped %1 because its file format or filename is unsupported.', $label);
                    continue;
                }
                $rule = ['type' => 'static', 'name' => '', 'enabled' => $enabled, 'filename' => $name, 'file' => hash('sha256', $bytes)];
                $key = $rule['file'] . ':' . $name;
            } elseif (preg_match('/\A(?:pdf_)?(invoice|shipment|credit_?memo)(?:_pdf)?\z/', $type, $match)
                && str_replace('_', '', $match[1]) === AttachmentRules::salesType($source)
            ) {
                $salesType = AttachmentRules::salesType($source);
                if ($name === 'document.' || !str_ends_with(strtolower($name), '.pdf')) {
                    $name = $salesType . '.pdf';
                }
                $rule = ['type' => 'sales', 'enabled' => $enabled, 'filename' => $name];
                $key = 'sales:' . $salesType . ':' . $name;
            } else {
                $warnings[] = (string) __('Skipped %1 because its attachment type does not match the selected event.', $label);
                continue;
            }
            if (isset($items[$key])) {
                if ($items[$key]['rule']['enabled'] !== $enabled) {
                    $warnings[] = (string) __('Kept %1 disabled because its duplicate attachment records disagree.', $label);
                }
                $items[$key]['rule']['enabled'] = $items[$key]['rule']['enabled'] && $enabled;
                continue;
            }
            $bytesLength = strlen($bytes ?? '');
            if (count($items) >= AttachmentRules::MAX_ITEMS || $size + $bytesLength > AttachmentFormats::MAX_MESSAGE_BYTES) {
                $warnings[] = (string) __('Skipped %1 because it exceeded the draft attachment limits.', $label);
                continue;
            }
            $size += $bytesLength;
            $items[$key] = compact('rule', 'bytes');
        }
        return ['items' => array_values($items), 'warnings' => array_values(array_unique($warnings))];
    }

    public function persist(array $items): void
    {
        foreach ($items as $item) {
            if ($item['rule']['type'] === 'static') {
                $this->assets->storeAttachment($item['bytes'], $item['rule']['filename']);
            }
        }
    }

    private function relation(string $name, int $templateId): ?array
    {
        $db = $this->resource->getConnection();
        foreach (self::RELATIONS as $relation) {
            if (str_starts_with($relation, 'aw_eta_') !== str_starts_with($name, 'aw_eta_')) {
                continue;
            }
            $table = $this->resource->getTableName($relation);
            if (!$db->isTableExists($table)) {
                continue;
            }
            $columns = array_keys($db->describeTable($table));
            $link = $this->column($columns, ['template_id', 'email_template_id']);
            if ($link !== null && in_array('attachment_id', $columns, true)) {
                return array_map('intval', $db->fetchCol($db->select()->from($table, ['attachment_id'])
                    ->where($db->quoteIdentifier($link) . ' = ?', $templateId)->limit(41))) ?: [0];
            }
        }
        return null;
    }

    private function read(string $path): ?string
    {
        $path = preg_replace('~\A(?:pub/)?media/~', '', trim($path)) ?? '';
        if (strlen($path) > 512 || !preg_match('~\A[a-z0-9_-][a-z0-9_. -]*(?:/[a-z0-9_-][a-z0-9_. -]*)*\z~i', $path)) {
            return null;
        }
        $mediaDirectory = $this->filesystem->getDirectoryRead(DirectoryList::MEDIA);
        $media = realpath($mediaDirectory->getAbsolutePath());
        if ($media === false) {
            return null;
        }
        foreach (self::ROOTS as $root) {
            $base = realpath($media . DIRECTORY_SEPARATOR . $root);
            if ($base !== $media . DIRECTORY_SEPARATOR . $root) {
                continue;
            }
            $relative = str_starts_with($path, $root . '/') ? $path : $root . '/' . $path;
            $file = realpath($media . DIRECTORY_SEPARATOR . $relative);
            if ($file !== false && str_starts_with($file, $base . DIRECTORY_SEPARATOR) && is_file($file)) {
                $bytes = @file_get_contents($file, false, null, 0, AttachmentFormats::MAX_FILE_BYTES + 1);
                if (is_string($bytes) && strlen($bytes) <= AttachmentFormats::MAX_FILE_BYTES) {
                    return $bytes;
                }
            }
        }
        return null;
    }

    private function hasValue(mixed $value): bool
    {
        return is_array($value) ? (bool) $value : !in_array(trim((string) $value), ['', '0', '[]', '{}', 'null'], true);
    }

    private function string(array $row, array $fields): string
    {
        foreach ($fields as $field) {
            $value = $row[$field] ?? null;
            if (is_scalar($value) && (string) $value !== '') {
                return (string) $value;
            }
        }
        return '';
    }

    private function column(array $columns, array $candidates): ?string
    {
        return array_values(array_intersect($candidates, $columns))[0] ?? null;
    }
}
