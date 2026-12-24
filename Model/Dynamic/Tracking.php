<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Dynamic;

use Magento\Framework\Exception\LocalizedException;

final class Tracking
{
    public const PRESETS = [
        'DHL' => 'https://www.dhl.com/global-en/home/tracking.html?tracking-id={number}',
        'UPS' => 'https://www.ups.com/track?tracknum={number}',
        'FedEx' => 'https://www.fedex.com/fedextrack/?trknbr={number}',
        'DPD' => 'https://www.dpdgroup.com/nl/mydpd/my-parcels/search?parcelNumber={number}',
        'GLS' => 'https://gls-group.com/US/en/send-and-receive/track-a-parcel/?TrackingNumbers={number}',
        'Royal Mail' => 'https://www.royalmail.com/portal/rm/track?trackNumber={number}',
        'Nova Post' => 'https://novaposhta.ua/tracking/?cargo_number={number}',
    ];

    public static function normalize(mixed $mappings): array
    {
        if (!is_array($mappings) || !array_is_list($mappings) || count($mappings) > 40) {
            throw new LocalizedException(__('Use up to 40 shipment tracking mappings.'));
        }
        $normalized = [];
        $seen = [];
        foreach ($mappings as $mapping) {
            $type = is_array($mapping) ? ($mapping['type'] ?? null) : null;
            $code = $mapping['code'] ?? null;
            $url = $mapping['url'] ?? null;
            if (!in_array($type, ['method', 'carrier'], true) || !is_string($code)
                || !preg_match('/^[a-z0-9][a-z0-9_-]{0,127}$/iD', $code)
                || !is_string($url) || strlen($url) > 700 || !self::template($url)
            ) {
                throw new LocalizedException(__('Enter a shipping method or carrier code and an HTTPS URL containing {number}.'));
            }
            $code = strtolower($code);
            if (isset($seen[$type][$code])) {
                throw new LocalizedException(__('Use one tracking mapping for each shipping method or carrier code.'));
            }
            $seen[$type][$code] = true;
            $normalized[] = ['type' => $type, 'code' => $code, 'url' => $url];
        }
        return $normalized;
    }

    private static function template(string $url): bool
    {
        if (substr_count($url, '{number}') !== 1 || preg_match('~^https://[^/?#]*\{number\}~i', $url)) {
            return false;
        }
        $example = str_replace('{number}', 'sample', $url);
        $parts = parse_url($example);
        return !preg_match('~[\x00-\x20\x7f{}<>"\x27\\\\]~', $example)
            && is_array($parts) && ($parts['scheme'] ?? '') === 'https'
            && !isset($parts['user']) && !isset($parts['pass'])
            && isset($parts['host']) && filter_var($example, FILTER_VALIDATE_URL) !== false;
    }

    public static function link(array $mappings, string $method, string $carrier, string $number): string
    {
        if (trim($number) === '') {
            return '';
        }
        $exact = $fallback = '';
        foreach ($mappings as $mapping) {
            if ($mapping['type'] === 'method' && strcasecmp($method, $mapping['code']) === 0) {
                $exact = $mapping['url'];
            } elseif ($mapping['type'] === 'carrier' && strcasecmp($carrier, $mapping['code']) === 0) {
                $fallback = $mapping['url'];
            }
        }
        $template = $exact ?: $fallback;
        return $template !== '' ? str_replace('{number}', rawurlencode(trim($number)), $template) : '';
    }
}
