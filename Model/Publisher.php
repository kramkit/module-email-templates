<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model;

use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Email\Model\ResourceModel\Template as TemplateResource;
use Magento\Email\Model\TemplateFactory;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Mail\TemplateInterface;
use Magento\Store\Model\StoreManagerInterface;

/** Called inside the same transaction as the design row lock. */
class Publisher
{
    private const FIELDS = [
        'template_code', 'template_text', 'template_subject', 'template_styles',
        'orig_template_code', 'orig_template_variables', 'template_type', 'is_legacy',
    ];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly WriterInterface $writer,
        private readonly SettingChecker $settings,
        private readonly StoreManagerInterface $stores,
        private readonly TemplateFactory $templates,
        private readonly TemplateResource $templateResource,
        private readonly Composition $composition,
        private readonly Library $library
    ) {
    }

    public function publish(array $row, array $doc, bool $assign): array
    {
        $compiled = $this->composition->compile($doc);
        $fragment = $this->library->all()[$row['source']]['fragment'] ?? null;
        if ($fragment !== null) {
            $original = $this->library->load($row['source'], (int)$doc['store_id']);
            $compiled['html'] = LayoutFragment::insert($fragment, $original['body'], $compiled['html']);
        }
        if (!$fragment && ($assign || $row['assignment']) && !in_array('native', array_column($doc['design']['blocks'], 'type'), true)) {
            throw new LocalizedException(__('Keep the event block to assign a transactional message.'));
        }
        $template = $this->templates->create();
        if ($row['template_id']) {
            $id = (int)$row['template_id'];
            if (!hash_equals($row['fingerprint'], $this->digest($id))) {
                throw new LocalizedException(__('The Magento template was removed or edited outside Email Studio. Duplicate the design to publish separately.'));
            }
            $this->templateResource->load($template, $id);
        }
        $template->addData([
            'template_code' => 'KramKit #' . $row['design_id'] . ' · ' . $row['name'],
            'template_subject' => $compiled['subject'],
            'template_text' => $compiled['html'],
            'template_styles' => '',
            'template_type' => TemplateInterface::TYPE_HTML,
            'orig_template_code' => $row['source'],
            'orig_template_variables' => $compiled['variables'],
            'is_legacy' => 0,
        ]);
        $this->templateResource->save($template);
        $id = (int)$template->getId();
        $changes = [
            'template_id' => $id,
            'published' => $row['version'],
            'fingerprint' => $this->digest($id),
            'delivery' => json_encode($doc['mail'], JSON_THROW_ON_ERROR),
        ];
        if ($assign || $row['assignment']) {
            [$path, $scope, $scopeId, $previous] = $this->target($row);
            if ($row['assignment']) {
                $this->assertOwner($previous, $id);
            } else {
                if ($previous && ctype_digit((string)$previous['value'])) {
                    $db = $this->resource->getConnection();
                    $owner = $db->fetchOne($db->select()->from($this->resource->getTableName('kramkit_email_design'), 'design_id')
                        ->where('template_id = ?', $previous['value'])->where('assignment IS NOT NULL')
                        ->where('source = ?', $row['source'])->where('scope = ?', $scope)
                        ->where($scope === 'default' ? '1 = ?' : 'store_id = ?', $scope === 'default' ? 1 : $scopeId));
                    if ($owner) {
                        throw new LocalizedException(__('Restore the assignment on design #%1 before replacing it.', $owner));
                    }
                }
                $changes['assignment'] = json_encode(['path' => $path, 'previous' => $previous], JSON_THROW_ON_ERROR);
                $this->writer->save($path, (string)$id, $scope, $scopeId);
            }
        }
        return $changes;
    }

    public function restore(array $row): array
    {
        if (!$row['assignment']) {
            throw new LocalizedException(__('This design has no assignment to restore.'));
        }
        [$path, $scope, $scopeId, $current] = $this->target($row);
        $this->assertOwner($current, (int)$row['template_id']);
        $saved = json_decode($row['assignment'], true, 8, JSON_THROW_ON_ERROR);
        if ($path !== $saved['path']) {
            throw new LocalizedException(__('The event configuration path has changed.'));
        }
        if ($saved['previous'] === false) {
            $this->writer->delete($path, $scope, $scopeId);
        } else {
            $previous = $saved['previous']['value'];
            if (ctype_digit((string)$previous) && !$this->digest((int)$previous)) {
                throw new LocalizedException(__('The previous Magento template no longer exists.'));
            }
            $this->writer->save($path, $previous, $scope, $scopeId);
        }
        return ['assignment' => null];
    }

    private function assertOwner(array|false $current, int $id): void
    {
        if (!$current || (string)$current['value'] !== (string)$id) {
            throw new LocalizedException(__('The assignment changed outside Email Studio. No configuration was overwritten.'));
        }
    }

    private function target(array $row): array
    {
        $event = $this->library->all()[$row['source']] ?? [];
        $scope = $row['scope'];
        $id = $scope === 'stores' ? (int)$row['store_id'] : 0;
        $code = $id ? $this->stores->getStore($id)->getCode() : null;
        $path = $event['path'] ?? '';
        if (!$path || ($id && $event['scope'] !== 'stores') || $this->settings->isReadOnly($path, $scope, $code)) {
            throw new LocalizedException(__('This template setting is locked or unavailable at the selected scope.'));
        }
        $db = $this->resource->getConnection();
        $current = $db->fetchRow($db->select()->from($this->resource->getTableName('core_config_data'), ['value'])
            ->where('path = ?', $path)->where('scope = ?', $scope)->where('scope_id = ?', $id)->forUpdate());
        return [$path, $scope, $id, $current];
    }

    public function matchesPublished(int $id, string $fingerprint): bool
    {
        return $fingerprint !== '' && hash_equals($fingerprint, $this->digest($id, false));
    }

    private function digest(int $id, bool $lock = true): string
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName('email_template'), self::FIELDS)
            ->where('template_id = ?', $id);
        $data = $db->fetchRow($lock ? $query->forUpdate() : $query);
        return $data ? hash('sha256', json_encode($data, JSON_THROW_ON_ERROR)) : '';
    }
}
