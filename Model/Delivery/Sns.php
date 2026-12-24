<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Delivery;

use Magento\Framework\App\CacheInterface;

class Sns
{
    public function __construct(private readonly CacheInterface $cache)
    {
    }

    public static function hostname(string $topic): ?string
    {
        return preg_match('/^arn:aws:sns:([a-z0-9-]+):[0-9]{12}:[a-zA-Z0-9_-]{1,256}$/D', $topic, $parts)
            ? 'sns.' . $parts[1] . '.amazonaws.com' : null;
    }

    public function verify(array $event, string $topic): bool
    {
        $host = self::hostname($topic);
        $type = $event['Type'] ?? null;
        $url = $event['SigningCertURL'] ?? null;
        $encoded = $event['Signature'] ?? null;
        if ($host === null || ($event['TopicArn'] ?? null) !== $topic || ($event['SignatureVersion'] ?? null) !== '2'
            || !in_array($type, ['Notification', 'SubscriptionConfirmation'], true)
            || !is_string($url) || !preg_match('~^https://' . preg_quote($host, '~')
                . '/SimpleNotificationService-[a-fA-F0-9]{32}\\.pem$~D', $url)
            || !is_string($encoded) || strlen($encoded) > 1024
            || ($signature = base64_decode($encoded, true)) === false
        ) {
            return false;
        }
        $fields = ['Message', 'MessageId'];
        if ($type === 'SubscriptionConfirmation') {
            $fields[] = 'SubscribeURL';
        } elseif (array_key_exists('Subject', $event)) {
            $fields[] = 'Subject';
        }
        $fields[] = 'Timestamp';
        if ($type === 'SubscriptionConfirmation') {
            $fields[] = 'Token';
        }
        array_push($fields, 'TopicArn', 'Type');
        $signed = '';
        foreach ($fields as $field) {
            if (!is_string($event[$field] ?? null)) {
                return false;
            }
            $signed .= $field . "\n" . $event[$field] . "\n";
        }
        $timestamp = strtotime($event['Timestamp']);
        if (!$timestamp || $timestamp < time() - 3 * 86400 || $timestamp > time() + 300) {
            return false;
        }

        $key = 'kramkit_email_sns_' . hash('sha256', $url);
        $certificate = $this->cache->load($key);
        if (!$certificate) {
            $response = $this->read($url);
            $certificate = $response['body'] ?? '';
            if ($certificate === '' || !openssl_x509_read($certificate)) {
                throw new \RuntimeException('SNS signing certificate is unavailable.');
            }
            $this->cache->save($certificate, $key, [], 21600);
        }
        $details = openssl_x509_parse($certificate);
        return $details && $timestamp >= $details['validFrom_time_t'] && $timestamp <= $details['validTo_time_t']
            && openssl_verify($signed, $signature, $certificate, OPENSSL_ALGO_SHA256) === 1;
    }

    public function confirm(array $event, string $topic): bool
    {
        $token = $event['Token'];
        if (!preg_match('/^[a-fA-F0-9]{20,1024}$/D', $token)) {
            return false;
        }
        $url = 'https://' . self::hostname($topic) . '/?' . http_build_query([
            'Action' => 'ConfirmSubscription', 'TopicArn' => $topic, 'Token' => $token,
        ], '', '&', PHP_QUERY_RFC3986);
        return $this->read($url) !== null;
    }

    private function read(string $url): ?array
    {
        $curl = curl_init($url);
        if (!$curl) {
            return null;
        }
        $body = '';
        curl_setopt_array($curl, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 16384) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        try {
            return curl_exec($curl) && curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200 ? ['body' => $body] : null;
        } finally {
            curl_close($curl);
        }
    }
}
