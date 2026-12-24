<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Dynamic;

/** Contribute text values that merchants can map to globally reusable variables. */
interface VariableProviderInterface
{
    /** @return array<string, string> A stable field code and a display label for each offered value. */
    public function fields(): array;

    /** Values may be unavailable for an event. Return null or an empty string to use the merchant fallback. */
    public function resolve(string $field, string $event, int $storeId, array $templateVariables): ?string;
}
