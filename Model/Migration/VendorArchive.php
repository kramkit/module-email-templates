<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Migration;

use Magento\Framework\Exception\LocalizedException;
use ZipArchive;

/** Bounded, read-only access to legacy export data and explicitly referenced files. */
class VendorArchive
{
    private const LIMIT = 24 * 1024 * 1024;
    private const JSON = 2 * 1024 * 1024;
    private const FILE = 4 * 1024 * 1024;
    private const ENTRIES = 128;
    private const COLLECTIONS = [
        'templates' => ['templates', 'email_templates', 'template_data', 'template'],
        'variables' => ['variables', 'template_variables', 'variable_data'],
        'attachments' => ['attachments', 'email_attachments', 'attachment_data'],
    ];

    public function read(string $path, string $origin = ''): array
    {
        $origin = strtolower(trim($origin));
        if ($origin !== '' && !preg_match('/\A[a-z0-9][a-z0-9-]{0,62}\z/', $origin)) {
            throw new LocalizedException(__('Use up to 63 letters, digits or hyphens for the archive origin.'));
        }
        $zip = new ZipArchive();
        if (
            !is_file($path) || !is_readable($path) || filesize($path) > self::LIMIT
        ) {
            throw new LocalizedException(__('Choose a valid legacy ZIP up to 24 MB.'));
        }
        $digest = hash_file('sha256', $path);
        if (!is_string($digest) || $zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new LocalizedException(__('Choose a valid legacy ZIP up to 24 MB.'));
        }
        try {
            $members = $this->members($zip);
        } finally {
            $zip->close();
        }

        $records = array_fill_keys(array_keys(self::COLLECTIONS), []);
        $files = $warnings = [];
        foreach ($members as $name => $bytes) {
            if (!str_ends_with(strtolower($name), '.json')) {
                if (preg_match('/\.(?:png|jpe?g|gif|webp|pdf|txt|csv)\z/i', $name)) {
                    $files[$name] = $bytes;
                } else {
                    $warnings[] = (string) __('Skipped unsupported archive member %1.', $name);
                }
                continue;
            }
            try {
                $data = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $warnings[] = (string) __('Skipped invalid JSON member %1.', $name);
                continue;
            }
            if (!is_array($data)) {
                $warnings[] = (string) __('Skipped unsupported JSON member %1.', $name);
                continue;
            }
            if (is_string($data['format'] ?? null) && str_starts_with($data['format'], 'kramkit-email-package/')) {
                throw new LocalizedException(__('Open this package with Import design.'));
            }
            if (!$this->collect($data, $name, $records, $warnings)) {
                $warnings[] = (string) __('Skipped unrecognized JSON member %1.', $name);
            }
        }

        $templates = $identities = $codes = [];
        foreach ($records['templates'] as $record) {
            $row = $this->template($record);
            if ($row === null) {
                $warnings[] = (string) __('Skipped a template record without a usable name and body.');
                continue;
            }
            $identifier = $row['template_id'] ?: $row['template_code'];
            $namespace = $origin ?: ($this->value($record, ['origin', 'origin_store', 'store_code']) ?: 'legacy');
            $namespace .= ':' . $this->value($record, ['template_store', 'store_code', 'store_id']);
            $key = hash('sha256', $namespace . "\0" . (string) $identifier);
            if (isset($templates[$key])) {
                throw new LocalizedException(__('The archive contains duplicate template identities. Export each template once.'));
            }
            if (count($templates) >= 60) {
                throw new LocalizedException(__('Use up to 60 templates in each migration ZIP.'));
            }
            $templates[$key] = [
                'row' => $row,
                'variables' => $this->nested($record, 'variables', $warnings),
                'attachments' => $this->nested($record, 'attachments', $warnings),
            ];
            $identities[$identifier][] = $key;
            $codes[$row['template_code']][] = $key;
        }
        if (!$templates) {
            throw new LocalizedException(__('No supported email template records were found in this ZIP.'));
        }
        foreach (['variables', 'attachments'] as $kind) {
            foreach ($records[$kind] as $record) {
                foreach ($this->associated($record, $identities, $codes, $templates, $warnings) as $key) {
                    $templates[$key][$kind][] = $record;
                }
            }
        }

        $current = hash_file('sha256', $path);
        if (!is_string($current) || !hash_equals($digest, $current)) {
            throw new LocalizedException(__('The archive changed while it was being read. Upload it again.'));
        }
        $warnings = array_values(array_unique($warnings));
        return compact('templates', 'files', 'warnings', 'digest');
    }

