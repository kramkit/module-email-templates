<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Controller\Adminhtml\Studio;

use KramKit\EmailTemplates\Model\AssetStorage;
use KramKit\EmailTemplates\Model\Composition;
use KramKit\EmailTemplates\Model\Mail\AttachmentForecast;
use KramKit\EmailTemplates\Model\Migration\Importer;
use KramKit\EmailTemplates\Model\SampleSender;
use KramKit\EmailTemplates\Model\Transfer\Packages;
use KramKit\EmailTemplates\Model\Studio\ReferenceImage;
use KramKit\EmailTemplates\Model\Studio\SpamRisk;
use KramKit\EmailTemplates\Model\Studio\TemplateDesigner;
use KramKit\EmailTemplates\Model\Workspace;
use Magento\Backend\App\Action as BackendAction;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Action extends BackendAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_EmailTemplates::edit';

    public function __construct(
        BackendAction\Context $context,
        private readonly JsonFactory $results,
        private readonly Session $session,
        private readonly Workspace $workspace,
        private readonly Composition $composer,
        private readonly SampleSender $sender,
        private readonly AssetStorage $assets,
        private readonly Packages $packages,
        private readonly AttachmentForecast $forecast,
        private readonly Importer $importer,
        private readonly \KramKit\EmailTemplates\Model\Studio\Resources $resources,
        private readonly \KramKit\EmailTemplates\Model\Studio\Review $review,
        private readonly \KramKit\EmailTemplates\Model\Studio\Translation $translation,
        private readonly \KramKit\EmailTemplates\Model\Delivery\Manager $delivery,
        private readonly \KramKit\EmailTemplates\Model\Dynamic\Manager $dynamic,
        private readonly \KramKit\EmailTemplates\Model\Studio\Assistant $assistant,
        private readonly \KramKit\EmailTemplates\Model\Studio\Collaboration $team,
        private readonly \KramKit\EmailTemplates\Model\Studio\FileMatrix $matrix,
        private readonly \KramKit\EmailTemplates\Model\Studio\DomainCheck $domain,
        private readonly TemplateDesigner $designer,
        private readonly SpamRisk $spamRisk,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $result = $this->results->create();
        $result->setHeader('Cache-Control', 'private, no-store', true);
        try {
            $request = $this->getRequest();
            if (!$request instanceof \Magento\Framework\App\Request\Http) {
                throw new LocalizedException(__('Use the admin form to complete this request.'));
            }
            $operation = (string)$request->getPost('operation', '');
            $raw = $request->getPost('payload', '{}');
            if (!is_string($raw) || strlen($raw) > 2000000) {
                throw new LocalizedException(__('Reduce the size of this request or select fewer designs.'));
            }
            $data = json_decode($raw, true, 56, JSON_THROW_ON_ERROR);
            $payload = $this->run($operation, $data, (array)$request->getFiles('asset'));
            return $result->setData(['ok' => true, 'data' => $payload]);
        } catch (LocalizedException $error) {
            return $result->setData(['ok' => false, 'message' => $error->getMessage()]);
        } catch (\Throwable $error) {
            $this->logger->error('Email Studio operation failed.', ['exception_type' => $error::class]);
            return $result->setData(['ok' => false, 'message' => (string)__('Could not complete the request. Check the design and reload the workspace.')]);
        }
    }

    private function run(string $operation, array $data, array $file): array
    {
        $permission = match ($operation) {
            'publish', 'assign', 'restore' => 'publish',
            'schedule', 'cancel' => 'schedule',
            'approve', 'reject' => 'approve',
            'recover', 'trash' => 'delete',
            'library_save', 'library_history', 'library_restore' => 'library',
            'dynamic_list', 'dynamic_save' => 'dynamic',
            'dynamic_search' => 'orders',
            'delivery_list', 'delivery_stats', 'delivery_resend', 'delivery_revenue',
            'delivery_experiments', 'delivery_experiment_save', 'delivery_experiment_stop' => 'delivery',
            'assistance_translate', 'assistance_design', 'assistance_template' => 'assistance',
            'team_presence', 'team_post', 'team_close', 'team_board', 'team_merge' => 'team',
            'matrix_plan', 'matrix_apply' => 'upload',
            'domain_check' => 'test',
            'package', 'inspect', 'import' => 'transfer',
            'scan', 'migration', 'migrate', 'migration_archive_scan', 'migration_archive_review',
            'migration_archive_apply' => 'migrate',
            'qr' => 'upload',
            'upload', 'test', 'delete', 'orders' => $operation,
            default => 'edit',
        };
        if (!$this->_authorization->isAllowed('KramKit_EmailTemplates::' . $permission)) {
            throw new LocalizedException(__('Your role does not allow this action.'));
        }
        $author = (int)$this->session->getUser()->getId();
        if ($permission === 'schedule' && !$this->_authorization->isAllowed('KramKit_EmailTemplates::publish')) {
            throw new LocalizedException(__('Scheduling requires publication access.'));
        }
        if ($permission === 'assistance') {
            if (($data['consent'] ?? null) !== true) {
                throw new LocalizedException(__('Confirm sharing the selected content with the configured model.'));
            }
            if ($operation === 'assistance_template') {
                $withImage = $data['screenshot'] ?? false;
                if (!is_bool($withImage) || (!$withImage && $file) || !is_array($data['document'] ?? null)
                    || !is_string($data['brief'] ?? '')) {
                    throw new LocalizedException(__('Check the description and selected screenshot.'));
                }
                if ($withImage && !$this->_authorization->isAllowed('KramKit_EmailTemplates::upload')) {
                    throw new LocalizedException(__('Uploading a screenshot requires upload access.'));
                }
                return $this->designer->propose(
                    $data['document'],
                    $data['brief'] ?? '',
                    $withImage ? ReferenceImage::upload($file) : null
                );
            }
            return $operation === 'assistance_translate'
                ? $this->assistant->translate($data['fields'] ?? [], (string)($data['locale'] ?? ''))
                : $this->assistant->suggest((string)($data['brief'] ?? ''), (string)($data['locale'] ?? ''));
        }
        if ($permission === 'team') {
            return $this->team->run($operation, $data, $author);
        }
        if ($operation === 'dynamic_commerce_search') {
            $acl = match ($data['kind'] ?? '') {
                'product' => 'Magento_Catalog::products',
                'category' => 'Magento_Catalog::categories',
                'group' => 'Magento_Customer::group',
                'rule' => 'Magento_SalesRule::quote',
                default => null,
            };
            if (!$acl || !$this->_authorization->isAllowed($acl)) {
                throw new LocalizedException(__('Your role does not allow this lookup.'));
            }
            return $this->dynamic->run($operation, $data, $author);
        }
        if ($permission === 'delivery') {
            if (in_array($operation, ['delivery_experiment_save', 'delivery_experiment_stop'], true)
                && (!$this->_authorization->isAllowed('KramKit_EmailTemplates::experiments')
                    || !$this->_authorization->isAllowed('KramKit_EmailTemplates::publish'))) {
                throw new LocalizedException(__('Publishing and experiment access are required.'));
            }
            if ($operation === 'delivery_revenue' && !$this->_authorization->isAllowed('Magento_Sales::actions_view')) {
                throw new LocalizedException(__('Order access is required to view revenue.'));
            }
            if ($operation === 'delivery_resend' && (!$this->_authorization->isAllowed('KramKit_EmailTemplates::resend')
                || !$this->_authorization->isAllowed('Magento_Sales::actions_view'))) {
                throw new LocalizedException(__('Resending requires access to order email actions.'));
            }
            return $this->delivery->run($operation, $data, $author);
        }
        if (in_array($operation, ['dynamic_list', 'dynamic_save', 'dynamic_variables', 'dynamic_simulate'], true)) {
            return $this->dynamic->run($operation, $data, $author);
        }
        if ($permission === 'migrate') {
            if (!$this->_authorization->isAllowed('Magento_Email::template')
                || !$this->_authorization->isAllowed('KramKit_EmailTemplates::upload')) {
                throw new LocalizedException(__('Template access and upload permissions are required.'));
            }
            $id = (int)($data['id'] ?? 0);
            $store = (int)($data['store_id'] ?? 0);
            $source = (string)($data['source'] ?? '');
            $refresh = ($data['refresh'] ?? false) === true;
            if ($operation === 'scan') {
                return $this->importer->scan($store);
            }
            if ($operation === 'migration') {
                return $this->importer->review($id, $store, $source, $refresh);
            }
            if (str_starts_with($operation, 'migration_archive_')) {
                $path = $file['tmp_name'] ?? '';
                if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($path)) {
                    throw new LocalizedException(__('Upload a valid archive to migrate.'));
                }
                $origin = (string)($data['origin'] ?? '');
                $digest = (string)($data['digest'] ?? '');
                $key = (string)($data['key'] ?? '');
                return match ($operation) {
                    'migration_archive_scan' => $this->importer->archiveScan($path, $store, $origin),
                    'migration_archive_review' => $this->importer->archivePreview($path, $digest, $key, $store, $source, $refresh, $origin),
                    'migration_archive_apply' => $this->importer->archiveImport($path, $digest, $key, $store, $source, $author, $refresh, $origin),
                };
            }
            return $this->importer->import($id, $store, $source, $author, $refresh);
        }
        if ($operation === 'package') {
            return $this->packages->export($data);
        }
        if ($permission === 'transfer') {
            if (!$this->_authorization->isAllowed('KramKit_EmailTemplates::upload')
                || ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
                throw new LocalizedException(__('Check your upload permission, ZIP and server upload limit.'));
            }
            return $operation === 'inspect' ? $this->packages->inspect($file['tmp_name'])
                : $this->packages->import($file['tmp_name'], $data['digest'], $data['choices'], $author);
        }
        if ($permission === 'orders') {
            $source = (string)($operation === 'orders' ? ($data['document']['source'] ?? '') : ($data['source'] ?? ''));
            $required = match (true) {
                str_starts_with($source, 'sales_email_invoice_') => 'sales_invoice',
                str_starts_with($source, 'sales_email_shipment_') => 'shipment',
                str_starts_with($source, 'sales_email_creditmemo_') => 'sales_creditmemo',
                default => 'actions_view',
            };
            if (
                !$this->_authorization->isAllowed('Magento_Sales::actions_view')
                || !$this->_authorization->isAllowed('Magento_Sales::' . $required) || ($operation === 'orders' && (int)($data['entity'] ?? 0) <= 0)
            ) {
                throw new LocalizedException(__('Choose a sales record you have permission to view.'));
            }
            if ($operation === 'dynamic_search') {
                return $this->dynamic->run($operation, $data, $author);
            }
            return $this->composer->preview($data['document'], (int)$data['entity']);
        }
        if ($operation === 'domain_check') {
            return $this->domain->inspect((int)($data['store_id'] ?? 0), (string)($data['selector'] ?? ''));
        }
        if ($operation === 'test') {
            if (time() - (int)$this->session->getData('kk_mail_test_at') < 15) {
                throw new LocalizedException(__('Wait 15 seconds between test messages.'));
            }
            $doc = $data['document'];
            $preview = $this->composer->preview($doc);
            // Magento forwards writes to the authenticated session storage through __call.
            $write = [$this->session, 'setData'];
            if (!is_callable($write)) {
                throw new LocalizedException(__('Refresh your admin session before sending a sample.'));
            }
            $write('kk_mail_test_at', time());
            $this->sender->send((string)$data['email'], (int)$doc['store_id'], $preview, (string)($data['sample_pdf'] ?? ''));
            return [];
        }
        if ($operation === 'preview' && ($data['check_spam'] ?? false) === true) {
            $result = $this->composer->preview($data['document']);
            $result['spam_risk'] = $this->spamRisk->assess($result['subject'], $result['html']);
            return $result;
        }
        return match ($operation) {
            'qr' => $this->assets->qr((string)($data['url'] ?? '')),
            'upload' => $this->assets->upload($file, $data['kind'] ?? 'image'),
            'validate' => $this->composer->normalize($data['document']),
            'preview' => $this->composer->preview($data['document'], 0,
                ($data['interactive'] ?? false) === true, (string)($data['scenario'] ?? 'normal'), $data['conditions'] ?? []),
            'library_list', 'library_save', 'library_history', 'library_restore', 'library_apply' =>
                $this->resources->run($operation, $data, $author),
            'health', 'baseline', 'compare', 'coverage' => $this->review->run($operation, $data, $author),
            'translate', 'translate_save' => $this->translation->run($operation, $data, $author),
            'trash' => $this->workspace->listing(true),
            'matrix_plan', 'matrix_apply' => $this->matrix->run($data, $author, $operation === 'matrix_apply'),
            'forecast' => $this->forecast->evaluate($this->composer->normalize($data['document']),
                $data['skus'] ?? '', $data['total'] ?? ''),
            'attachments' => $this->workspace->change('attachments', $data['items'], $author,
                $this->composer->normalize($data['document'])['mail']['attachments']),
            'list' => $this->workspace->listing(),
            'search_text' => $this->workspace->searchText($data['term'] ?? ''),
            'thumbnails' => $this->workspace->thumbnails($data['ids'] ?? []),
            'load' => $this->workspace->get((int)$data['id'], (int)($data['revision'] ?? 0)),
            'review', 'approve', 'reject', 'schedule', 'cancel', 'recover',
            'save', 'delete', 'theme', 'publish', 'assign', 'restore' => $this->workspace->change(
                $operation,
                $data['items'] ?? [], $author, $data['theme'] ?? [],
                $operation === 'save' && ($data['response'] ?? '') === 'record' ? 'record' : 'list'
            ),
            default => throw new LocalizedException(__('Choose an available action.')),
        };
    }
}
