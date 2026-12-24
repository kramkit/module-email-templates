<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Delivery;

use KramKit\EmailTemplates\Model\Library;
use KramKit\EmailTemplates\Model\Publisher;
use KramKit\EmailTemplates\Model\SalesPreview;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;

/** Render active sales content afresh, without retaining original message bodies or private links. */
class Reissue
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $config,
        private readonly Library $library,
        private readonly Publisher $publisher,
        private readonly SalesPreview $sales
    ) {
    }

    public function render(string $source, int $store, int $templateId, int $entity): array
    {
        $path = $this->library->all()[$source]['path'] ?? '';
        if (!$path || !SalesContext::type($source) || $templateId < 1
            || (string)$this->config->getValue($path, ScopeInterface::SCOPE_STORE, $store) !== (string)$templateId) {
            throw new LocalizedException(__('Only the currently assigned sales design can be regenerated.'));
        }
        $db = $this->resource->getConnection();
        $row = $db->fetchRow($db->select()->from(['d' => $this->resource->getTableName('kramkit_email_design')],
            ['scope', 'store_id', 'fingerprint'])->join(['t' => $this->resource->getTableName('email_template')],
                'd.template_id = t.template_id', ['template_text', 'template_subject'])
            ->where('d.template_id = ?', $templateId)->where('d.source = ?', $source)
            ->where('d.assignment IS NOT NULL')->where('d.deleted_at IS NULL'));
        if (!$row || ($row['scope'] === 'stores' && (int)$row['store_id'] !== $store)
            || !$this->publisher->matchesPublished($templateId, (string)$row['fingerprint'])) {
            throw new LocalizedException(__('The assigned sales template has changed. Check its publication before resending.'));
        }
        $result = $this->sales->render($source, $store, $entity, $row['template_text'], $row['template_subject'], preview: false);
        if (!trim($result['subject']) || preg_match('/[\x00-\x1f\x7f]/', $result['subject'])
            || !str_contains($result['html'], 'class="kk-email"')
            || preg_match('~(?:\{\{(?:var|template|layout|trans|block|depend|if)\b|/resetpassword/|/createpassword/|/confirmation/|/key/|Error filtering template)~i',
                $result['subject'] . $result['html'])) {
            throw new LocalizedException(__('This message cannot be safely regenerated. Choose the short notice.'));
        }
        return $result;
    }
}
