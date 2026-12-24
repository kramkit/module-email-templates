<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Mail;

use Symfony\Component\Mime\Part\TextPart;
use Symfony\Component\Mime\Part\Multipart\AlternativePart;
use Symfony\Component\Mime\Part\Multipart\MixedPart;

class MimeComposer
{
    public function __construct(private PlainText $plainText)
    {
    }

    public function compose(TextPart $html, bool $plain, array $attachments)
    {
        $body = $plain
            ? new AlternativePart(new TextPart($this->plainText->convert($html->getBody()), 'utf-8'), $html)
            : $html;
        return $attachments ? new MixedPart($body, ...$attachments) : $body;
    }
}
