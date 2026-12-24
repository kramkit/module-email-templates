<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Studio;

use KramKit\EmailTemplates\Model\AssetStorage;
use KramKit\EmailTemplates\Model\Composition;
use KramKit\EmailTemplates\Model\Design\Validator;
use KramKit\EmailTemplates\Model\Dynamic\Manager;
use KramKit\EmailTemplates\Model\Library;
use KramKit\EmailTemplates\Model\Workspace;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Review
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Composition $composer,
        private readonly Library $library,
        private readonly Workspace $workspace,
        private readonly ScopeConfigInterface $config,
        private readonly StoreManagerInterface $stores,
        private readonly Manager $dynamic,
        private readonly Filesystem $filesystem,
        private readonly \KramKit\EmailTemplates\Model\Publisher $publisher,
        private readonly AssetStorage $assets,
        private readonly SpamRisk $spamRisk
    ) {
    }

    public function run(string $operation, array $request, int $author): array
    {
        if ($operation === 'coverage') {
            return $this->coverage((int)$request['store_id']);
        }
        if ($operation === 'health') {
            return $this->health($request['document'], !empty($request['remote']));
        }
        $id = (int)$request['id'];
        $doc = $this->workspace->get($id)['document'];
        if ($doc['version'] !== ($request['version'] ?? 0)) {
            throw new LocalizedException(__('Refresh the saved design before comparing.'));
        }
        $preview = $this->composer->preview($doc);
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_email_baseline');
        $current = [
            'design_id' => $id, 'version' => $doc['version'], 'author' => $author,
            'subject' => $preview['subject'], 'html' => $preview['html'], 'saved_at' => gmdate('Y-m-d H:i:s'),
            'digest' => hash('sha256', $preview['subject'] . "\n" . $preview['html']),
        ];
        if ($operation === 'baseline') {
            $db->insertOnDuplicate($table, $current);
        }
        $before = $db->fetchRow($db->select()->from($table)->where('design_id = ?', $id));
        return ['current' => $current, 'before' => $before ?: null,
            'changed' => $before && !hash_equals($before['digest'], $current['digest'])];
    }

    private function coverage(int $store): array
    {
        if (!isset($this->stores->getStores()[$store])) {
            throw new LocalizedException(__('Choose a store to inspect.'));
        }
        $rows = $this->workspace->listing();
        $templates = array_column(array_filter($rows, static fn($r) => $r['template_id']), null, 'template_id');
        $db = $this->resource->getConnection();
        $resources = $db->fetchPairs($db->select()->from($this->resource->getTableName('kramkit_email_resource'),
            ['resource_id', 'version']));
        $ids = $db->fetchCol($db->select()->from($this->resource->getTableName('email_template'), 'template_id'));
        $drafts = $db->fetchAssoc($db->select()->from($this->resource->getTableName('kramkit_email_design'),
            ['design_id', 'document', 'fingerprint'])->where('deleted_at IS NULL'));
        $locale = fn(int $id) => $this->config->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $id);
        $destinationLocale = $locale($store);
        $stores = $this->stores->getStores();
        $local = $sources = $foreignCopies = $locales = [];
        foreach ($rows as $row) {
            $source = $row['source'];
            $sources[$source] = true;
            $view = $row['store_id'];
            if ($view === $store) {
                $local[$source][] = $row;
            } elseif (isset($stores[$view], $drafts[$row['id']])) {
                $locales[$view] ??= $locale($view);
                if ($destinationLocale !== $locales[$view]) {
                    // Index the exact stored JSON once, even when many local drafts share a source.
                    $foreignCopies[$source][$drafts[$row['id']]['document']] = true;
                }
            }
        }
        $result = [];
        foreach ($this->library->all() as $code => $event) {
            $configured = $event['path'] ? $this->config->getValue($event['path'], ScopeInterface::SCOPE_STORE, $store) : null;
            $owner = $templates[(int)$configured] ?? null;
            $scoped = $local[$code] ?? [];
            $issues = [];
            if ($configured && ctype_digit((string)$configured) && !in_array($configured, $ids)) {
                $issues[] = (string)__('Assigned template is missing.');
            }
            if (isset($sources[$code]) && !$scoped) {
                $issues[] = (string)__('No local translation draft.');
            }
            if ($owner && $owner['source'] !== $code) {
                $issues[] = (string)__('Check the assigned event.');
            }
            foreach ($scoped as $item) {
                if ($item['workflow'] === 'failed') {
                    $issues[] = (string)__('Scheduled publication failed.');
                }
                if ($item['assigned'] && $item['scope'] === 'stores' && $item['template_id'] !== (int)$configured) {
                    $issues[] = (string)__('Assignment changed outside the studio.');
                }
                $saved = $drafts[$item['id']] ?? null;
                if (!$saved) {
                    continue;
                }
                $doc = $item + json_decode($saved['document'], true, 56, JSON_THROW_ON_ERROR);
                if ($item['template_id'] && !$this->publisher->matchesPublished($item['template_id'], (string)$saved['fingerprint'])) {
                    $issues[] = (string)__('Published content is missing or changed outside the studio.');
                }
                if (isset($foreignCopies[$code][$saved['document']])) {
                    $issues[] = (string)__('Identical draft in a different locale. Check the translation.');
                }
                foreach (Validator::walk($doc['design']['blocks']) as $block) {
                    foreach ([$block['src'] ?? '', $block['dark_src'] ?? ''] as $src) {
                        if (str_starts_with($src, '@media/') && !$this->filesystem->getDirectoryRead(DirectoryList::MEDIA)
                            ->isFile(substr($src, 7))) {
                            $issues[] = (string)__('Missing media. Open Health check for the affected block.');
                        }
                    }
                }
                foreach (Resources::links($doc) as $id => $revision) {
                    if ($revision !== (int)($resources[$id] ?? 0)) {
                        $issues[] = (string)__('Outdated resource #%1.', $id);
                    }
                }
                try {
                    $this->composer->normalize($doc);
                } catch (LocalizedException $error) {
                    $issues[] = $error->getMessage();
                }
            }
            $custom = is_string($configured) && $configured !== '' && $configured !== $code;
            $result[] = ['source' => $code, 'label' => $event['label'], 'issues' => array_values(array_unique($issues)),
                'kind' => $owner ? 'Branded' : ($custom || ctype_digit((string)$configured) ? 'Custom' : 'Native'),
                'active' => $owner['name'] ?? (string)$configured,
                'pending' => count(array_filter($scoped, static fn($r) => $r['version'] !== $r['published'])),
                'drafts' => $scoped];
        }
        return $result;
    }

    private function health(array $input, bool $remote): array
    {
        $issues = [];
        $warn = static function (string $path, string $text) use (&$issues): void {
            $issues[] = ['path' => $path, 'message' => $text];
        };
        $source = (string)($input['source'] ?? '');
        $variables = $this->dynamic->run('dynamic_variables', $input, 0);
        $known = array_keys($this->library->all()[$source]['tokens'] ?? []);
        foreach ($variables['variables'] as $variable) {
            $known[] = 'kk_global.' . $variable['code'];
        }
        $scan = static function ($value, $path) use ($known, $warn): void {
            preg_match_all('~\[\[([^\]]+)\]\]~u', json_encode($value, JSON_THROW_ON_ERROR), $matches);
            foreach (array_unique($matches[1]) as $name) {
                if (!in_array($name, $known, true)) {
                    $warn($path, (string)__('Replace unknown variable %1 using the variable picker.', $name));
                }
            }
        };
        $scan([$input['design']['subject'] ?? '', $input['design']['preheader'] ?? ''], '');
        foreach (self::paths($input['design']['blocks'] ?? []) as $path => $block) {
            unset($block['columns']);
            $scan($block, (string)$path);
        }
        $bytes = $files = 0;
        $checks = [];
        $spamRisk = null;
        try {
            $doc = $this->composer->normalize($input, false);
            $design = $doc['design'];
            $theme = $design['theme'];
            $fragment = isset($this->library->all()[$doc['source']]['fragment']);
            if (!$fragment && !in_array('native', array_column($design['blocks'], 'type'), true)) {
                $warn('', (string)__('Insert Event details before assigning this design.'));
            }
            if (!$fragment && !$design['preheader']) {
                $warn('', (string)__('Add inbox preview text in Message.'));
            }
            foreach (self::paths($design['blocks']) as $path => $block) {
                $path = (string)$path;
                $type = $block['type'];
                if ($type === 'image' && !trim($block['text'])) {
                    $warn($path, (string)__('Describe the image for readers who disable downloads.'));
                }
                if (!in_array($type, ['image', 'spacer', 'divider', 'native'], true)) {
                    $foreground = $block['color'] ?: ($type === 'button' ? '#FFFFFF' : $theme['ink']);
                    $background = $block['background'] ?: ($type === 'button' ? $theme['accent'] : $theme['surface']);
                    $ratio = self::contrast($foreground, $background);
                    if ($ratio < ($block['size'] >= 24 ? 3 : 4.5)) {
                        $warn($path, (string)__('Contrast %1 to 1. Increase the difference between text and background.', round($ratio, 2)));
                    }
                    if ($block['size'] < 13) {
                        $warn($path, (string)__('Increase the font size for small screens.'));
                    }
                }
                $links = [$block['url'], $block['src'], $block['dark_src'] ?? ''];
                foreach ($block['rich'] ?? [] as $markup) {
                    preg_match_all('~(?:src|href)="([^"]+)"~', $markup, $matches);
                    foreach ($matches[1] as $url) {
                        $links[] = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    }
                    if (preg_match('~<img\b(?![^>]*\balt="[^"]+")[^>]*>~', $markup)) {
                        $warn($path, (string)__('Add alternative text to each inline image.'));
                    }
                }
                foreach (array_filter($links) as $url) {
                    if (str_starts_with($url, '@media/')) {
                        if (!$this->filesystem->getDirectoryRead(DirectoryList::MEDIA)->isFile(substr($url, 7))) {
                            $warn($path, (string)__('Replace missing media %1.', $url));
                        }
                    } elseif (str_starts_with($url, 'https://') && !isset($checks[$url])) {
                        $checks[$url] = $remote && count($checks) < 10 ? $this->probe($url) : 0;
                        if ($checks[$url] >= 400) {
                            $warn($path, (string)__('Check %1. The server returned HTTP %2.', $url, $checks[$url]));
                        }
                    }
                }
            }
            foreach ($doc['mail']['attachments'] as $rule) {
                if ($rule['type'] === 'static' && $rule['enabled']) {
                    $files += strlen($this->assets->attachment($rule['file'], $rule['filename']));
                }
            }
            if ($files >= 5242880) {
                $warn('', (string)__('Reduce attachments before transport encoding increases message size.'));
            }
            $preview = $this->composer->preview($doc);
            $bytes = strlen($preview['html']);
            $spamRisk = $this->spamRisk->assess($preview['subject'], $preview['html']);
            foreach ($preview['warnings'] as $warning) {
                $warn('', (string)$warning);
            }
            if ($bytes >= 100 * 1024) {
                $warn('', (string)__('Shorten this message to reduce the risk of clipping in Gmail.'));
            }
            if (preg_match('/display\s*:\s*(flex|grid)|position\s*:\s*(absolute|fixed)|background-image|border-radius\s*:\s*[1-9]/i', $preview['html'])) {
                $warn('', (string)__('Check layout and rounded corners in Outlook. Keep important content readable without CSS.'));
            }
        } catch (LocalizedException $error) {
            $warn('', $error->getMessage());
        }
        return compact('issues', 'bytes', 'files', 'checks') + ['spam_risk' => $spamRisk];
    }

    private static function paths(array $blocks, string $prefix = ''): iterable
    {
        foreach ($blocks as $index => $block) {
            if (!is_array($block)) {
                continue;
            }
            $path = $prefix . $index;
            yield $path => $block;
            foreach ($block['columns'] ?? [] as $lane => $column) {
                yield from self::paths($column['blocks'] ?? [], $path . '.' . $lane . '.');
            }
        }
    }

    public static function contrast(string $a, string $b): float
    {
        $luminance = static function ($hex) {
            $colors = array_map(static function ($pair) {
                $value = hexdec($pair) / 255;
                return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
            }, str_split(substr($hex, 1), 2));
            return $colors[0] * 0.2126 + $colors[1] * 0.7152 + $colors[2] * 0.0722;
        };
        $left = $luminance($a);
        $right = $luminance($b);
        return (max($left, $right) + 0.05) / (min($left, $right) + 0.05);
    }

    /** Explicit checks only. Pin a public address and never follow a redirect or probe generated account links. */
    private function probe(string $url): int
    {
        $parts = parse_url($url);
        $host = $parts['host'] ?? '';
        if (!Validator::isHttpsUrl($url) || !preg_match('/^[a-z0-9][a-z0-9.-]*\.[a-z]{2,}$/iD', $host)
            || isset($parts['query']) || ($parts['port'] ?? 443) !== 443 || !function_exists('curl_init')) {
            return 0;
        }
        $ip = gethostbyname($host);
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
            return 0;
        }
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_NOBODY => true, CURLOPT_PROXY => '', CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT_MS => 1800, CURLOPT_CONNECTTIMEOUT_MS => 900,
            CURLOPT_RESOLVE => [$host . ':443:' . $ip], CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
        curl_exec($curl);
        return (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    }
}
