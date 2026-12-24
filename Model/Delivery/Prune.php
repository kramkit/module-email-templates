<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Delivery;

class Prune
{
    public function __construct(private readonly Repository $repository)
    {
    }

    public function execute(): void
    {
        $this->repository->prune();
    }
}
