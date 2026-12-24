<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Migration;

use KramKit\EmailTemplates\Model\Composition;
use KramKit\EmailTemplates\Model\Library;
use KramKit\EmailTemplates\Model\Workspace;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class Importer
{
    private const TABLE = 'kramkit_email_migration';
    private const ARCHIVES = 'kramkit_email_archive_migration';
    private const DESIGN = 'kramkit_email_design';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly LegacyTemplates $legacy,
        private readonly LegacyAttachments $attachments,
        private readonly Library $library,
        private readonly StoreManagerInterface $stores,
        private readonly Converter $converter,
        private readonly Composition $composition,
        private readonly Workspace $workspace,
        private readonly VendorArchive $archive,
        private readonly MigrationMedia $media,
        private readonly OriginalPreview $original
    ) {
    }

    public function scan(int $storeId): array
    {
        $this->checkStore($storeId);
        return $this->legacy->scan($storeId, $this->library->all());
    }

    public function preview(int $id, int $storeId, string $source = ''): array
    {
        $this->checkStore($storeId);
        return $this->editablePreview($this->prepare($this->legacy->get($id), $storeId, $source));
    }

    public function review(int $id, int $storeId, string $source = '', bool $refresh = false): array
    {
        $this->checkStore($storeId);
        $prepared = $this->prepare($this->legacy->get($id), $storeId, $source);
        return $this->comparison($prepared, $this->status($prepared, $id, $refresh));
    }

    public function plan(int $id, int $storeId, string $source = '', bool $refresh = false): array
    {
        $this->checkStore($storeId);
        return $this->status($this->prepare($this->legacy->get($id), $storeId, $source), $id, $refresh);
    }

    /** Convert and render source data without storing drafts, assets or migration ledger entries. */
    public function verify(int $id, int $storeId, string $source = ''): array
    {
        $this->checkStore($storeId);
        return $this->verification($this->prepare($this->legacy->get($id), $storeId, $source));
    }

    public function import(int $id, int $storeId, string $source, int $author, bool $refresh = false): array
    {
        $this->checkStore($storeId);
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            // Serialize migration attempts for the same original, including first imports.
            $original = $this->legacy->get($id, true);
            $result = $this->save($this->prepare($original, $storeId, $source), $id, $author, $refresh);
            $db->commit();
        } catch (\Throwable $exception) {
            $db->rollBack();
            throw $exception;
        }

        return $result;
    }

    public function archiveScan(string $path, int $storeId, string $origin = ''): array
    {
        $this->checkStore($storeId);
        $archive = $this->archive->read($path, $origin);
        $events = $this->library->all();
        $items = [];
        foreach ($archive['templates'] as $key => $record) {
            // Exported numeric IDs do not refer to rows in this Magento installation.
            $items[] = $this->legacy->summary($record['row'], $storeId, $events, []) + ['key' => $key];
        }
        return ['digest' => $archive['digest'], 'items' => $items, 'warnings' => $archive['warnings']];
    }

    public function archivePreview(
        string $path,
        string $digest,
        string $key,
        int $storeId,
        string $source = '',
        bool $refresh = false,
        string $origin = ''
    ): array {
        $prepared = $this->archiveSource($path, $digest, $key, $storeId, $source, $origin);
        return $this->comparison($prepared, $this->status($prepared, $key, $refresh));
    }

    public function archivePlan(
        string $path,
        string $digest,
        string $key,
        int $storeId,
        string $source = '',
        bool $refresh = false,
        string $origin = ''
    ): array {
        return $this->status($this->archiveSource($path, $digest, $key, $storeId, $source, $origin), $key, $refresh);
    }

    public function archiveVerify(
        string $path, string $digest, string $key, int $storeId, string $source = '', string $origin = ''
    ): array {
        return $this->verification($this->archiveSource($path, $digest, $key, $storeId, $source, $origin));
    }

    public function archiveImport(
        string $path,
        string $digest,
        string $key,
        int $storeId,
        string $source,
        int $author,
        bool $refresh = false,
        string $origin = ''
    ): array {
        $prepared = $this->archiveSource($path, $digest, $key, $storeId, $source, $origin);
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            $event = $prepared['document']['source'];
            $table = $this->resource->getTableName(self::ARCHIVES);
            // Reserve the identity before inspecting the destination draft.
            $db->insertOnDuplicate($table, [
                'origin_key' => $key, 'source' => $event, 'store_id' => $storeId,
            ], ['origin_key']);
            $result = $this->save($prepared, $key, $author, $refresh);
            $db->commit();
        } catch (\Throwable $exception) {
            $db->rollBack();
            throw $exception;
        }

        return $result;
    }

    private function archiveSource(
        string $path, string $digest, string $key, int $storeId, string $source, string $origin
    ): array {
        $this->checkStore($storeId);
        $archive = $this->archive->read($path, $origin);
        $record = $archive['templates'][$key] ?? null;
        if ($record === null || !hash_equals($archive['digest'], $digest)) {
            throw new LocalizedException(__('The archive or template selection changed. Review it again.'));
        }
        $events = $this->library->all();
        $summary = $this->legacy->summary($record['row'], $storeId, $events, []);
        $source = $this->source($summary, $source, $events);
        $originStore = (int) ($record['row']['archived_store_id'] ?? 0);
        $variables = $this->legacy->variableValues($record['variables'], $originStore);
        $attachments = $this->attachments->fromRecords($record['attachments'],
            fn (string $file): ?string => $this->archive->asset($archive['files'], $file, true), $source, $originStore);
        $prepared = $this->convert($record['row'], $storeId, $source, $events[$source], $summary,
            $variables, $attachments, fn (string $file): ?string => $this->archive->asset($archive['files'], $file));
        $prepared['warnings'] = array_values(array_unique([...$archive['warnings'], ...$prepared['warnings']]));
        return $prepared;
    }

    private function prepare(array $row, int $storeId, string $source): array
    {
        $events = $this->library->all();
        $summary = $this->legacy->summary($row, $storeId, $events);
        $source = $this->source($summary, $source, $events);
        return $this->convert($row, $storeId, $source, $events[$source], $summary,
            $this->legacy->variables((int) $row['template_id'], $storeId), $this->attachments->identify($row, $storeId, $source));
    }

    private function source(array $summary, string $source, array $events): string
    {
        $source = $source !== '' ? $source : $summary['source'];
        if (!isset($events[$source])) {
            throw new LocalizedException(__('Choose a supported destination event for this template.'));
        }
        return $source;
    }

    private function convert(
        array $row, int $storeId, string $source, array $event, array $summary,
        array $variables, array $attachments, ?callable $readArchive = null
    ): array {
        $native = null;
        if (($row['orig_template_code'] ?? '') === $source && (int)($row['template_type'] ?? 2) === 2
            && !$variables['values'] && empty($event['fragment'])) {
            $native = $this->library->load($source, $storeId);
        }
        $converted = $this->converter->convert(
            $row, $event, $source, $storeId, $variables['values'], $readArchive !== null, $native
        );
        $input = $converted['document'];
        $media = $this->media->prepare($input['design']['blocks'], $readArchive);
        $input['design']['blocks'] = $media['blocks'];
        $input['mail']['attachments'] = array_column($attachments['items'], 'rule');
        $warnings = array_merge(
            $summary['warnings'], $variables['warnings'], $converted['warnings'], $attachments['warnings'], $media['warnings']
        );
        if ($summary['source'] !== '' && $summary['source'] !== $source) {
            $warnings[] = (string) __('The selected event overrides the inferred mapping. Check the recipient, variables and required actions.');
        }
        return [
            'document' => $this->composition->normalize($input, false),
            'warnings' => array_values(array_unique($warnings)),
            'items' => $attachments['items'],
            'images' => $media['images'],
            'original' => $row,
        ];
    }

    private function editablePreview(array $prepared): array
    {
        $preview = $prepared['document'];
        // Preview content can be rendered before the attachment bytes have been stored.
        $preview['mail']['attachments'] = [];
        return [
            'document' => $preview,
            'warnings' => $this->reviewWarnings($prepared),
            'attachments' => array_map(static fn (array $item): array => [
                'filename' => $item['rule']['filename'], 'enabled' => $item['rule']['enabled'],
            ], $prepared['items']),
            'images' => count($prepared['images']),
        ];
    }

    private function verification(array $prepared): array
    {
        $preview = $this->editablePreview($prepared);
        // Entity zero selects synthetic event data. Pending attachment bytes are never persisted.
        try {
            $rendered = $this->composition->preview($preview['document'], 0);
        } catch (\Throwable) {
            // Rendering errors can contain private source copy; retain other audit findings without echoing them.
            $rendered = ['warnings' => [(string) __('The converted draft could not be rendered. Review its event, destination theme and variables in Email Studio.')]];
        }
        $warnings = array_values(array_unique([...$prepared['warnings'], ...($rendered['warnings'] ?? [])]));
        foreach ($prepared['document']['design']['blocks'] as $block) {
            if ($block['type'] === 'image' && (
                ($block['src'] ?? '') === '@logo' || str_starts_with($block['src'] ?? '', 'https://')
            )) {
                $warnings[] = (string) __('Logo or external image availability requires manual review; verification does not fetch remote images.');
                break;
            }
        }
        if (preg_match('/\{\{|\[\[[^\]]+\]\]/', ($rendered['html'] ?? '') . ($rendered['subject'] ?? ''))) {
            $warnings[] = (string) __('The converted preview contains unresolved placeholders. Review its event mapping and source variables.');
        }
        return [
            'id' => 0,
            'source' => $prepared['document']['source'],
            'status' => $warnings ? 'review-required' : 'verified',
            'warnings' => array_values(array_unique($warnings)),
            'attachments' => count($prepared['items']),
            'images' => count($prepared['images']),
        ];
    }

    private function comparison(array $prepared, array $plan): array
    {
        $preview = $this->editablePreview($prepared);
        return $preview + [
            'plan' => $plan,
            'before' => $this->original->render($prepared['original']),
            'after' => $this->composition->preview($preview['document']),
        ];
    }

    private function checkStore(int $storeId): void
    {
        if ($storeId < 1 || !isset($this->stores->getStores()[$storeId])) {
            throw new LocalizedException(__('Choose an existing storefront store view.'));
        }
    }

    private function destination(int|string $origin, array $input): array
    {
        return is_int($origin)
            ? [self::TABLE, ['legacy_template_id' => $origin, 'store_id' => $input['store_id'], 'source' => $input['source']]]
            : [self::ARCHIVES, ['origin_key' => $origin, 'store_id' => $input['store_id'], 'source' => $input['source']]];
    }

    private function previous(int|string $origin, array $input, bool $lock): array
    {
        [$ledger, $where] = $this->destination($origin, $input);
        $db = $this->resource->getConnection();
        $query = $db->select()->from(['migration' => $this->resource->getTableName($ledger)], ['imported_version'])
            ->join(
                ['design' => $this->resource->getTableName(self::DESIGN)],
                'design.design_id = migration.design_id',
                ['design_id', 'version', 'template_id', 'published', 'assignment', 'deleted_at', 'workflow', 'name', 'document']
            );
        foreach ($where as $column => $value) {
            $query->where('migration.' . $column . ' = ?', $value);
        }
        return $db->fetchRow($lock ? $query->forUpdate() : $query) ?: [];
    }

    private function save(array $prepared, int|string $origin, int $author, bool $refresh): array
    {
        $input = $prepared['document'];
        $existing = $this->previous($origin, $input, true);
        $result = $this->result($prepared, $existing, $refresh);
        if (!in_array($result['status'], ['create', 'refresh'], true)) {
            return $result;
        }
        $this->media->persist($prepared['images']);
        $this->attachments->persist($prepared['items']);
        if ($existing) {
            $input += ['id' => (int) $existing['design_id'], 'version' => (int) $existing['version']];
        }
        $saved = $this->workspace->change('save', [$input], $author, response: 'ids');
        [$ledger, $identity] = $this->destination($origin, $input);
        $db = $this->resource->getConnection();
        $db->insertOnDuplicate($this->resource->getTableName($ledger), $identity + [
            'design_id' => (int) $saved['ids'][0],
            'imported_version' => (int) ($input['version'] ?? 0) + 1,
        ], ['design_id', 'imported_version']);
        $result['id'] = (int) $saved['ids'][0];
        $result['status'] = $existing ? 'refreshed' : 'created';
        return $result;
    }

    private function status(array $prepared, int|string $origin, bool $refresh): array
    {
        return $this->result($prepared, $this->previous($origin, $prepared['document'], false), $refresh);
    }

    private function result(array $prepared, array $existing, bool $refresh): array
    {
        $warnings = $this->reviewWarnings($prepared);
        $input = $prepared['document'];
        $status = 'create';
        $deleted = ($existing['deleted_at'] ?? null) !== null;
        if ($existing) {
            $status = 'skipped';
            if ($deleted) {
                $status = 'protected';
                $warnings[] = (string) __('The imported draft is in the trash. Recover it in Email Studio before opening it.');
            } elseif ($refresh) {
                if (
                    (int) $existing['version'] !== (int) $existing['imported_version']
                    || $existing['template_id'] !== null || $existing['published'] !== null || $existing['assignment'] !== null
                    || $existing['workflow'] !== 'draft'
                ) {
                    $status = 'protected';
                    $warnings[] = (string) __('The imported draft was edited, published, assigned or entered review. Its content was preserved.');
                } else {
                    $prior = json_decode($existing['document'], true, 56, JSON_THROW_ON_ERROR);
                    $status = $existing['name'] === $input['name']
                        && ($prior['design'] ?? []) === $input['design'] && ($prior['mail'] ?? []) === $input['mail']
                        ? 'unchanged' : 'refresh';
                }
            }
        }
        return [
            'id' => (int) ($existing['design_id'] ?? 0),
            'source' => $input['source'],
            'status' => $status,
            'deleted' => $deleted,
            'warnings' => $warnings,
            'attachments' => count($prepared['items']),
            'images' => count($prepared['images']),
        ];
    }

    private function reviewWarnings(array $prepared): array
    {
        $warnings = $prepared['warnings'];
        if ($prepared['items']) {
            $warnings[] = (string) __('Review %1 matched attachment(s) before publishing.', count($prepared['items']));
        }
        return $warnings;
    }
}
