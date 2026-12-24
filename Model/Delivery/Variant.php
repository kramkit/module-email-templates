<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Delivery;

use KramKit\EmailTemplates\Model\Mail\Message;
use Magento\Email\Model\TemplateFactory;
use Magento\Framework\App\Area;
use Magento\Framework\Mail\Address;
use Magento\Framework\Mail\EmailMessageInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Part\TextPart;

class Variant
{
    public function __construct(
        private readonly Experiments $experiments,
        private readonly SalesContext $sales,
        private readonly Policy $policy,
        private readonly TemplateFactory $templates,
        private readonly LoggerInterface $logger
    ) {
    }

    public function apply(EmailMessageInterface $message, array $state): array
    {
        $store = $this->sales->store($state);
        $id = $state['id'] ?? null;
        if (!$this->policy->enabled($store) || !$this->policy->flag('experiments', $store)
            || $this->policy->smtpDisabled($store) || ($state['options']['area'] ?? null) !== Area::AREA_FRONTEND
            || (!is_int($id) && !is_string($id)) || !ctype_digit((string)$id)
        ) {
            return $state;
        }
        try {
            $context = $this->sales->describe($state, (string)$id, $store);
            $to = $message->getTo();
            if (!$context['published'] || !$context['entity_id'] || $context['email'] === '' || count($to) !== 1
                || $message->getCc() || $message->getBcc() || !reset($to) instanceof Address
                || !hash_equals($this->policy->recipientHash($context['email']),
                    $this->policy->recipientHash(reset($to)->getEmail()))
            ) {
                return $state;
            }
            $test = $this->experiments->choose($store, (int)$id, $this->policy->recipientHash($context['email']));
            if (!$test) {
                return $state;
            }
            if ($test['arm'] === 'B'
                && !$this->render($message, $test['template'], $state['vars'], $store, $test['mode'])
            ) {
                return $state;
            }
            return $state + [
                'rendered_template' => (int)$test['template']['template_id'],
                'rendered_revision' => (int)$test['template']['published'],
                'experiment_id' => (int)$test['experiment_id'], 'experiment_arm' => $test['arm'],
            ];
        } catch (\Throwable $error) {
            $this->logger->warning('Email experiment could not be applied.', ['error_type' => $error::class]);
            return $state;
        }
    }

    private function render(
        EmailMessageInterface $message,
        array $design,
        array $vars,
        int $store,
        string $mode
    ): bool
    {
        $mime = Message::fromMagento($message);
        $original = $mime?->body();
        if (!$original instanceof TextPart || $original->getMediaSubtype() !== 'html') {
            return false;
        }
        $template = $this->templates->create();
        $template->setDesignConfig(['area' => Area::AREA_FRONTEND, 'store' => $store]);
        $template->addData(array_intersect_key($design, array_flip([
            'template_subject', 'template_text', 'template_styles', 'orig_template_code', 'template_type',
        ])));
        $template->setId($design['template_id']);
        $template->setData('use_absolute_links', true);

        $invalid = '/\{\{(?:var|trans|layout|block|depend|if|template)\b|Error filtering template/';
        $body = $mode === 'subject' ? null : $template->getProcessedTemplate($vars);
        if ($body !== null && (!str_contains($body, 'class="kk-email"') || preg_match($invalid, $body))) {
            return false;
        }
        $subject = $mode === 'design' ? null
            : html_entity_decode($template->getProcessedTemplateSubject($vars), ENT_QUOTES, 'UTF-8');
        if ($subject !== null && (trim($subject) === '' || preg_match('/[\x00-\x1f\x7f]/', $subject)
            || preg_match($invalid, $subject))) {
            return false;
        }
        $restore = null;
        if ($body !== null) {
            $charset = $original->getPreparedHeaders()->getHeaderParameter('Content-Type', 'charset') ?: 'UTF-8';
            $restore = $mime->replaceBody(new TextPart($body, $charset, 'html'));
        }
        try {
            if ($subject !== null) {
                $mime->setSubject($subject);
            }
        } catch (\Throwable $error) {
            $restore?->__invoke();
            throw $error;
        }
        return true;
    }
}
