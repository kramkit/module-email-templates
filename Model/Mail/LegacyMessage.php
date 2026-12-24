<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Mail;

use Laminas\Mail\Message as LaminasMessage;
use Magento\Framework\Mail\EmailMessageInterface;
use Magento\Framework\Mail\Message;

/** Access the inherited mail backend in Magento 2.4.7, which has no public header writer. */
final class LegacyMessage extends Message
{
    public static function backend(EmailMessageInterface $message): ?LaminasMessage
    {
        $backend = $message instanceof Message ? ($message->zendMessage ?? null) : null;
        return $backend instanceof LaminasMessage ? $backend : null;
    }
}
