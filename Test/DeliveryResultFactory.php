<?php

declare(strict_types=1);

namespace Magento\Framework\Controller\Result;

/** Source-only stand-in for the Magento-generated factory. */
class RawFactory
{
    public function create(array $data = []): Raw
    {
        return new Raw();
    }
}
