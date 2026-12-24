<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Plugin;

use KramKit\EmailTemplates\Model\Delivery\Recorder;
use Magento\Framework\Mail\TransportInterface;

class DeliveryTransport
{
    public function __construct(private readonly Recorder $recorder)
    {
    }

    public function aroundSendMessage(TransportInterface $transport, callable $proceed): mixed
    {
        return $this->recorder->send($transport, $proceed);
    }
}
