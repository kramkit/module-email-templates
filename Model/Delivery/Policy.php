<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Delivery;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;

class Policy
{
    private const PREFIX = 'kramkit_email_templates/delivery/';
    public const ACCEPTED = ['submitted', 'failed', 'blocked', 'pending', 'delivered', 'bounced'];
    public const ATTRIBUTION_LIFETIME = 7 * 86400;

    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    public function enabled(int $store): bool
    {
        return $store > 0 && $this->flag('enabled', $store);
    }

    public function flag(string $name, int $store): bool
    {
        return $this->config->isSetFlag(self::PREFIX . $name, ScopeInterface::SCOPE_STORE, $store);
    }

    public function smtpDisabled(int $store): bool
    {
        return $this->config->isSetFlag('system/smtp/disable', ScopeInterface::SCOPE_STORE, $store)
            || $this->config->isSetFlag('system/smtp/disable', ScopeInterface::SCOPE_STORE);
    }

    public function cutoff(): int
    {
        return time() - $this->retention();
    }

    public function retention(): int
    {
        $days = (int)$this->config->getValue(self::PREFIX . 'retention');
        return max(1, min(90, $days ?: 30)) * 86400;
    }

    public function setting(string $name, ?int $store = null): string
    {
        return trim((string)($store === null ? $this->config->getValue(self::PREFIX . $name)
            : $this->config->getValue(self::PREFIX . $name, ScopeInterface::SCOPE_STORE, $store)));
    }

    public function provider(int $store): string
    {
        $value = $this->setting('provider', $store);
        if ($value === '' || $value === 'legacy') {
            return $this->flag('postmark', $store) ? 'postmark' : '';
        }
        return $value;
    }

    public function providerSecret(string $field = 'postmark_secret'): string
    {
        $configured = $this->setting($field);
        if ($configured === '') {
            return '';
        }
        $secret = $this->encryptor->decrypt($configured);
        return preg_match('/^[a-zA-Z0-9._~-]{32,100}$/D', $secret) ? $secret : '';
    }

    public function recipientHash(string $email): string
    {
        return $this->encryptor->hash('kramkit:mail:recipient:' . self::canonical($email));
    }

    public static function validEmail(string $email): bool
    {
        return strlen($email) <= 320 && filter_var(self::canonical($email), FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false;
    }

    private static function canonical(string $email): string
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return $email;
        }
        $domain = mb_strtolower(substr($email, $at + 1), 'UTF-8');
        $ascii = function_exists('idn_to_ascii') ? idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) : false;
        return substr($email, 0, $at + 1) . ($ascii ?: $domain);
    }

    public function mask(string $email): string
    {
        $domain = substr(strrchr($email, '@') ?: '', 1);
        $initial = static function (string $part): string {
            return preg_match('/^[\pL\pN]/u', $part, $match) ? $match[0] : '';
        };
        return $initial($email) . '***@' . $initial($domain) . '***';
    }

    public function token(): string
    {
        return bin2hex(random_bytes(32));
    }

    public function reference(string $token): string
    {
        return $this->encryptor->hash('kramkit:mail:token:' . $token);
    }

    public static function validToken(mixed $value): bool
    {
        return is_string($value) && (bool)preg_match('/^[a-f0-9]{64}$/D', $value);
    }
}
