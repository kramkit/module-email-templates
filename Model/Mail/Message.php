<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Mail;

use Laminas\Mail\Header\GenericHeader;
use Laminas\Mail\Message as LaminasMessage;
use Laminas\Mime\Message as LaminasBody;
use Laminas\Mime\Part as LaminasPart;
use Magento\Framework\Mail\EmailMessageInterface;
use Magento\Framework\Mail\MimePartInterface;
use Symfony\Component\Mime\Message as SymfonyMessage;
use Symfony\Component\Mime\Part\AbstractPart;
use Symfony\Component\Mime\Part\TextPart;

final class Message
{
    /** @var \WeakMap<LaminasBody, AbstractPart>|null */
    private static ?\WeakMap $legacyBodies = null;

    private function __construct(private readonly SymfonyMessage|LaminasMessage $backend)
    {
    }

    public static function fromMagento(EmailMessageInterface $message): ?self
    {
        if (method_exists($message, 'getSymfonyMessage')) {
            $backend = $message->getSymfonyMessage();
            return $backend instanceof SymfonyMessage ? new self($backend) : null;
        }
        $backend = LegacyMessage::backend($message);
        return $backend === null ? null : new self($backend);
    }

    public function body(): ?AbstractPart
    {
        if ($this->backend instanceof SymfonyMessage) {
            return $this->backend->getBody();
        }
        $body = $this->backend->getBody();
        if (!$body instanceof LaminasBody) {
            return null;
        }
        if (isset(self::$legacyBodies[$body])) {
            return self::$legacyBodies[$body];
        }
        $parts = $body->getParts();
        $part = count($parts) === 1 ? reset($parts) : null;
        if ((!$part instanceof LaminasPart && !$part instanceof MimePartInterface)
            || $part->getType() !== 'text/html'
            || !in_array($part->getDisposition(), [null, '', 'inline'], true)
            || ($part instanceof MimePartInterface ? $part->isStream() : $part->getIsStream())
        ) {
            return null;
        }
        return new TextPart($part->getRawContent(), $part->getCharset() ?: 'utf-8', 'html');
    }

    /** Replace the body and return a callback that restores the original body and MIME headers. */
    public function replaceBody(AbstractPart $replacement): \Closure
    {
        if ($this->backend instanceof SymfonyMessage) {
            $original = $this->backend->getBody();
            $this->backend->setBody($replacement);
            return fn() => $this->backend->setBody($original);
        }
        $original = $this->backend->getBody();
        $headers = $this->contentHeaders();
        $body = new LaminasBody();
        $part = new LaminasPart($replacement->bodyToString());
        $part->setType($replacement->getMediaType() . '/' . $replacement->getMediaSubtype());
        $part->setEncoding(null);
        $preparedHeaders = $replacement->getPreparedHeaders();
        $part->setBoundary($preparedHeaders->getHeaderParameter('Content-Type', 'boundary'));
        $part->setCharset($preparedHeaders->getHeaderParameter('Content-Type', 'charset'));
        $body->addPart($part);
        $restore = function () use ($original, $headers): void {
            $this->backend->setBody($original);
            $this->clearContentHeaders();
            foreach ($headers as $header) {
                $this->backend->getHeaders()->addHeader($header);
            }
        };
        // Laminas retains headers for the old body, including transfer encoding, when setBody is called.
        try {
            $this->clearContentHeaders();
            $this->backend->setBody($body);
            $this->clearContentHeaders();
            foreach ($preparedHeaders->all() as $header) {
                $this->backend->getHeaders()->addHeaderLine($header->getName() . ': ' . $header->getBodyAsString());
            }
            self::$legacyBodies ??= new \WeakMap();
            self::$legacyBodies[$body] = $replacement;
        } catch (\Throwable $error) {
            $restore();
            throw $error;
        }
        return $restore;
    }

    public function setSubject(string $subject): void
    {
        if ($this->backend instanceof SymfonyMessage) {
            $headers = $this->backend->getHeaders();
            $existing = $headers->get('Subject');
            if ($existing) {
                $existing->setBody($subject);
            } else {
                $headers->addTextHeader('Subject', $subject);
            }
            return;
        }
        $this->backend->setSubject($subject);
    }

    public function hasHeader(string $name): bool
    {
        return $this->backend->getHeaders()->has($name);
    }

    public function addHeader(string $name, string $value): void
    {
        if ($this->backend instanceof SymfonyMessage) {
            $this->backend->getHeaders()->addTextHeader($name, $value);
            return;
        }
        $header = GenericHeader::fromString($name . ': ' . $value);
        $this->backend->getHeaders()->addHeader($header);
        // Keep ASCII provider tokens unchanged on the wire when Laminas inherits UTF-8 from the message.
        if (preg_match('/^[\x20-\x7e]*$/D', $value)) {
            $header->setEncoding('ASCII');
        }
    }

    public function removeHeader(string $name): void
    {
        if ($this->backend instanceof SymfonyMessage) {
            $this->backend->getHeaders()->remove($name);
            return;
        }
        $headers = $this->backend->getHeaders();
        $header = $headers->get($name);
        if ($header) {
            $headers->removeHeader($header);
        }
    }

    private function contentHeaders(): array
    {
        $headers = [];
        foreach ($this->backend->getHeaders() as $header) {
            if (str_starts_with(strtolower($header->getFieldName()), 'content-')) {
                $headers[] = $header;
            }
        }
        return $headers;
    }

    private function clearContentHeaders(): void
    {
        foreach ($this->contentHeaders() as $header) {
            $this->backend->getHeaders()->removeHeader($header);
        }
    }
}
