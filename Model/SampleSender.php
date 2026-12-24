<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model;

use KramKit\EmailTemplates\Model\Mail\Message;
use KramKit\EmailTemplates\Model\Mail\MimeComposer;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Mail\Address;
use Magento\Framework\Mail\EmailMessageInterfaceFactory;
use Magento\Framework\Mail\MimeMessageInterfaceFactory;
use Magento\Framework\Mail\MimePartInterfaceFactory;
use Magento\Framework\Mail\Template\SenderResolverInterface;
use Magento\Framework\Mail\TransportInterfaceFactory;
use Magento\Store\Model\ScopeInterface;
use Symfony\Component\Mime\Part\TextPart;

class SampleSender
{
    public function __construct(
        private ScopeConfigInterface $config,
        private SenderResolverInterface $senderResolver,
        private MimePartInterfaceFactory $partFactory,
        private MimeMessageInterfaceFactory $bodyFactory,
        private EmailMessageInterfaceFactory $messageFactory,
        private TransportInterfaceFactory $transportFactory,
        private MimeComposer $composer
    ) {
    }

    public function send(string $email, int $storeId, array $rendered, string $samplePdf = ''): void
    {
        if (
            $email !== trim($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || preg_match('/[\r\n\x00]/', $email) || $storeId < 1
        ) {
            throw new LocalizedException(__('Enter one valid email address and select a store.'));
        }
        $subject = $rendered['subject'] ?? null;
        $html = $rendered['html'] ?? null;
        if (
            !is_string($subject) || trim($subject) === '' || preg_match('/[\x00-\x1f\x7f]/', $subject)
            || !is_string($html)
        ) {
            throw new LocalizedException(__('The preview subject or HTML is invalid.'));
        }
        // Magento's transport plugin also checks the current store without a scope ID.
        if (
            $this->config->isSetFlag('system/smtp/disable', ScopeInterface::SCOPE_STORE, $storeId)
            || $this->config->isSetFlag('system/smtp/disable', ScopeInterface::SCOPE_STORE)
        ) {
            throw new LocalizedException(__('Email sending is disabled for this store or the current store.'));
        }
        $sender = $this->senderResolver->resolve('general', $storeId);
        $part = $this->partFactory->create(['content' => $html, 'type' => 'text/html']);
        $body = $this->bodyFactory->create(['parts' => [$part]]);
        $message = $this->messageFactory->create([
            'body' => $body,
            'to' => [new Address($email, null)],
            'from' => [new Address($sender['email'], $sender['name'])],
            'subject' => '[Preview] ' . $subject,
            'encoding' => 'utf-8',
        ]);
        $mime = Message::fromMagento($message);
        $htmlBody = $mime?->body();
        if (!$htmlBody instanceof TextPart || $htmlBody->getMediaSubtype() !== 'html') {
            throw new LocalizedException(__('The configured mail transport does not support preview messages.'));
        }
        $files = [];
        if ($samplePdf !== '') {
            $allowed = explode(',', (string)$this->config->getValue(
                Mail\AttachmentFormats::CONFIG_FORMATS, ScopeInterface::SCOPE_STORE, $storeId
            ));
            if (!$this->config->isSetFlag(Mail\AttachmentFormats::CONFIG_ENABLED) || !in_array('pdf', $allowed, true)) {
                throw new LocalizedException(__('PDF delivery is disabled for this store.'));
            }
            $files[] = Mail\SamplePdf::part($samplePdf);
        }
        $mime->replaceBody($this->composer->compose($htmlBody, true, $files));
        $this->transportFactory->create(['message' => $message])->sendMessage();
    }
}
