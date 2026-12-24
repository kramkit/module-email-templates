<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Dynamic;

use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Variables
{
    public const CODE = '[a-z][a-z0-9_]{0,47}';

    public function __construct(
        private readonly StoreVariables $storeVariables,
        private readonly LoggerInterface $logger,
        private readonly array $providers = []
    ) {
    }

    public function providers(): array
    {
        $options = ['' => (string) __('Fixed value')];
        foreach ($this->allProviders() as $code => $provider) {
            foreach ($provider->fields() as $key => $label) {
                if (is_string($key) && is_string($label) && preg_match('~^' . self::CODE . '$~D', $key)) {
                    $options[$code . '.' . $key] = $label;
                }
            }
        }
        return $options;
    }

    private function allProviders(): array
    {
        $providers = ['store' => $this->storeVariables];
        foreach ($this->providers as $code => $provider) {
            if ($code !== 'store' && is_string($code) && preg_match('~^' . self::CODE . '$~D', $code)
                && $provider instanceof VariableProviderInterface
            ) {
                $providers[$code] = $provider;
            }
        }
        return $providers;
    }

    public static function normalize(mixed $variables): array
    {
        if (!is_array($variables) || !array_is_list($variables) || count($variables) > 60) {
            throw new LocalizedException(__('Use up to 60 global variables.'));
        }
        $rows = [];
        foreach ($variables as $row) {
            if (!is_array($row)) {
                throw new LocalizedException(__('Check the global variable definition.'));
            }
            $code = $row['code'] ?? null;
            $provider = $row['provider'] ?? '';
            $events = $row['events'] ?? [];
            if (!is_string($code) || !preg_match('~^' . self::CODE . '$~D', $code) || isset($rows[$code])
                || !is_string($provider) || !preg_match('~^(?:' . self::CODE . '\.' . self::CODE . ')?$~D', $provider)
                || !is_array($events) || !array_is_list($events) || count($events) > 150
            ) {
                throw new LocalizedException(__('Check the unique variable code, value source and event selection.'));
            }
            foreach ($events as $event) {
                if (!is_string($event) || !Runtime::validSource($event)) {
                    throw new LocalizedException(__('Choose a valid event for the variable.'));
                }
            }
            $rows[$code] = [
                'code' => $code,
                'label' => self::text($row['label'] ?? '', 100),
                'provider' => $provider,
                'value' => self::text($row['value'] ?? '', 1000),
                'fallback' => self::text($row['fallback'] ?? '', 1000),
                'events' => array_values(array_unique($events)),
            ];
        }
        return array_values($rows);
    }

    public function resolve(array $definitions, string $event, int $storeId, array $vars, array $codes): array
    {
        $resolved = [];
        $providers = $this->allProviders();
        foreach ($definitions as $row) {
            if (!in_array($row['code'], $codes, true) || !self::available($row, $event)) {
                continue;
            }
            $value = $row['value'];
            if ($row['provider'] !== '') {
                [$provider, $field] = explode('.', $row['provider']);
                $value = '';
                try {
                    if (isset($providers[$provider]) && isset($providers[$provider]->fields()[$field])) {
                        $value = self::text($providers[$provider]->resolve($field, $event, $storeId, $vars) ?? '', 1000);
                    }
                } catch (\Throwable $exception) {
                    $this->logger->warning('Email Studio variable provider failed.', ['provider' => $provider, 'field' => $field]);
                }
            }
            $resolved[$row['code']] = $value !== '' ? $value : $row['fallback'];
        }
        return $resolved;
    }

    public static function available(array $row, string $event): bool
    {
        return !$row['events'] || in_array($event, $row['events'], true);
    }

    private static function text(mixed $value, int $limit): string
    {
        if (!is_string($value) || mb_strlen($value) > $limit || preg_match('/[{}<>\p{Cc}]/u', $value)) {
            throw new LocalizedException(__('Enter single-line variable text without braces or markup.'));
        }
        return trim($value);
    }
}
