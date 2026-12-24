<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Controller\Tracking;

use KramKit\EmailTemplates\Model\Delivery\Policy;
use KramKit\EmailTemplates\Model\Delivery\Repository;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Psr\Log\LoggerInterface;

class Postmark implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly RawFactory $results,
        private readonly Policy $policy,
        private readonly Repository $repository,
        private readonly LoggerInterface $logger
    ) {
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return $this->authenticated($request);
    }

    public function execute()
    {
        $result = $this->results->create()->setContents('')->setHeader('Cache-Control', 'private, no-store', true);
        if (!$this->request instanceof Http || !$this->authenticated($this->request)) {
            return $result->setHttpResponseCode(403);
        }
        $content = $this->request->getContent();
        if (strlen($content) > 65536) {
            return $result->setHttpResponseCode(413);
        }
        $event = json_decode($content, true, 12);
        if (!is_array($event)) {
            return $result->setHttpResponseCode(400);
        }
        $type = $event['RecordType'] ?? null;
        $reference = $event['Metadata']['kramkit-delivery'] ?? null;
        $email = $type === 'Delivery' ? ($event['Recipient'] ?? null) : ($event['Email'] ?? null);
        if (($type === 'Delivery' || $type === 'Bounce') && Policy::validToken($reference)
            && is_string($email) && Policy::validEmail($email)
        ) {
            try {
                $this->repository->provider($reference, $email, $type === 'Delivery' ? 'delivered' : 'bounced');
            } catch (\Throwable $error) {
                $this->logger->warning('Postmark delivery event could not be saved.', ['error_type' => $error::class]);
                return $result->setHttpResponseCode(503);
            }
        }
        return $result->setHttpResponseCode(200);
    }

    private function authenticated(RequestInterface $request): bool
    {
        if (!$request instanceof Http || !$request->isSecure()) {
            return false;
        }
        $supplied = $request->getHeader('X-KramKit-Postmark-Secret');
        $secret = $this->policy->providerSecret();
        return $secret !== '' && is_string($supplied) && strlen($supplied) <= 100 && hash_equals($secret, $supplied);
    }
}