    /** Resolve explicit paths without extracting members or contacting the original host. */
    public function asset(array $files, string $reference, bool $attachment = false): ?string
    {
        $reference = trim($reference);
        if (str_starts_with($reference, 'https://') || str_starts_with($reference, 'http://')) {
            $reference = (string) parse_url($reference, PHP_URL_PATH);
            $offset = strpos($reference, '/media/');
            if ($offset === false) {
                return null;
            }
            $reference = rawurldecode(substr($reference, $offset + 7));
        }
        $reference = preg_replace('~\A/?(?:pub/)?media/~', '', $reference) ?? '';
        if (!$this->validPath($reference)) {
            return null;
        }
        $exact = $matches = [];
        foreach ($files as $path => $bytes) {
            $relative = preg_replace('~\A(?:pub/)?media/~', '', $path) ?? '';
            $isAttachment = (bool) preg_match('~(?:\A|/)(?:attachments?|files)(?:/|\z)~i', $relative);
            if (($relative === $reference || $path === $reference) && ($attachment || !$isAttachment)) {
                $exact[] = $bytes;
                continue;
            }
            if ($isAttachment === $attachment && str_ends_with($relative, '/' . $reference)) {
                $matches[] = $bytes;
            }
        }
        $matches = $exact ?: $matches;
        return count($matches) === 1 ? $matches[0] : null;
    }

