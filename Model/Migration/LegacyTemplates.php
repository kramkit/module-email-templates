<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Migration;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;

class LegacyTemplates
{
    private const FLAGS = [
        'is_aw_eta_email', 'is_mt_email', 'is_mt_template', 'is_mteditor', 'is_mtemail', 'is_mt_email_template', 'is_magetrend_email',
    ];
    private const SOURCES = ['orig_template_code', 'aw_eta_template_code', 'mt_template_code', 'mt_email_template', 'mt_template'];
    private const STORE_FIELDS = ['aw_eta_store_id', 'mt_store_id', 'mt_email_store_id', 'store_id'];
    private const VARIABLES = [
        'aw_eta_variable', 'aw_eta_variables', 'aw_eta_template_variable', 'aw_eta_email_variable',
        'mt_email_variable', 'mt_email_variables', 'mtemail_variable', 'mtemail_variables',
        'mteditor_variable', 'magetrend_email_variable',
    ];
    private const MARKERS = [
        '{{aw_eta_var ', 'handle="aw_eta_', "handle='aw_eta_", 'data-aw-eta=', 'data-aweta=',
        '{{mtvar ', '{{mt_var ', 'handle="mt_email_', "handle='mt_email_", 'handle="mteditor_', "handle='mteditor_",
        'handle="mtemail_', "handle='mtemail_", '<!-- mteditor', 'data-mt-editor=', 'data-mt-block=', 'data-mteditor=',
    ];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $config
    ) {
    }

    public function scan(int $storeId, array $events): array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('email_template');
        $columns = array_keys($db->describeTable($table));
        $meta = array_intersect([...self::FLAGS, ...self::SOURCES, ...self::STORE_FIELDS], $columns);
        $query = $db->select()->from($table, array_merge(['template_id', 'template_code'], $meta));
        foreach (array_intersect(self::FLAGS, $columns) as $flag) {
            $query->orWhere($db->quoteIdentifier($flag) . ' = ?', 1);
        }
        foreach (self::MARKERS as $marker) {
            $query->orWhere('LOWER(template_text) LIKE ?', '%' . strtr($marker, ['_' => '\\_', '%' => '\\%']) . '%');
        }

        $configured = $this->configured($storeId, $events);
        $results = [];
        foreach ($db->fetchAll($query->order('template_id ASC')) as $row) {
            if ($this->belongsToStore($row, $storeId) || isset($configured[(int) $row['template_id']])) {
                $results[] = $this->summary($row, $storeId, $events, $configured);
            }
        }
        return $results;
    }

    public function get(int $id, bool $lock = false): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName('email_template'))->where('template_id = ?', $id);
        $row = $id > 0 ? $db->fetchRow($lock ? $query->forUpdate() : $query) : false;
        if (!$row) {
            throw new LocalizedException(__('The legacy email template ID does not exist.'));
        }
        return $row;
    }

    public function summary(array $row, int $storeId, array $events, ?array $configured = null): array
    {
        $id = (int) $row['template_id'];
        $configured ??= $this->configured($storeId, $events);
        $sources = $configured[$id] ?? [];
        $fromCode = [];
        foreach (self::SOURCES as $column) {
            $code = trim((string) ($row[$column] ?? ''));
            $unprefixed = preg_replace('/\A(?:aw_eta|mt_email|mtemail|magetrend)_/', '', $code);
            foreach ($events as $key => $event) {
                if ($code === $key || $unprefixed === $key || $code === $event['path']) {
                    $fromCode[] = $key;
                }
            }
        }
        $fromCode = array_values(array_unique($fromCode));
        $candidates = array_values(array_unique(array_merge($sources, $fromCode)));
        if ($sources === []) {
            $sources = $fromCode;
        }
        $warnings = [];
        if (count($sources) > 1) {
            $warnings[] = (string) __('This template has multiple possible events. Choose the destination event explicitly.');
        } elseif ($sources === []) {
            $warnings[] = (string) __('No supported event could be inferred. Choose the destination event explicitly.');
        }
        if ($fromCode && array_diff($fromCode, $sources)) {
            $warnings[] = (string) __('The original template event differs from the active store configuration. Verify the destination.');
        }
        if (!$this->belongsToStore($row, $storeId)) {
            $warnings[] = (string) __('The original template is marked for another store view. Check its language and store data.');
        }
        $name = preg_replace('/[\p{Cc}<>\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', mb_scrub((string) $row['template_code'])) ?? '';

        return [
            'id' => $id,
            'name' => mb_substr(trim($name), 0, 150),
            'source' => count($sources) === 1 ? reset($sources) : '',
            'sources' => $candidates,
            'store_id' => $storeId,
            'origin' => !empty($row['is_aw_eta_email']) ? 'Aheadworks' : 'Magento',
            'warnings' => $warnings,
        ];
    }

    public function variables(int $templateId, int $storeId): array
    {
        $db = $this->resource->getConnection();
        $rows = [];
        $warnings = [];
        foreach (self::VARIABLES as $name) {
            $table = $this->resource->getTableName($name);
            if (!$db->isTableExists($table)) {
                continue;
            }
            $columns = array_keys($db->describeTable($table));
            $link = $this->column($columns, ['template_id', 'email_template_id']);
            $code = $this->column($columns, ['variable_code', 'var_code', 'code', 'variable', 'name']);
            $value = $this->column($columns, ['plain_value', 'value', 'variable_value', 'var_value', 'text', 'html_value']);
            if ($link === null || $code === null || $value === null) {
                $warnings[] = (string) __('A legacy variable table has an unsupported layout. Review custom variables manually.');
                continue;
            }
            $select = $db->select()->from($table, ['code' => $code, 'value' => $value])
                ->where($db->quoteIdentifier($link) . ' = ?', $templateId)
                ->limit(101);
            if (in_array('store_id', $columns, true)) {
                $select->columns('store_id')->where('(store_id IS NULL OR store_id IN (?))', [0, $storeId])
                    ->order('store_id ASC');
            }
            $select->columns(array_values(array_intersect(['provider', 'is_dynamic'], $columns)));
            $select->order([$code, $value]);
            $matches = $db->fetchAll($select);
            if (count($matches) > 100) {
                $warnings[] = (string) __('Some legacy variables exceeded the migration limit.');
            }
            array_push($rows, ...array_slice($matches, 0, 100));
        }
        $normalized = $this->variableValues($rows, $storeId);
        $normalized['warnings'] = array_values(array_unique([...$warnings, ...$normalized['warnings']]));
        return $normalized;
    }

    public function variableValues(array $rows, ?int $storeId = null): array
    {
        $values = $scoped = $warnings = [];
        if (count($rows) > 200) {
            $warnings[] = (string) __('Skipped variable rows beyond the 200-row limit.');
        }
        foreach (array_slice($rows, 0, 200) as $row) {
            $scope = (int) ($row['store_id'] ?? 0);
            if ($storeId !== null && !in_array($scope, [0, $storeId], true)) {
                $warnings[] = (string) __('Skipped variable rows assigned to another source store.');
                continue;
            }
            $code = $row['code'] ?? $row['variable_code'] ?? $row['var_code'] ?? $row['variable'] ?? $row['name'] ?? '';
            $value = $row['plain_value'] ?? $row['value'] ?? $row['variable_value'] ?? $row['var_value']
                ?? $row['text'] ?? $row['html_value'] ?? null;
            if (!is_string($code) || !preg_match('/\A[a-zA-Z0-9._-]{1,128}\z/', $code)) {
                $warnings[] = (string) __('Skipped an unsupported variable record.');
                continue;
            }
            if (!empty($row['provider']) || !empty($row['is_dynamic'])) {
                $warnings[] = (string) __('Skipped a variable that requires its original value provider.');
                $value = null;
            } elseif (is_scalar($value) && strlen((string) $value) <= 4000) {
                $value = mb_scrub((string) $value, 'UTF-8');
            } else {
                $warnings[] = (string) __('Skipped an unsupported variable record.');
                $value = null;
            }
            $definitions = $scoped[$code] ?? [];
            if (array_key_exists($scope, $definitions) && $definitions[$scope] !== $value) {
                $warnings[] = (string) __('Skipped variable %1 because its source values conflict in the same store view.', $code);
                $value = null;
            }
            $scoped[$code][$scope] = $value;
        }
        foreach ($scoped as $code => $definitions) {
            $value = $definitions[max(array_keys($definitions))];
            if ($value !== null) {
                $values[$code] = $value;
            }
        }
        return ['values' => $values, 'warnings' => array_values(array_unique($warnings))];
    }

    private function configured(int $storeId, array $events): array
    {
        $configured = [];
        foreach ($events as $source => $event) {
            $value = $this->config->getValue($event['path'], ScopeInterface::SCOPE_STORE, $storeId);
            if (is_scalar($value) && ctype_digit((string) $value) && (int) $value > 0) {
                $configured[(int) $value][] = $source;
            }
        }
        return $configured;
    }

    private function belongsToStore(array $row, int $storeId): bool
    {
        foreach (self::STORE_FIELDS as $field) {
            if (isset($row[$field]) && ctype_digit((string) $row[$field]) && (int) $row[$field] > 0) {
                return (int) $row[$field] === $storeId;
            }
        }
        return true;
    }

    private function column(array $columns, array $candidates): ?string
    {
        return array_values(array_intersect($candidates, $columns))[0] ?? null;
    }
}
