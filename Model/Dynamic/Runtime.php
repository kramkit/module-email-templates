<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Dynamic;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Shipment\Track;
use Magento\Shipping\Helper\Data as Shipping;
use Psr\Log\LoggerInterface;

class Runtime
{
    private const SOURCE = '[a-zA-Z0-9_]{1,128}';
    private const MARKER = '~<!--kk-dynamic:(' . self::SOURCE . ')-->~';
    private const RULE_OPEN = '~^<!--kk-condition:([A-Za-z0-9+/=]+)-->$~D';
    private const RULE_CLOSE = '<!--/kk-condition-->';
    private const RULE_TAG = '~(<!--kk-condition:[A-Za-z0-9+/=]+-->|<!--/kk-condition-->)~';
    private const TRACKING = '~<!--kk-tracking-->(.*?)<!--/kk-tracking-->~s';

    private array $active = [];

    public function __construct(
        private readonly Settings $settings,
        private readonly Context $context,
        private readonly Variables $variables,
        private readonly Shipping $shipping,
        private readonly LoggerInterface $logger,
        private readonly Commerce $commerce
    ) {
    }

    public static function validSource(string $source): bool
    {
        return (bool) preg_match('~^' . self::SOURCE . '$~D', $source);
    }

    public static function marker(string $source): string
    {
        return self::validSource($source) ? '<!--kk-dynamic:' . $source . '-->' : '';
    }

    public static function source(string $html): string
    {
        // The compiler places its metadata at the opening of the marked email document.
        return preg_match(self::MARKER, $html, $match) && str_contains($html, 'class="kk-email"') ? $match[1] : '';
    }

    public static function conditional(string $content, array $rules): string
    {
        if (!$rules || $content === '') {
            return $content;
        }
        return '<!--kk-condition:' . base64_encode(json_encode($rules, JSON_THROW_ON_ERROR))
            . '-->' . $content . '<!--/kk-condition-->';
    }

    public static function trackingLink(string $content): string
    {
        return $content === '' ? '' : '<!--kk-tracking-->' . $content . '<!--/kk-tracking-->';
    }

    public function prepare(string $content, string $source, int $storeId, array $vars, bool $body): array
    {
        preg_match_all('~\{\{var\s+kk_global\.(' . Variables::CODE . ')\b~', $content, $references);
        $codes = array_values(array_unique($references[1]));
        $usesTracking = str_contains($content, 'kk_tracking.') || str_contains($content, '<!--kk-tracking-->');
        $scoped = $body && str_starts_with($source, 'sales_email_shipment_');
        $rules = $body && str_contains($content, '<!--kk-condition:');
        $settings = [];
        if ($codes || $usesTracking || $scoped || $rules) {
            try {
                $settings = $this->settings->read($storeId)['settings'];
            } catch (\Throwable $exception) {
                $this->logger->warning('Email Studio could not read dynamic settings.');
            }
        }
        $method = ($vars['order'] ?? null) instanceof Order ? (string) $vars['order']->getShippingMethod() : '';
        // Magento's strict resolver accesses nested array keys directly.
        $vars['kk_global'] = $codes
            ? $this->variables->resolve($settings['variables'] ?? [], $source, $storeId, $vars, $codes) + array_fill_keys($codes, '')
            : [];
        $vars['kk_tracking'] = ($usesTracking ? $this->trackingValues($source, $settings['tracking'] ?? [], $method, $vars) : [])
            + ['url' => '', 'number' => ''];
        if ($body) {
            $content = preg_replace(self::MARKER, '', $content, 1) ?? $content;
            if ($rules) {
                $content = $this->evaluate($content, $vars, $source, $settings['business_groups'] ?? []);
            }
            if ($usesTracking) {
                $content = preg_replace(self::TRACKING, empty($vars['kk_tracking']['url']) ? '' : '$1', $content) ?? $content;
            }
            $content = $this->commerce->render($content, $storeId, $vars);
        }
        return [$content, $vars, $scoped ? ['mappings' => $settings['tracking'] ?? [], 'method' => $method] : []];
    }

    private function evaluate(string $content, array $vars, string $source, array $businessGroups): string
    {
        $decoded = [];
        $fields = [];
        $parts = preg_split(self::RULE_TAG, $content, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $content;
        }
        foreach ($parts as $index => $part) {
            if ($index % 2 === 0 || !preg_match(self::RULE_OPEN, $part, $match)) {
                continue;
            }
            $metadata = $match[1];
            if (isset($decoded[$metadata])) {
                continue;
            }
            try {
                $rule = Rules::normalize(json_decode((string) base64_decode($metadata, true), true, 16, JSON_THROW_ON_ERROR));
                $decoded[$metadata] = $rule;
                $fields = array_merge($fields, self::fields($rule));
            } catch (\Throwable $exception) {
                // A damaged condition hides only its own optional block.
                $decoded[$metadata] = false;
            }
        }
        try {
            $facts = $this->context->facts($vars, $source, array_values(array_unique($fields)), $businessGroups);
        } catch (\Throwable $exception) {
            $this->logger->warning('Email Studio could not evaluate transaction context.');
            $facts = [];
        }
        $output = '';
        $visible = [true];
        foreach ($parts as $index => $part) {
            if ($index % 2 === 0) {
                if (end($visible)) {
                    $output .= $part;
                }
            } elseif ($part === self::RULE_CLOSE) {
                if (count($visible) > 1) {
                    array_pop($visible);
                }
            } elseif (preg_match(self::RULE_OPEN, $part, $match)) {
                $rule = $decoded[$match[1]] ?? false;
                $visible[] = end($visible) && is_array($rule) && $rule && Rules::matches($rule, $facts);
            }
        }
        return $output;
    }

    private static function fields(array $rule): array
    {
        $fields = [];
        foreach ($rule['children'] ?? [] as $child) {
            $fields = array_merge($fields, isset($child['field']) ? [$child['field']] : self::fields($child));
        }
        return $fields;
    }

    private function trackingValues(string $source, array $mappings, string $method, array $vars): array
    {
        if (isset($vars['kk_simulation'])) {
            $facts = $this->context->facts($vars, $source, ['tracking'], []);
            if (!empty($facts['tracking'])) {
                $number = 'KK-SAMPLE-123';
                $url = Tracking::link($mappings, $facts['shipping'] ?? '', '', $number);
                return ['number' => $number, 'url' => $url ?: 'https://example.com/preview/tracking'];
            }
            return [];
        }
        try {
            foreach ($this->context->tracks($vars) as $track) {
                $url = Tracking::link($mappings, $method, $track['carrier'], $track['number']);
                if ($url === '' && $track['track'] instanceof Track) {
                    $url = (string) $this->shipping->getTrackingPopupUrlBySalesModel($track['track']);
                }
                if ($url !== '') {
                    return ['number' => $track['number'], 'url' => $url];
                }
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('Email Studio could not resolve shipment tracking.');
        }
        return [];
    }

    public function within(array $scope, callable $render): mixed
    {
        $previous = $this->active;
        $this->active = $scope;
        try {
            return $render();
        } finally {
            $this->active = $previous;
        }
    }

    public function trackUrl(Track $track): string
    {
        return $this->active
            ? Tracking::link($this->active['mappings'], $this->active['method'], (string) $track->getCarrierCode(), (string) $track->getTrackNumber())
            : '';
    }
}
