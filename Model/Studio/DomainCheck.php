<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Studio;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/** DNS publication checks only. An actual receiving server determines authentication. */
class DomainCheck
{
    public function __construct(private readonly ScopeConfigInterface $config, private readonly StoreManagerInterface $stores)
    {
    }

    public function inspect(int $store, string $selector): array
    {
        if (!isset($this->stores->getStores()[$store])) {
            throw new LocalizedException(__('Select a store view.'));
        }
        $sender = (string)$this->config->getValue('trans_email/ident_general/email', ScopeInterface::SCOPE_STORE, $store);
        $domain = strtolower(substr(strrchr($sender, '@') ?: '', 1));
        $selector = trim($selector);
        if (!filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || !str_contains($domain, '.')
            || !preg_match('/^[a-z0-9][a-z0-9.-]{0,62}$/iD', $selector)
            || !filter_var($selector, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || str_ends_with($selector, '.')) {
            throw new LocalizedException(__('Check the general sender domain and enter a valid DKIM selector.'));
        }
        $rows = [];
        foreach (['SPF' => $domain, 'DKIM' => "$selector._domainkey.$domain", 'DMARC' => "_dmarc.$domain"] as $type => $name) {
            $records = strlen($name) <= 253 ? @dns_get_record($name . '.', DNS_TXT) : false;
            $rows[] = ['type' => $type, 'name' => $name, 'result' => $records === false
                ? (string)__('DNS lookup failed') : self::analyze($type, array_column($records, 'txt'))];
        }
        return $rows;
    }

    public static function analyze(string $type, array $records): string
    {
        $pattern = match ($type) {
            'SPF' => '/^v=spf1(?:\s|$)/i',
            'DKIM' => '/^(?:v=DKIM1\s*;|(?=.*(?:^|;)\s*p\s*=))/i',
            'DMARC' => '/^v=DMARC1\s*;/',
        };
        $matches = preg_grep($pattern, array_map('trim', $records));
        if (!$matches) {
            return (string)__('No matching record at this name');
        }
        if (count($matches) > 1) {
            return (string)__('Multiple records found. Check for conflicts.');
        }
        $value = reset($matches);
        if ($type === 'SPF') {
            if (preg_match('/(?:^|\s)\+?all(?:\s|$)/i', $value)) {
                return (string)__('Review the permissive all mechanism');
            }
            return preg_match('/\s[-~?]all(?:\s|$)/i', $value) ? (string)__('Record includes an all policy')
                : (string)__('Record found. Review the final policy or redirect.');
        }
        if ($type === 'DKIM') {
            return preg_match('/(?:^|;)\s*p\s*=\s*[A-Za-z0-9+\/]/i', $value)
                ? (string)__('Public key record found') : (string)__('Missing or revoked public key');
        }
        return preg_match('/;\s*p\s*=\s*(none|quarantine|reject)\s*(?:;|$)/i', $value, $m)
            ? (string)__('Published policy %1', strtolower($m[1])) : (string)__('Review the policy tag');
    }
}
