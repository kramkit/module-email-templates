<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Studio;

use KramKit\EmailTemplates\Model\Composition;
use KramKit\EmailTemplates\Model\Mail\AttachmentRules;
use KramKit\EmailTemplates\Model\Workspace;
use Magento\Framework\Exception\LocalizedException;

/** Load all rules from saved designs. Clients send selections, never file paths. */
class FileMatrix
{
    public function __construct(private readonly Workspace $workspace, private readonly Composition $composer)
    {
    }

    private function read(array $item): array
    {
        $doc = $this->workspace->get((int)($item['id'] ?? 0))['document'];
        if (($item['version'] ?? 0) !== $doc['version'] || $doc['workflow'] === 'scheduled') {
            throw new LocalizedException(__('Refresh the matrix or cancel scheduled publication before editing.'));
        }
        return $doc;
    }

    public static function merge(array $old, array $new, string $mode): array
    {
        if (!in_array($mode, ['add', 'merge', 'remove', 'replace'], true) || !$new) {
            throw new LocalizedException(__('Choose files and an attachment action.'));
        }
        if ($mode === 'replace') {
            return array_values($new);
        }
        $key = static fn($f) => $f['type'] === 'sales' ? 'sales'
            : (isset($f['asset_id']) ? 'shared-' . $f['asset_id'] : 'file-' . $f['file']);
        foreach ($new as $file) {
            $matches = array_keys(array_filter($old, static fn($current) => $key($current) === $key($file)));
            if ($mode === 'remove') {
                foreach ($matches as $i) {
                    unset($old[$i]);
                }
            } elseif (!$matches) {
                $old[] = $file;
            } elseif ($mode === 'merge') {
                if (count($matches) !== 1) {
                    throw new LocalizedException(__('Several rules match the same file. Review these rules individually.'));
                }
                $old[$matches[0]] = $file;
            }
        }
        return array_values($old);
    }

    public function run(array $input, int $author, bool $apply): array
    {
        $base = $this->read($input['source'] ?? []);
        $source = $this->composer->normalize($base, false)['mail']['attachments'];
        $indexes = $input['files'] ?? [];
        $targets = $input['targets'] ?? [];
        if (!$indexes || !is_array($indexes) || !array_is_list($indexes) || count($indexes) > 8
            || !$targets || !is_array($targets) || !array_is_list($targets) || count($targets) > 60) {
            throw new LocalizedException(__('Choose at least one file and between one and 60 designs.'));
        }
        $rules = [];
        foreach ($indexes as $index) {
            if (!is_int($index) || !isset($source[$index]) || isset($rules[$index])) {
                throw new LocalizedException(__('Review the file selection.'));
            }
            $rules[$index] = $source[$index];
        }
        $plans = $changes = [];
        foreach ($targets as $target) {
            $doc = $this->read($target);
            if ($doc['id'] === $base['id'] || isset($plans[$doc['id']])) {
                throw new LocalizedException(__('Select distinct destination designs.'));
            }
            if (in_array('sales', array_column($rules, 'type'), true)
                && AttachmentRules::salesType($doc['source']) !== AttachmentRules::salesType($base['source'])) {
                throw new LocalizedException(__('Use matching sales document types for automatic PDFs.'));
            }
            $old = $this->composer->normalize($doc, false)['mail']['attachments'];
            $next = self::merge($old, $rules, $input['mode'] ?? '');
            $doc['mail']['attachments'] = $next;
            $this->composer->normalize($doc);
            $plans[$doc['id']] = ['name' => $doc['name'], 'id' => $doc['id'], 'before' => array_column($old, 'filename'),
                'after' => array_column($next, 'filename'), 'changed' => $next !== $old];
            if ($next !== $old) {
                $changes[] = $doc;
            }
        }
        if (!$apply) {
            return array_values($plans);
        }
        return $changes ? $this->workspace->change('save', $changes, $author) : ['ids' => [], 'list' => $this->workspace->listing()];
    }
}
