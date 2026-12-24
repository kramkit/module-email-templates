<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Plugin;

use KramKit\EmailTemplates\Model\Dynamic\Runtime;
use Magento\Sales\Block\DataProviders\Email\Shipment\TrackingUrl;
use Magento\Sales\Model\Order\Shipment\Track;

class DynamicTracking
{
    public function __construct(private readonly Runtime $runtime)
    {
    }

    public function aroundGetUrl(TrackingUrl $subject, callable $next, Track $track): string
    {
        return $this->runtime->trackUrl($track) ?: $next($track);
    }
}
