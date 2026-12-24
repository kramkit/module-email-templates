<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Delivery;

use KramKit\EmailTemplates\Model\Mail\Message;
use Magento\Framework\Data\OptionSourceInterface;

class Providers implements OptionSourceInterface
{
    public const HEADER = 'kramkit-delivery';

    public function __construct(private readonly Policy $policy)
    {
    }

    public function toOptionArray(): array
    {
        return [
            ['value' => 'legacy', 'label' => __('Use the Postmark setting below')],
            ['value' => 'none', 'label' => __('Disabled')],
            ['value' => 'postmark', 'label' => __('Postmark')],
            ['value' => 'ses', 'label' => __('Amazon SES')],
            ['value' => 'sendgrid', 'label' => __('Twilio SendGrid')],
            ['value' => 'mailgun', 'label' => __('Mailgun')],
        ];
    }

    public function headers(Message $mime, int $store): array
    {
        $provider = $this->policy->provider($store);
        $reference = $this->policy->token();
        $set = $this->policy->setting('ses_configuration_set', $store);
        $headers = match ($provider) {
            'postmark' => $this->policy->providerSecret() !== '' ? [Recorder::PROVIDER_HEADER => $reference] : [],
            'ses' => preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $set)
                && $this->policy->setting('ses_topic') !== '' ? [
                    'X-SES-CONFIGURATION-SET' => $set,
                    'X-SES-MESSAGE-TAGS' => self::HEADER . '=' . $reference,
                ] : [],
            'sendgrid' => $this->policy->setting('sendgrid_public_key') !== '' ? [
                'X-SMTPAPI' => json_encode(['unique_args' => [self::HEADER => $reference]], JSON_THROW_ON_ERROR),
            ] : [],
            'mailgun' => $this->policy->providerSecret('mailgun_signing_key') !== '' ? [
                'X-Mailgun-Variables' => json_encode([self::HEADER => $reference], JSON_THROW_ON_ERROR),
                'X-Mailgun-Suppress-Headers' => 'X-Mailgun-Variables',
            ] : [],
            default => [],
        };
        foreach ($headers as $name => $value) {
            if ($mime->hasHeader($name)) {
                return [null, null, []];
            }
        }
        return $headers === [] ? [null, null, []] : [$provider, $reference, $headers];
    }
}
