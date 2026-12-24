<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Studio;

use KramKit\EmailTemplates\Model\Workspace;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Acl\Builder;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Release
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Builder $acl,
        private readonly Workspace $workspace,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $db = $this->resource->getConnection();
        $due = $db->fetchAll($db->select()->from($this->resource->getTableName('kramkit_email_design'),
            ['id' => 'design_id', 'version', 'published', 'assignment', 'scheduled_by', 'scheduled_at'])
            ->where('workflow = ?', 'scheduled')->where('scheduled_at <= ?', gmdate('Y-m-d H:i:s'))
            ->where('deleted_at IS NULL')->order('scheduled_at ASC')->limit(30));
        foreach ($due as $item) {
            $author = (int)$item['scheduled_by'];
            $item['assigned'] = $item['assignment'] !== null;
            $item['version'] = (int)$item['version'];
            $item['published'] = (int)$item['published'];
            try {
                $role = $db->fetchOne($db->select()->from(['a' => $this->resource->getTableName('admin_user')], [])
                    ->join(['r' => $this->resource->getTableName('authorization_role')], 'a.user_id = r.user_id', 'role_id')
                    ->where('a.is_active = 1')->where('a.user_id = ?', $author)
                    ->where('r.role_type = ?', 'U')->where('r.user_type = ?', UserContextInterface::USER_TYPE_ADMIN));
                $acl = $this->acl->getAcl();
                foreach (['edit', 'schedule', 'publish'] as $permission) {
                    if (!$role || !$acl->isAllowed($role, 'KramKit_EmailTemplates::' . $permission)) {
                        throw new LocalizedException(__('The scheduler no longer has publishing access.'));
                    }
                }
                $this->workspace->change('release', [$item], $author, response: 'ids');
            } catch (\Throwable $error) {
                try {
                    $this->workspace->change('failed', [$item], $author, response: 'ids');
                    $this->logger->error('Scheduled email publication needs review.', [
                        'design_id' => (int)$item['id'], 'exception_type' => $error::class,
                    ]);
                } catch (LocalizedException) {
                    // A concurrent save, cancellation or release won the lock.
                }
            }
        }
    }
}
