<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model;

use Magento\Framework\App\ResourceConnection;

class PublicationLookup
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function find(int $templateId): ?array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_email_design');
        if (!$db->isTableExists($table)) {
            return null;
        }
        $row = $db->fetchRow($db->select()->from($table, ['source', 'store_id', 'scope', 'delivery', 'published', 'fingerprint'])
            ->where('template_id = ?', $templateId));
        if (!$row || !$row['delivery']) {
            return null;
        }
        return [
            'source' => $row['source'],
            'revision' => (int)$row['published'],
            'fingerprint' => (string)$row['fingerprint'],
            'store_id' => $row['scope'] === 'default' ? 0 : (int)$row['store_id'],
        ] + json_decode($row['delivery'], true, 8, JSON_THROW_ON_ERROR);
    }
}
