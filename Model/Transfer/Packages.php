<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Transfer;

use KramKit\EmailTemplates\Model\AssetStorage;
use KramKit\EmailTemplates\Model\Composition;
use KramKit\EmailTemplates\Model\Design\HtmlSource;
use KramKit\EmailTemplates\Model\Design\RichText;
use KramKit\EmailTemplates\Model\Design\Validator;
use KramKit\EmailTemplates\Model\Workspace;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;
use Magento\Store\Model\StoreManagerInterface;

class Packages
{
    private const FORMAT = 'kramkit-email-package/1';

    public function __construct(
        private readonly Workspace $workspace,
        private readonly Composition $composer,
        private readonly AssetStorage $assets,
        private readonly Filesystem $filesystem,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function export(array $request): array
    {
        $items = isset($request['document']) ? [$request['document']] : ($request['items'] ?? []);
        $this->checkCount($items);
        $members = [];
        $documents = [];
        $total = 0;
        foreach ($items as $item) {
            if (!isset($request['document'])) {
                $saved = $this->workspace->get((int)$item['id'])['document'];
                if ($saved['version'] !== $item['version']) {
                    throw new LocalizedException(__('Refresh the library before exporting changed drafts.'));
                }
                $item = $saved;
            }
            $doc = $this->composer->normalize($item);
            $doc['store_code'] = $this->stores->getStore($doc['store_id'])->getCode();
            unset($doc['store_id']);
            $doc = $this->mapFiles($doc, function (string $src) use (&$members, &$total): string {
                if (!str_starts_with($src, '@media/')) {
                    return $src;
                }
                $bytes = $this->readMedia(substr($src, 7));
                $key = 'images/' . hash('sha256', $bytes);
                $this->add($members, $total, $key, $bytes);
                return '@media/' . $key;
            });
            foreach ($doc['mail']['attachments'] as $rule) {
                if ($rule['type'] === 'static') {
                    $bytes = $this->assets->attachment($rule['file'], $rule['filename']);
                    $this->assets->validateAttachment($bytes, $rule['filename']);
                    $this->add($members, $total, 'files/' . $rule['file'], $bytes);
                }
            }
            $documents[] = $doc;
        }
        $members['manifest.json'] = json_encode(['format' => self::FORMAT, 'designs' => $documents],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return ['archive' => Archive::encode($members), 'count' => count($items)];
    }

    /** Transfer snapshots across installations without carrying local library or cart rule IDs. */
    private function mapFiles(array $doc, callable $transform): array
    {
        unset(
            $doc['design']['brand_id'], $doc['design']['brand_version'], $doc['design']['brand_reconciled'],
            $doc['design']['style_id'], $doc['design']['style_version']
        );
        foreach ($doc['mail']['attachments'] as &$item) {
            unset($item['asset_id'], $item['asset_version']);
        }
        unset($item);
        $doc['design']['blocks'] = Validator::map($doc['design']['blocks'], static function (array $block) use ($transform) {
            unset($block['translation_key'], $block['shared_id'], $block['shared_version'], $block['asset_id'], $block['asset_version'], $block['brand_slot']);
            if ($block['type'] === 'coupon') {
                $block['rule_id'] = 0;
            }
            foreach (['src', 'dark_src'] as $key) {
                if (!empty($block[$key]) && $block['type'] === 'image') {
                    $block[$key] = $transform($block[$key]);
                }
            }
            foreach ($block['rich'] ?? [] as $field => $html) {
                $block['rich'][$field] = RichText::mapImages($html, $transform);
            }
            return $block;
        });
        if (isset($doc['design']['html_source'])) {
            $doc['design']['html_source'] = HtmlSource::mapImages(
                $doc['design']['html_source'],
                static fn(string $src): string => $transform($src, true)
            );
        }
        return $doc;
    }

    private function add(array &$members, int &$total, string $key, string $bytes): void
    {
        if (!isset($members[$key])) {
            $total += strlen($bytes);
            Archive::check($key, strlen($bytes), count($members) + 2, $total);
            $members[$key] = $bytes;
        }
    }

    private function readMedia(string $relative): string
    {
        $root = realpath($this->filesystem->getDirectoryRead(DirectoryList::MEDIA)->getAbsolutePath());
        $path = $root ? realpath($root . '/' . $relative) : false;
        if (!$path || $path !== $root . '/' . $relative || !is_file($path) || filesize($path) > 4194304
            || !preg_match('~^(?:kramkit/email|wysiwyg|catalog/product|email|logo)/.+\.(?:png|jpe?g|webp)$~iD', $relative)) {
            throw new LocalizedException(__('Upload the local image to Email Studio or use an available public media image.'));
        }
        $bytes = (string)file_get_contents($path, false, null, 0, 4194305);
        $this->assets->imageBytes($bytes);
        return $bytes;
    }

    public function inspect(string $path): array
    {
        return $this->prepare($path)['summary'];
    }

    public function import(string $path, string $digest, array $choices, int $author): array
    {
        if (!hash_equals(hash_file('sha256', $path), $digest)) {
            throw new LocalizedException(__('The package changed. Review it again.'));
        }
        $plan = $this->prepare($path, $choices);
        $dir = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
        foreach ($plan['images'] as $image) {
            if ($dir->writeFile($image['path'], $image['bytes']) !== strlen($image['bytes'])) {
                throw new LocalizedException(__('Cannot store a package image.'));
            }
        }
        foreach ($plan['files'] as $key => $filename) {
            $this->assets->storeAttachment($plan['members'][$key], $filename);
        }
        return $this->workspace->change('save', $plan['drafts'], $author);
    }

    private function prepare(string $path, ?array $choices = null): array
    {
        $members = Archive::read($path);
        try {
            $manifest = json_decode($members['manifest.json'] ?? '', true, 56, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new LocalizedException(__('The design manifest is missing or invalid.'));
        }
        unset($members['manifest.json']);
        if (($manifest['format'] ?? null) !== self::FORMAT) {
            throw new LocalizedException(__('Choose a supported Email Studio package version.'));
        }
        $items = $manifest['designs'] ?? [];
        $this->checkCount($items);
        if ($choices !== null && (count($choices) !== count($items) || !array_is_list($choices))) {
            throw new LocalizedException(__('Review each design before importing.'));
        }
        $stores = $this->stores->getStores(false, true);
        $summary = ['digest' => hash_file('sha256', $path), 'items' => []];
        $images = $files = $drafts = $used = $cache = $targets = [];
        $decoded = 0;
        foreach ($items as $i => $item) {
            $choice = $choices[$i] ?? [];
            $code = $item['store_code'] ?? '';
            if (!is_string($code) || !is_array($item) || !is_array($choice)) {
                throw new LocalizedException(__('Check the design and store mapping.'));
            }
            $include = empty($choice['skip']);
            $item['store_id'] = (int)($choice['store_id'] ?? ($stores[$code] ?? reset($stores))->getId());
            $item['scope'] = $choice['scope'] ?? $item['scope'] ?? 'stores';
            $doc = $this->composer->normalize($item, false);
            $links = $local = $bytes = $legacyImages = 0;
            $doc = $this->mapFiles($doc, function (string $src, bool $inHtmlSource = false) use (
                &$links, &$local, &$legacyImages, &$cache, &$decoded, &$used, &$images, $members, $include
            ): string {
                if (!str_starts_with($src, '@media/')) {
                    $links++;
                    return $src;
                }
                $key = substr($src, 7);
                if ($inHtmlSource && !preg_match('~\Aimages/[a-f0-9]{64}\z~', $key)) {
                    // Older packages left HTML source image paths in the document without copying the files.
                    $legacyImages++;
                    return $src;
                }
                if (!str_starts_with($key, 'images/') || !isset($members[$key])) {
                    throw new LocalizedException(__('A package image is missing.'));
                }
                if (!isset($cache[$key])) {
                    $cache[$key] = $this->assets->imageBytes($members[$key]);
                    $decoded += strlen($cache[$key]['bytes']);
                    if ($decoded > 25165824) {
                        throw new LocalizedException(__('Reduce the total image size to 24 MB.'));
                    }
                }
                $used[$key] = true;
                if ($include) {
                    $images[$key] = $cache[$key];
                }
                $local++;
                return '@media/' . $cache[$key]['path'];
            });
            foreach ($doc['mail']['attachments'] as $rule) {
                if ($rule['type'] !== 'static') {
                    continue;
                }
                $key = 'files/' . $rule['file'];
                $bytes += strlen($members[$key] ?? '');
                if (!isset($members[$key]) || $bytes > 8388608) {
                    throw new LocalizedException(__('An attachment is missing or the message exceeds the attachment limit.'));
                }
                $this->assets->validateAttachment($members[$key], $rule['filename']);
                $used[$key] = true;
                if ($include) {
                    $files[$key] = $rule['filename'];
                }
            }
            $warnings = [];
            if ($legacyImages) {
                $warnings[] = (string) __('This package references local HTML images without including them. Check the image paths in the destination store before publishing.');
            }
            foreach (Validator::walk($doc['design']['blocks']) as $block) {
                if ($block['type'] === 'coupon') {
                    $warnings[] = (string) __('Choose a cart price rule for each coupon block in the destination store before publishing.');
                    break;
                }
            }
            $summary['items'][] = array_intersect_key($doc, array_flip(['source', 'name', 'store_id', 'scope'])) + [
                'origin' => $code, 'matched' => isset($stores[$code]), 'images' => $local, 'references' => $links,
                'files' => array_column($doc['mail']['attachments'], 'filename'), 'warnings' => $warnings,
            ];
            if (!$include) {
                continue;
            }
            $target = $choice['target'] ?? [];
            if ($target) {
                $id = (int)$target['id'];
                $row = $this->workspace->get($id)['document'];
                foreach (['source', 'scope', 'store_id', 'version', 'published', 'assigned'] as $field) {
                    if ($row[$field] !== ($doc[$field] ?? $target[$field] ?? null) || isset($targets[$id])) {
                        throw new LocalizedException(__('Select an unchanged design for the same event, store and scope.'));
                    }
                }
                $targets[$id] = true;
                $doc += array_intersect_key($row, array_flip(['id', 'version', 'published', 'assigned']));
            }
            $drafts[] = $doc;
        }
        if (!$drafts || array_diff_key($members, $used)) {
            throw new LocalizedException(__('Select at least one draft and remove unreferenced package files.'));
        }
        return compact('summary', 'images', 'files', 'drafts', 'members');
    }

    private function checkCount(mixed $items): void
    {
        if (!is_array($items) || !$items || count($items) > 60 || !array_is_list($items)) {
            throw new LocalizedException(__('Choose between one and 60 designs.'));
        }
    }
}
