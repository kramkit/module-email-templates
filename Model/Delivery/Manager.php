<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Delivery;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;

class Manager
{
    public function __construct(
        private readonly Repository $repository,
        private readonly Policy $policy,
        private readonly Resend $resend,
        private readonly AuthorizationInterface $access,
        private readonly Experiments $experiments
    ) {
    }

    public function run(string $operation, array $data, int $author): array
    {
        if (!$this->access->isAllowed('KramKit_EmailTemplates::delivery')) {
            throw new LocalizedException(__('Your role does not allow access to the delivery log.'));
        }
        $store = $this->positive($data['store_id'] ?? null, 65535);
        if (in_array($operation, ['delivery_experiments', 'delivery_experiment_save', 'delivery_experiment_stop'], true)) {
            if (!$store || !$this->access->isAllowed('KramKit_EmailTemplates::publish')
                || !$this->access->isAllowed('KramKit_EmailTemplates::experiments')) {
                throw new LocalizedException(__('Select a store view and check your email experiment permissions.'));
            }
            if ($operation === 'delivery_experiment_save') {
                return $this->experiments->start(
                    $store, $this->positive($data['control'] ?? null, 4294967295) ?? 0,
                    $this->positive($data['variant'] ?? null, 4294967295) ?? 0, $data['mode'] ?? null,
                    $this->positive($data['split'] ?? null, 50) ?? 0, $author
                );
            }
            if ($operation === 'delivery_experiment_stop') {
                $id = $this->positive($data['id'] ?? null, 4294967295);
                if (!$id) {
                    throw new LocalizedException(__('Select a running email experiment.'));
                }
                return $this->experiments->stop($store, $id, $author);
            }
            return $this->experiments->listing($store);
        }
        if ($operation === 'delivery_revenue') {
            if (!$store || !$this->access->isAllowed('Magento_Sales::actions_view')) {
                throw new LocalizedException(__('Select a store view and check your Magento sales view permission.'));
            }
            return $this->repository->revenue($store, $this->positive($data['page'] ?? null, 100000) ?? 1);
        }
        if ($operation === 'delivery_stats') {
            return $this->repository->stats($store);
        }
        if ($operation === 'delivery_resend') {
            $id = $this->positive($data['id'] ?? null, 4294967295);
            if ($id === null || ($data['confirm'] ?? null) !== true) {
                throw new LocalizedException(__('Confirm the selected delivery before resending.'));
            }
            return $this->resend->execute($id, $author, ($data['regenerate'] ?? false) === true);
        }
        if ($operation !== 'delivery_list') {
            throw new LocalizedException(__('Choose an available delivery action.'));
        }
        $filters = [
            'store_id' => $store, 'before' => $this->positive($data['before'] ?? null, 4294967295),
        ];
        foreach (['order_number' => 50, 'template' => 120, 'status' => 16, 'recipient' => 320] as $field => $limit) {
            $value = $data[$field] ?? '';
            if (!is_string($value) || strlen($value) > $limit) {
                throw new LocalizedException(__('Check the delivery filters.'));
            }
            if ($value !== '') {
                $filters[$field] = trim($value);
            }
        }
        if (isset($filters['recipient'])) {
            if (!Policy::validEmail($filters['recipient'])) {
                throw new LocalizedException(__('Search for a recipient using one complete email address.'));
            }
            $filters['recipient_hash'] = $this->policy->recipientHash($filters['recipient']);
            unset($filters['recipient']);
        }
        if (isset($filters['status']) && !in_array($filters['status'], Policy::ACCEPTED, true)) {
            throw new LocalizedException(__('Select an available delivery status.'));
        }
        $canViewOrders = $this->access->isAllowed('Magento_Sales::actions_view');
        if (isset($filters['order_number']) && !$canViewOrders) {
            throw new LocalizedException(__('Your role does not allow searching the log by order number.'));
        }
        $result = $this->repository->listing($filters);
        foreach ($result['rows'] as &$row) {
            $row['can_resend'] = (bool)$row['resendable'] && !$row['resend_id'] && !$row['parent_id']
                && in_array($row['status'], ['submitted', 'failed', 'delivered', 'bounced'], true)
                && $this->resend->allowed($row['source']) && $this->policy->enabled((int)$row['store_id'])
                && $this->policy->flag('resend', (int)$row['store_id']);
            $row['can_regenerate'] = $row['can_resend'] && ctype_digit((string)$row['template_code'])
                && $this->access->isAllowed('KramKit_EmailTemplates::orders')
                && $this->policy->flag('regenerate', (int)$row['store_id']);
            unset($row['resendable'], $row['resend_id']);
            if (!$canViewOrders) {
                $row['order_number'] = null;
            }
        }
        unset($row);
        return $result;
    }

    private function positive(mixed $value, int $limit): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ((!is_string($value) && !is_int($value)) || !ctype_digit((string)$value)
            || (int)$value < 1 || (int)$value > $limit
        ) {
            throw new LocalizedException(__('Choose a valid delivery, store or page.'));
        }
        return (int)$value;
    }
}
