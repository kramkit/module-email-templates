<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Dynamic;

use KramKit\EmailTemplates\Model\Library;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class Manager
{
    public function __construct(
        private readonly Settings $settings,
        private readonly RecordSearch $records,
        private readonly Variables $variables,
        private readonly Library $library,
        private readonly StoreManagerInterface $stores,
        private readonly CatalogSearch $catalog
    ) {
    }

    public function run(string $operation, array $data, int $author): array
    {
        $storeId = filter_var($data['store_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $source = $data['source'] ?? '';
        $events = $this->library->all();
        if ($storeId === false || ($storeId !== 0 && !isset($this->stores->getStores()[$storeId]))
            || ($storeId === 0 && !in_array($operation, ['dynamic_list', 'dynamic_save'], true))
            || !is_string($source) || !isset($events[$source])
        ) {
            throw new LocalizedException(__('Choose an available store view and event.'));
        }
        return match ($operation) {
            'dynamic_list' => $this->profile($storeId, $source, $events, $data['preview_store_id'] ?? $storeId),
            'dynamic_save' => $this->save($storeId, $data, $author, $events),
            'dynamic_search' => $this->records->search($source, $storeId, $data),
            'dynamic_commerce_search' => $this->catalog->search($storeId, $data),
            'dynamic_simulate' => ['conditions' => Rules::overrides($data['conditions'] ?? []),
                'facts' => Context::example($source, (string) ($data['scenario'] ?? 'normal'))],
            'dynamic_variables' => $this->search($storeId, $source, $data['query'] ?? ''),
            default => throw new LocalizedException(__('Choose an available dynamic email action.')),
        };
    }

    private function profile(int $storeId, string $source, array $events, mixed $previewStore): array
    {
        $result = $this->settings->read($storeId);
        $previewStore = filter_var($previewStore, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $samples = [];
        if ($previewStore !== false && isset($this->stores->getStores()[$previewStore])) {
            $definitions = $result['settings']['variables'];
            $samples = $this->variables->resolve($definitions, $source, $previewStore, ['kk_simulation' => []], array_column($definitions, 'code'));
        }
        return $result + ['samples' => $samples, 'providers' => $this->variables->providers(), 'presets' => Tracking::PRESETS,
            'events' => array_map(static fn (array $event): string => (string) $event['label'], $events)];
    }

    private function save(int $storeId, array $data, int $author, array $events): array
    {
        $revision = filter_var($data['revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($revision === false) {
            throw new LocalizedException(__('Reload the settings before saving.'));
        }
        $profile = Settings::normalize($data['settings'] ?? null);
        foreach ($profile['variables'] as $row) {
            if (array_diff($row['events'], array_keys($events))) {
                throw new LocalizedException(__('Choose available events for each variable.'));
            }
        }
        return $this->settings->save($storeId, $revision, $profile, $author);
    }

    private function search(int $storeId, string $source, mixed $query): array
    {
        if (!is_string($query) || mb_strlen($query) > 100) {
            throw new LocalizedException(__('Use up to 100 characters to search for variables.'));
        }
        $rows = [];
        foreach ($this->settings->read($storeId)['settings']['variables'] as $row) {
            if (!Variables::available($row, $source)
                || ($query !== '' && mb_stripos($row['label'] . ' ' . $row['code'], $query) === false)
            ) {
                continue;
            }
            $rows[] = ['code' => $row['code'], 'label' => $row['label'] ?: $row['code']];
        }
        return ['variables' => $rows];
    }
}
