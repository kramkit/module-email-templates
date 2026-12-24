<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Delivery;

use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Mime\Part\AbstractPart;
use Symfony\Component\Mime\Part\Multipart\AlternativePart;
use Symfony\Component\Mime\Part\Multipart\MixedPart;
use Symfony\Component\Mime\Part\TextPart;

class Tracking
{
    public function __construct(
        private readonly Policy $policy,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function prepare(AbstractPart $body, int $storeId): array
    {
        $opens = $this->policy->flag('opens', $storeId);
        $click = $this->policy->flag('clicks', $storeId);
        if (!$opens && !$click) {
            return [$body, null, []];
        }
        $store = $this->stores->getStore($storeId);
        if (!$store instanceof Store || $this->storefront($store) === null) {
            return [$body, null, []];
        }
        $open = $opens ? $this->policy->token() : null;
        $links = [];
        $revenue = $this->policy->flag('revenue', $storeId) && $this->policy->flag('purchases', $storeId);
        $instrument = function (string $html) use ($store, $open, $click, $revenue, &$links): string {
            if ($click) {
                $rows = [];
                $html = preg_replace_callback(
                    '~<!--.*?-->|<(/?)tr\b[^>]*>|(<a\b[^>]{0,4000}?\shref\s*=\s*)(["\'])([^"\']{1,1000})\3~is',
                    function (array $match) use ($store, $revenue, &$links, &$rows): string {
                        if (str_starts_with($match[0], '<!--')) {
                            return $match[0];
                        }
                        if (!isset($match[4])) {
                            if ($match[1] === '/') {
                                array_pop($rows);
                            } else {
                                $path = preg_match('/\sdata-kk-track-block="([0-9]+(?:\.[0-9]+)*)"/i', $match[0], $block)
                                    && strlen($block[1]) <= 48 ? $block[1] : (end($rows) === false ? '' : end($rows));
                                $rows[] = $path;
                            }
                            return $match[0];
                        }
                        $target = $this->publicTarget(
                            $store,
                            html_entity_decode($match[4], ENT_QUOTES | ENT_HTML5, 'UTF-8')
                        );
                        if ($target === null || count($links) >= 24) {
                            return $match[0];
                        }
                        [$product, $campaign] = $target;
                        $token = $this->policy->token();
                        $url = $this->route($store, 'click', ['ref' => $token, 'product' => $product, 'code' => $campaign]);
                        $path = end($rows);
                        $links[] = [
                            'token' => $this->policy->reference($token),
                            'product_id' => $product,
                            'campaign' => $campaign,
                            'block_path' => $revenue ? ($path === false ? '' : $path) : null,
                        ];
                        return $match[2] . $match[3] . $this->escape($url) . $match[3];
                    },
                    $html
                ) ?? $html;
            }
            if ($open !== null) {
                $img = '<img src="' . $this->escape($this->route($store, 'pixel', ['ref' => $open]))
                    . '" width="1" height="1" alt="" style="border:0" />';
                $index = strripos($html, '</body>');
                $html = $index === false ? $html . $img : substr_replace($html, $img, $index, 0);
            }
            return $html;
        };
        $modified = $this->replaceHtml($body, $instrument);
        return [$modified, $open !== null && $modified !== $body ? $this->policy->reference($open) : null, $links];
    }

    public function destination(Store $store, int $product, string $campaign): ?string
    {
        $base = $this->storefront($store);
        if ($base === null || $product < 0 || !preg_match('/^[a-zA-Z0-9._-]{0,80}$/D', $campaign)) {
            return null;
        }
        $url = $base . ($product ? 'catalog/product/view/id/' . $product . '/' : '');
        return $url . ($campaign === '' ? '' : '?utm_source=store&utm_medium=email&utm_campaign=' . $campaign);
    }

    private function publicTarget(Store $store, string $url): ?array
    {
        $base = $this->storefront($store);
        if ($base === null || !str_starts_with($url, $base)) {
            return null;
        }
        $relative = substr($url, strlen($base));
        [$path, $query] = array_pad(explode('?', $relative, 2), 2, '');
        $product = 0;
        if ($path !== '') {
            if (!preg_match('~^catalog/product/view/id/([1-9][0-9]{0,9})/$~D', $path, $match)
                || (int)$match[1] > 4294967295
            ) {
                return null;
            }
            $product = (int)$match[1];
        }
        $campaign = $product ? 'kramkit_recommendations' : '';
        if ($query !== '') {
            if (!preg_match('/^utm_source=store&(?:amp;)?utm_medium=email&(?:amp;)?utm_campaign=([a-zA-Z0-9._-]{1,80})$/D',
                $query, $match)) {
                return null;
            }
            $campaign = $match[1];
        }
        return $product || $campaign !== '' ? [$product, $campaign] : null;
    }

    private function storefront(Store $store): ?string
    {
        $base = $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, true);
        return str_starts_with($base, 'https://') && !preg_match('/[?#\x00-\x20]/', $base)
            ? rtrim($base, '/') . '/' : null;
    }

    private function route(Store $store, string $action, array $query): string
    {
        $query = ['___store' => $store->getCode()] + array_filter($query, static fn($value) => $value !== '');
        return $this->storefront($store) . 'kkmailtrack/tracking/' . $action . '?'
            . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private function replaceHtml(AbstractPart $body, callable $replace): AbstractPart
    {
        if ($body::class === TextPart::class && $body->getMediaSubtype() === 'html'
            && in_array($body->getDisposition(), [null, 'inline'], true)
        ) {
            $before = $body->getBody();
            if (strlen($before) > 160000) {
                return $body;
            }
            $after = $replace($before);
            if ($before === $after) {
                return $body;
            }
            $headers = $body->getPreparedHeaders();
            $part = new TextPart($after, $headers->getHeaderParameter('Content-Type', 'charset'), 'html',
                $headers->getHeaderBody('Content-Transfer-Encoding'));
            foreach ($body->getHeaders()->all() as $header) {
                $part->getHeaders()->add(clone $header);
            }
            if ($body->getDisposition() === 'inline') {
                $part->setDisposition('inline');
            }
            return $part;
        }
        if ($body instanceof MixedPart || $body instanceof AlternativePart) {
            $parts = $body->getParts();
            $modified = array_map(fn(AbstractPart $part) => $this->replaceHtml($part, $replace), $parts);
            return $parts === $modified ? $body : new ($body::class)(...$modified);
        }
        return $body;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
