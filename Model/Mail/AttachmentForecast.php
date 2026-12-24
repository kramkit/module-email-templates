<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Mail;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;

class AttachmentForecast
{
    public function __construct(private readonly ScopeConfigInterface $config)
    {
    }

    /** Evaluate normalized rules against fictional data without fetching a sales document. */
    public function evaluate(array $doc, string $skus, string $total): array
    {
        if (!preg_match('/^[0-9]{1,12}(?:\.[0-9]{1,4})?$/D', $total) || strlen($skus) > 8192) {
            throw new LocalizedException(__('Enter a nonnegative order total and a short comma-separated SKU list.'));
        }
        $items = array_map('trim', explode(',', $skus));
        $enabled = $this->config->isSetFlag(AttachmentFormats::CONFIG_ENABLED);
        $formats = explode(',', (string)$this->config->getValue(
            AttachmentFormats::CONFIG_FORMATS,
            ScopeInterface::SCOPE_STORE,
            $doc['store_id']
        ));
        $rows = [];
        foreach ($doc['mail']['attachments'] as $rule) {
            $mismatch = AttachmentRules::mismatch($rule, $total, $items);
            $filename = $rule['type'] === 'sales'
                ? AttachmentRules::salesFilename($rule['filename'], 'DOC-104', 'ORD-123') : $rule['filename'];
            $reason = match (true) {
                !$enabled => __('Attachment delivery is disabled globally.'),
                !$rule['enabled'] => __('Disabled in this design.'),
                !in_array(AttachmentFormats::format($filename), $formats, true) =>
                    __('The selected store does not allow this format.'),
                $mismatch === 'total' => __('Below the minimum order total.'),
                $mismatch === 'sku' => __('No matching SKU.'),
                default => null,
            };
            $rows[] = [
                'filename' => $filename,
                'match' => $reason === null, 'reason' => (string)($reason ?? __('Matches this example.')),
            ];
        }
        return $rows;
    }
}
