<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Dynamic;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\Exception\LocalizedException;

class Settings
{
    private const TABLE = 'kramkit_email_dynamic_settings';
    private const DEFAULTS = ['variables' => [], 'tracking' => [], 'business_groups' => []];

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function read(int $storeId): array
    {
        $connection = $this->resource->getConnection();
        // Scope zero supplies defaults until the store saves its own complete profile.
        $rows = $connection->fetchAll($connection->select()
            ->from($this->resource->getTableName(self::TABLE), ['store_id', 'settings', 'revision'])
            ->where('store_id IN (?)', array_unique([0, $storeId]))->order('store_id DESC')->limit(1));
        $row = $rows[0] ?? [];
        $scope = (int) ($row['store_id'] ?? 0);
        $data = isset($row['settings']) ? json_decode($row['settings'], true, 12, JSON_THROW_ON_ERROR) : [];
        return [
            'settings' => array_replace(self::DEFAULTS, $data),
            'revision' => $scope === $storeId ? (int) ($row['revision'] ?? 0) : 0,
            'inherited' => $storeId !== 0 && $scope !== $storeId,
        ];
    }

    public function save(int $storeId, int $revision, mixed $raw, int $author): array
    {
        $data = self::normalize($raw);
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $values = ['settings' => json_encode($data, JSON_THROW_ON_ERROR), 'revision' => $revision + 1, 'updated_by' => $author];
        try {
            if ($revision !== 0) {
                $updated = $connection->update($table, $values, ['store_id = ?' => $storeId, 'revision = ?' => $revision]);
            } else {
                $updated = $connection->insert($table, ['store_id' => $storeId] + $values);
            }
        } catch (DuplicateException) {
            $updated = 0;
        }
        if (!$updated) {
            throw new LocalizedException(__('These settings changed in another session. Reopen them before saving.'));
        }
        return $this->read($storeId);
    }

    public static function normalize(mixed $raw): array
    {
        if (!is_array($raw) || array_diff_key($raw, self::DEFAULTS)) {
            throw new LocalizedException(__('Check the dynamic email settings.'));
        }
        $data = array_replace(self::DEFAULTS, $raw);
        $groups = $data['business_groups'];
        if (!is_array($groups) || !array_is_list($groups) || count($groups) > 50) {
            throw new LocalizedException(__('Enter up to 50 business customer group IDs.'));
        }
        foreach ($groups as $group) {
            if ((!is_string($group) && !is_int($group)) || !preg_match('~^[1-9][0-9]{0,9}$~D', (string) $group)) {
                throw new LocalizedException(__('Enter positive customer group IDs for business orders.'));
            }
        }
        return [
            'variables' => Variables::normalize($data['variables']),
            'tracking' => Tracking::normalize($data['tracking']),
            'business_groups' => array_values(array_unique(array_map('strval', $groups))),
        ];
    }
}