    private function members(ZipArchive $zip): array
    {
        if ($zip->numFiles < 1 || $zip->numFiles > self::ENTRIES) {
            throw new LocalizedException(__('Use between one and 128 entries in the migration ZIP.'));
        }
        $members = $seen = [];
        $total = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->statIndex($index);
            $raw = $entry['name'] ?? '';
            $folder = str_ends_with($raw, '/');
            $name = $folder ? substr($raw, 0, -1) : $raw;
            $size = $entry['size'] ?? 0;
            $total += $size;
            $limit = str_ends_with(strtolower($name), '.json') ? self::JSON : self::FILE;
            if (
                !$this->validPath($name) || isset($seen[strtolower($name)]) || ($entry['encryption_method'] ?? 0) !== 0
                || $size < 0 || $size > $limit || $total > self::LIMIT
                || !$zip->getExternalAttributesIndex($index, $os, $attributes)
                || ($os === ZipArchive::OPSYS_UNIX
                    && !in_array(($attributes >> 16) & 0170000, [0, $folder ? 0040000 : 0100000], true))
            ) {
                throw new LocalizedException(__('The ZIP has an invalid, duplicate, linked, oversized or encrypted entry.'));
            }
            $seen[strtolower($name)] = true;
            if ($folder) {
                continue;
            }
            $bytes = $zip->getFromIndex($index, $size + 1);
            if ($bytes === false || strlen($bytes) !== $size) {
                throw new LocalizedException(__('The ZIP contains a damaged file.'));
            }
            $members[$name] = $bytes;
        }
        return $members;
    }

    private function validPath(string $path): bool
    {
        return strlen($path) <= 300 && (bool) preg_match(
            '~\A[\p{L}\p{M}\p{N}_-][\p{L}\p{M}\p{N}_. -]*(?:/[\p{L}\p{M}\p{N}_-][\p{L}\p{M}\p{N}_. -]*)*\z~u',
            $path
        );
    }

    private function collect(array $data, string $filename, array &$records, array &$warnings): bool
    {
        if ($this->template($data) !== null) {
            $records['templates'][] = $data;
            return true;
        }
        $found = false;
        foreach (self::COLLECTIONS as $type => $aliases) {
            foreach ($aliases as $alias) {
                if (isset($data[$alias]) && is_array($data[$alias])) {
                    array_push($records[$type], ...$this->rows($data[$alias], $type, $warnings));
                    $found = true;
                }
            }
        }
        if ($found) {
            return true;
        }
        if (isset($data['data']) && is_array($data['data'])) {
            return $this->collect($data['data'], $filename, $records, $warnings);
        }
        $type = match (true) {
            (bool) preg_match('/var/i', basename($filename)) => 'variables',
            (bool) preg_match('/attach/i', basename($filename)) => 'attachments',
            (bool) preg_match('/template/i', basename($filename)) => 'templates',
            default => '',
        };
        if ($type === '') {
            return false;
        }
        array_push($records[$type], ...$this->rows($data, $type, $warnings));
        return true;
    }

    private function rows(array $data, string $type, array &$warnings): array
    {
        $fields = match ($type) {
            'templates' => ['template_text', 'body', 'html', 'content'],
            'variables' => ['code', 'variable_code', 'var_code', 'variable', 'name'],
            'attachments' => ['file_path', 'path', 'file', 'filename', 'file_name', 'type', 'attachment_type'],
        };
        $variableFields = ['plain_value', 'value', 'variable_value', 'var_value', 'text', 'html_value', 'provider', 'is_dynamic'];
        if ($this->value($data, $fields) !== '' && ($type !== 'variables' || array_intersect($variableFields, array_keys($data)))) {
            return [$data];
        }

        $rows = [];
        $keyed = !array_is_list($data);
        foreach ($data as $index => $record) {
            if ($type === 'variables' && is_string($index) && is_scalar($record)) {
                $rows[] = ['code' => $index, 'value' => $record];
                continue;
            }
            if (!is_array($record)) {
                $warnings[] = (string) __('Skipped an unsupported record in a legacy archive collection.');
                continue;
            }
            if ($keyed && $type === 'templates') {
                if (ctype_digit((string) $index) && $this->value($record, ['template_id', 'id']) === '') {
                    $record['template_id'] = $index;
                } elseif (is_string($index) && $this->value($record, ['template_code', 'name', 'code']) === '') {
                    $record['template_code'] = $index;
                }
            }
            if ($type === 'variables' && is_string($index) && $this->value($record, $fields) === '') {
                $record['code'] = $index;
            }
            $rows[] = $record;
        }
        return $rows;
    }

    private function template(array $record): ?array
    {
        $name = $this->value($record, ['template_code', 'name', 'code']);
        $body = $this->value($record, ['template_text', 'body', 'html', 'content']);
        if ($name === '' || $body === '' || strlen($name) > 1024 || strlen($body) > 65535) {
            return null;
        }
        return [
            'template_id' => (int) $this->value($record, ['template_id', 'id']),
            'template_code' => $name,
            'template_text' => $body,
            'template_type' => (int) ($this->value($record, ['template_type']) ?: 2),
            'template_subject' => $this->value($record, ['template_subject', 'subject']),
            'template_styles' => $this->value($record, ['template_styles', 'styles', 'css']),
            'orig_template_code' => $this->value($record, ['orig_template_code', 'source', 'event', 'config_path']),
            'archived_store_id' => (int) $this->value($record, ['template_store', 'store_id']),
        ];
    }

    private function nested(array $template, string $kind, array &$warnings): array
    {
        $nested = $template[$kind] ?? [];
        if (!is_array($nested)) {
            $warnings[] = (string) __('Skipped an unsupported record in a legacy archive collection.');
            return [];
        }
        return $this->rows($nested, $kind, $warnings);
    }

    private function associated(array $row, array $identities, array $codes, array $templates, array &$warnings): array
    {
        $targets = $row['template_ids'] ?? $row['email_template_ids'] ?? $row['template_id'] ?? $row['email_template_id'] ?? null;
        $index = $identities;
        $byCode = $targets === null;
        if ($byCode) {
            $targets = [$this->value($row, ['template_code'])];
            $index = $codes;
        } elseif (is_string($targets)) {
            $list = trim($targets);
            $targets = str_starts_with($list, '[') ? json_decode($list, true, 4) : explode(',', $list);
            if (!is_array($targets)) {
                $warnings[] = (string) __('Skipped a legacy archive record with invalid template associations.');
                return [];
            }
        }

        $result = [];
        $claimedCode = $this->value($row, ['template_code']);
        if ($targets === [] || ($byCode && $claimedCode === '')) {
            $warnings[] = (string) __('Skipped a separate variable or attachment with no template reference.');
            return [];
        }
        foreach (is_array($targets) ? $targets : [$targets] as $target) {
            if (!is_scalar($target) || (string) $target === '') {
                continue;
            }
            $reference = $byCode ? (string) $target : trim((string) $target);
            $matches = $index[$reference] ?? [];
            if (count($matches) > 1) {
                $scope = $this->value($row, ['store_id']);
                $matches = ctype_digit($scope) && (int) $scope > 0
                    ? array_filter($matches, static fn (string $key): bool =>
                        $templates[$key]['row']['archived_store_id'] === (int) $scope)
                    : [];
                if (count($matches) !== 1) {
                    $warnings[] = (string) __('Skipped a legacy archive association that matches multiple templates. Use a unique template ID or include the source store ID.');
                    continue;
                }
            }
            if (!$matches) {
                continue;
            }
            $key = reset($matches);
            if (!$byCode && $claimedCode !== '' && $templates[$key]['row']['template_code'] !== $claimedCode) {
                $warnings[] = (string) __('Skipped a legacy archive association because the template ID and code disagree.');
                continue;
            }
            $result[$key] = true;
        }
        return array_keys($result);
    }

    private function value(array $input, array $fields): string
    {
        foreach ($fields as $field) {
            if (isset($input[$field]) && is_scalar($input[$field]) && (string) $input[$field] !== '') {
                return (string) $input[$field];
            }
        }
        return '';
    }
}
