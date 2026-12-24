<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Controller\Tracking;

use KramKit\EmailTemplates\Model\Delivery\Receipts;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Psr\Log\LoggerInterface;

abstract class Provider implements HttpPostActionInterface, CsrfAwareActionInterface
{
    protected const NAME = '';

    public function __construct(
        private readonly RequestInterface $request,
        private readonly RawFactory $results,
        private readonly Receipts $receipts,
        private readonly LoggerInterface $logger
    ) {
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        // Each endpoint authenticates the provider's raw POST inside execute().
        return $request instanceof Http && $request->isSecure();
    }

    public function execute()
    {
        $result = $this->results->create()->setContents('')->setHeader('Cache-Control', 'private, no-store', true);
        if (!$this->request instanceof Http || !$this->request->isSecure()) {
            return $result->setHttpResponseCode(403);
        }
        $body = $this->request->getContent();
        if (!is_string($body) || strlen($body) > 2097152) {
            return $result->setHttpResponseCode(413);
        }
        try {
            return $result->setHttpResponseCode($this->receipts->receive(static::NAME, $this->request, $body));
        } catch (\Throwable $error) {
            $this->logger->warning('Email delivery receipt could not be processed.', [
                'provider' => static::NAME, 'error_type' => $error::class,
            ]);
            return $result->setHttpResponseCode(503);
        }
    }
}
