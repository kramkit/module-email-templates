<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\AssetStorage;
use KramKit\EmailTemplates\Model\Composition;
use KramKit\EmailTemplates\Model\Library;
use KramKit\EmailTemplates\Model\Mail\AttachmentRules;
use KramKit\EmailTemplates\Model\Migration\Importer;
use KramKit\EmailTemplates\Model\Migration\LegacyAttachments;
use KramKit\EmailTemplates\Model\Migration\MigrationMedia;
use KramKit\EmailTemplates\Model\Transfer\Archive;
use KramKit\EmailTemplates\Model\Transfer\Packages;
use KramKit\EmailTemplates\Model\Workspace;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;
use Magento\Framework\ObjectManagerInterface;

/** Run only from the rollback transaction in Integration.php. */
final class WorkflowChecks
{
    public static function run(ObjectManagerInterface $om, int $store, int $other, callable $check): int
    {
        $resource = $om->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $check($db->getTransactionLevel() === 1, 'Expected a rollback transaction.');
        $root = sys_get_temp_dir() . '/mail-' . bin2hex(random_bytes(12));
        if (!mkdir($root, 0700)) {
            throw new IntegrationFailure('Temporary storage unavailable.');
        }
        try {
            $fs = $om->create(Filesystem::class, ['directoryList' => new DirectoryList($root)]);
            $assets = new AssetStorage($fs);
            $composition = $om->create(Composition::class, ['attachments' => new AttachmentRules($assets)]);
            $workspace = $om->create(Workspace::class, ['composition' => $composition]);
            $packages = $om->create(Packages::class, compact('workspace', 'assets') + [
                'composer' => $composition, 'filesystem' => $fs,
            ]);
            $image = imagecreatetruecolor(4, 3);
            ob_start();
            imagepng($image);
            $bytes = ob_get_clean();
            $fs->getDirectoryWrite(DirectoryList::MEDIA)->writeFile('wysiwyg/fixture.png', $bytes);
            $file = $assets->storeAttachment("Atelier\n", 'guide.txt');
            $doc = [
                'source' => 'sales_email_order_guest_template', 'name' => 'Atelier', 'store_id' => $store,
                'design' => ['campaign' => 'welcome_2026', 'blocks' => [
                    ['type' => 'image', 'src' => '@media/wysiwyg/fixture.png', 'text' => 'Atelier'],
                    ['type' => 'image', 'src' => '@logo'],
                    ['type' => 'heading', 'text' => 'Hello [[order_data.customer_name]]'],
                    ['type' => 'button', 'text' => 'Learn more', 'url' => 'https://example.com/help?article=2#order'],
                    ['type' => 'native', 'sales' => ['hidden' => ['payment'], 'labels' => ['billing' => 'Bill to test']]],
                ]],
                'mail' => ['attachments' => [['type' => 'static', 'enabled' => false, 'skus' => ['BAG-11']] + $file]],
            ];
            $sample = $composition->preview($doc, 0, true, 'long');
            $check(str_contains($sample['html'], 'data-kk-edit="text"') && str_contains($sample['html'], 'data-kk-row="2"')
                && str_contains($sample['html'], 'Alexandra Victoria') && str_contains($sample['html'], 'Bill to test'),
                'Interactive preview or long data failed.');
            $minimal = $composition->preview($doc, 0, false, 'minimal');
            $check(!str_contains($minimal['html'], 'Shipping Info') && !str_contains($minimal['html'], 'Shipping Method'),
                'Virtual sample still contains shipping headings.');
            $plain = $composition->compile($doc);
            $check(!preg_match('/data-kk-(?:edit|row)=/', $plain['html']) && str_contains($plain['html'], 'utm_campaign=welcome_2026#order'),
                'Campaign or production markup failed.');
            $path = $root . '/set.zip';
            $ids = $workspace->change('save', [$doc, $doc], 0)['ids'];
            $batch = array_map(fn(int $id) => $workspace->get($id)['document'], $ids);
            $quick = $doc;
            $quick['design']['subject'] = 'Café Aurora';
            $quick['design']['preheader'] = 'A 20% launch offer';
            $quick['design']['blocks'] = [
                ['type' => 'columns', 'columns' => [
                    ['width' => 50, 'blocks' => [['type' => 'text', 'text' => 'Mountain lake']]],
                    ['width' => 50, 'blocks' => [['type' => 'text', 'text' => 'River bank']]],
                ]],
                ['type' => 'native', 'copy' => [array_key_first($sample['phrases']) => 'Custom receipt greeting'],
                    'sales' => ['labels' => ['billing' => 'Office address']]],
            ];
            $quickId = $workspace->change('save', [$quick], 1)['ids'][0];
            foreach (['CAFÉ AURORA', '20% launch', 'MOUNTAIN LAKE', 'receipt greeting', 'Office address'] as $needle) {
                $check(in_array($quickId, $workspace->searchText($needle), true), 'Saved text search missed a field.');
            }
            $check(!in_array($quickId, $workspace->searchText('BAG-11'), true),
                'Search included private file settings.');
            $workspace->change('delete', [$workspace->get($quickId)['document']], 1);
            $check(!in_array($quickId, $workspace->searchText('Mountain lake'), true), 'Search included trash.');
            $page = $workspace->thumbnails($ids);
            $check(count($page) === 2 && $page[$ids[0]]['version'] === 1 &&
                $page[$ids[0]]['thumb']['blocks'][0] === 'image' && !str_contains(json_encode($page), 'Atelier'),
                'Preview thumbnails included copy or lost their summary.');
            $check(!isset($workspace->listing()[0]['thumb']), 'The full library should not load every thumbnail.');
            foreach ([[], array_fill(0, 21, 1), ['not-an-id']] as $invalid) {
                try {
                    $workspace->thumbnails($invalid);
                    throw new IntegrationFailure('Invalid cover selection was accepted.');
                } catch (LocalizedException) {
                    // Requests are limited to one valid page.
                }
            }
            $zip = $packages->export(['items' => $batch]);
            file_put_contents($path, base64_decode($zip['archive'], true));
            $members = Archive::read($path);
            $check(count($members) === 3, 'Package media did not deduplicate.');
            $fs->getDirectoryWrite(DirectoryList::VAR_DIR)->delete('kramkit/mail/' . $file['file'] . '.attachment');
            $plan = $packages->inspect($path);
            $check(count($plan['items']) === 2 && $plan['items'][0]['files'] === ['guide.txt']
                && $plan['items'][0]['images'] === 1 && $plan['items'][0]['references'] === 1,
                'Package review failed.');
            $check(!is_dir($root . '/pub/media/kramkit'), 'Review wrote media.');
            $choices = [['store_id' => $other], ['target' => $batch[1]]];
            $new = $packages->import($path, $plan['digest'], $choices, 0)['ids'];
            $copy = $workspace->get($new[0])['document'];
            $check($new[0] !== $ids[0] && $copy['store_id'] === $other && !$copy['published']
                && $new[1] === $ids[1] && $workspace->get($new[1])['document']['version'] === 2,
                'Package mapping or revision failed.');
            $check($assets->attachment($file['file'], 'guide.txt') === "Atelier\n"
                && $copy['mail']['attachments'][0]['enabled'] === false
                && is_file($root . '/pub/media/' . substr($copy['design']['blocks'][0]['src'], 7)),
                'Imported assets or delivery settings failed.');
            $workspace->change('attachments', [$copy, $batch[0]], 0, [['type' => 'static'] + $file]);
            foreach ([$copy['id'], $ids[0]] as $id) {
                $check($workspace->get($id)['document']['mail']['attachments'][0]['enabled'], 'Batch attachment update failed.');
            }
            $members['files/' . hash('sha256', 'extra')] = 'extra';
            $bad = $root . '/extra.zip';
            file_put_contents($bad, base64_decode(Archive::encode($members), true));
            foreach ([
                fn() => $packages->inspect($bad),
                fn() => $packages->import($path, 'changed', $choices, 0),
                fn() => $packages->import($path, $plan['digest'], $choices, 0),
            ] as $reject) {
                try {
                    $reject();
                    throw new IntegrationFailure('Accepted a modified or stale import.');
                } catch (LocalizedException) {
                    // Expected before a file or database write.
                }
            }
            echo "Canvas, campaign, ZIP media and attachments, mapping, updates and rejection checks passed.\n";
            $table = $resource->getTableName('email_template');
            $legacy = [
                'template_code' => 'Sample ' . bin2hex(random_bytes(6)), 'template_type' => 2,
                'template_subject' => 'Order {{var order.getIncrementId()}}',
                'orig_template_code' => $doc['source'],
                'template_text' => '<h1>Atelier</h1><p>Hello {{var order.getCustomerName()}}</p>'
                    . '<a href="https://example.com/help">Help</a><img src="https://example.com/a.png" alt="Store">'
                    . '{{layout handle="mt_email_order_items" order_id=$order_id}}{{var missing_legacy_value}}',
            ];
            $db->insert($table, $legacy);
            $legacyId = (int)$db->lastInsertId($table);
            $migrate = $om->get(Importer::class);
            $count = count($workspace->listing());
            $check(in_array($legacyId, array_column($migrate->scan($store), 'id'), true), 'Scan missed a candidate.');
            $draft = $migrate->preview($legacyId, $store);
            $check($draft['warnings'] && $draft['document']['source'] === $doc['source']
                && str_contains($composition->preview($draft['document'])['html'], 'Atelier')
                && $migrate->plan($legacyId, $store)['status'] === 'create'
                && count($workspace->listing()) === $count, 'Read-only migration failed.');
            $result = $migrate->import($legacyId, $store, '', 0);
            $check($result['status'] === 'created' && $migrate->import($legacyId, $store, '', 0)['status'] === 'skipped'
                && $migrate->import($legacyId, $store, '', 0, true)['status'] === 'unchanged', 'Duplicate migration.');
            $db->update($table, ['template_subject' => 'Revised order'], ['template_id = ?' => $legacyId]);
            $check($migrate->import($legacyId, $store, '', 0, true)['status'] === 'refreshed', 'Refresh failed.');
            $imported = $workspace->get($result['id'])['document'];
            $check($imported['version'] === 2 && !$imported['published'] && !$imported['assigned'], 'Migration published a draft.');
            $workspace->change('save', [$imported], 0);
            $check($migrate->import($legacyId, $store, '', 0, true)['status'] === 'protected'
                && count($workspace->listing()) === $count + 1, 'Refresh overwrote an edited draft.');
            echo "Legacy scan, preview, conversion, repeat import, refresh and edit protection passed.\n";
            foreach (['newsletter_subscription_success_email_template', 'sales_email_order_guest_template'] as $event) {
                $native = $om->get(Library::class)->load($event, $store);
                $sourceBody = $event === 'sales_email_order_guest_template'
                    ? '{{template config_path="design/email/header_template"}}' . $native['body']
                        . '{{template config_path="design/email/footer_template"}}' : $native['body'];
                $db->insert($table, [
                    'template_code' => 'Local sample ' . bin2hex(random_bytes(6)), 'template_type' => 2,
                    'template_subject' => $native['subject'], 'orig_template_code' => $event,
                    'template_text' => $sourceBody, 'template_styles' => $native['styles'],
                ]);
                $nativeId = (int)$db->lastInsertId($table);
                $verification = $migrate->verify($nativeId, $store, $event);
                $created = $migrate->import($nativeId, $store, $event, 0);
                $copy = $workspace->get($created['id'])['document'];
                $rendered = $composition->preview($copy);
                $check($created['status'] === 'created' && $copy['source'] === $event && !$copy['assigned']
                    && array_column($copy['design']['blocks'], 'type') === ['native']
                    && $copy['design']['subject'] === '' && !$copy['published'] && $rendered['subject'] !== '' && !str_contains($rendered['html'], 'Error filtering template')
                    && $migrate->import($nativeId, $store, $event, 0)['status'] === 'skipped'
                    && $db->fetchOne($db->select()->from($table, 'template_text')->where('template_id = ?', $nativeId))
                        === $sourceBody, 'Store theme migration failed.');
                echo 'Store theme migration for ' . $event . ' passed with status ' . $verification['status'] . ".\n";
            }
            $external = $root . '/source.zip';
            $zipFile = new \ZipArchive();
            $check($zipFile->open($external, \ZipArchive::CREATE) === true, 'Creating a fixture archive failed.');
            $zipFile->addFromString('templates.json', json_encode([[
                'template_id' => 41, 'template_code' => 'Archive sample', 'orig_template_code' => $doc['source'],
                'template_subject' => 'Receipt', 'template_text' => '<p>First line</p>',
            ]], JSON_THROW_ON_ERROR));
            $zipFile->close();
            $source = $migrate->archiveScan($external, $store);
            $args = [$external, $source['digest'], $source['items'][0]['key'], $store, $doc['source']];
            $before = count($workspace->listing());
            $comparison = $migrate->archivePreview(...$args);
            $check(count($workspace->listing()) === $before && str_contains($comparison['before']['html'], 'First line')
                && str_contains($comparison['after']['html'], 'First line'), 'Archive comparison was incomplete.');
            $args[] = 1;
            $created = $migrate->archiveImport(...$args);
            $check($created['status'] === 'created' && $migrate->archiveImport(...$args)['status'] === 'skipped',
                'Archive repeated import failed.');
            $workspace->change('save', [$workspace->get($created['id'])['document']], 1);
            $args[] = true;
            $check($migrate->archiveImport(...$args)['status'] === 'protected', 'Archive refresh overwrote an edit.');
            $migrateFiles = $om->create(Importer::class, [
                'workspace' => $workspace, 'composition' => $composition,
                'attachments' => new LegacyAttachments($resource, $fs, $assets),
                'media' => new MigrationMedia($fs, $assets),
            ]);
            $bundle = $root . '/bundle.zip';
            $sourceName = 'Workshop receipt';
            $archive = new \ZipArchive();
            $check($archive->open($bundle, \ZipArchive::CREATE) === true, 'Could not create migration bundle.');
            $archive->addFromString('templates.json', json_encode(['templates' => [[
                'template_id' => 213, 'template_code' => $sourceName, 'orig_template_code' => $doc['source'],
                'template_subject' => 'Store receipt', 'template_text' =>
                    '<p>{{var workshop_note}}</p><img src="graphics/Mark%20one.png" alt="Workshop">'
                    . '{{layout handle="sales_email_order_items" order_id=$order_id area="frontend"}}',
            ]]], JSON_THROW_ON_ERROR));
            $archive->addFromString('variables.json', json_encode([['template_code' => $sourceName,
                'code' => 'workshop_note', 'value' => 'Merci pour votre commande']], JSON_THROW_ON_ERROR));
            $archive->addFromString('attachments.json', json_encode([['template_code' => $sourceName,
                'file_path' => 'files/workshop.txt', 'recipient_filename' => 'Instructions.txt']], JSON_THROW_ON_ERROR));
            $archive->addFromString('graphics/Mark one.png', $bytes);
            $archive->addFromString('files/workshop.txt', 'Fictional delivery instructions.');
            $archive->close();
            $origin = 'workshop-fixture';
            $records = $migrateFiles->archiveScan($bundle, $store, $origin);
            $params = [$bundle, $records['digest'], $records['items'][0]['key'], $store, $doc['source']];
            $check(!$records['warnings'] && count($records['items']) === 1, 'Expected one recognized template.');
            $preview = $migrateFiles->archiveVerify(...[...$params, $origin]);
            $check($preview['status'] === 'review-required' && $preview['images'] === 1 && $preview['attachments'] === 1
                && $preview['warnings'] === [(string)__('Template-specific legacy variable values were imported as editable text.')],
                'Bundle verification failed. ' . implode(' ', $preview['warnings']));
            $request = [...$params, 1, false, $origin];
            $new = $migrateFiles->archiveImport(...$request);
            $copy = $workspace->get($new['id'])['document'];
            $picture = array_column($copy['design']['blocks'], 'src', 'type')['image'] ?? '';
            $fileRule = $copy['mail']['attachments'][0] ?? [];
            $check($new['status'] === 'created' && !$copy['published'] && !$copy['assigned']
                && str_starts_with($picture, '@media/kramkit/email/')
                && $fs->getDirectoryRead(DirectoryList::MEDIA)->isFile(substr($picture, 7))
                && $fileRule['filename'] === 'Instructions.txt'
                && $assets->attachment($fileRule['file'], $fileRule['filename']) === 'Fictional delivery instructions.'
                && str_contains($composition->preview($copy)['html'], 'Merci pour votre commande')
                && $migrateFiles->archiveImport(...$request)['status'] === 'skipped',
                'The migration bundle did not retain the expected image, file, text or identity.');
            $request[6] = true;
            $check($migrateFiles->archiveImport(...$request)['status'] === 'unchanged', 'Unexpected migration revision.');
            echo "ZIP verification, mapped image, variable, private file and repeat import passed.\n";
            echo "Legacy ZIP review, apply, repeat and edited draft protection passed.\n";
            $qr = $assets->qr('https://example.com/visit');
            $check(is_file($root . '/pub/media/' . substr($qr['src'], 7)), 'QR generation failed.');
            $doc['design']['blocks'] = [
                ['type' => 'columns', 'columns' => [
                    ['width' => 50, 'blocks' => [['type' => 'image', 'src' => $qr['src'], 'dark_src' => '@media/wysiwyg/fixture.png',
                        'text' => 'Scan', 'asset_id' => 1, 'asset_version' => 1]]],
                    ['width' => 50, 'blocks' => [['type' => 'text', 'rich' => [
                        'text' => '<p>Detail <img src="@media/wysiwyg/fixture.png" alt="Check"/></p>',
                    ]]]],
                ]],
                ['type' => 'native'],
            ];
            $package = $packages->export(['document' => $doc]);
            file_put_contents($path, base64_decode($package['archive'], true));
            $inspection = $packages->inspect($path);
            $check($inspection['items'][0]['images'] === 3, 'Nested or inline media missing.');
            $saved = $packages->import($path, $inspection['digest'], [['store_id' => $other]], 1);
            $import = $workspace->get($saved['ids'][0])['document'];
            $left = $import['design']['blocks'][0]['columns'][0]['blocks'][0];
            $check(!isset($left['asset_id']) && str_starts_with($left['dark_src'], '@media/kramkit/email/'),
                'A package leaked a resource ID or lost an alternate logo.');
            echo "Local QR, dark mode and rich image package round-trip passed.\n";
            $catalog = $om->create(\KramKit\EmailTemplates\Model\Studio\Resources::class,
                ['workspace' => $workspace, 'composer' => $composition]);
            $context = ['source' => $doc['source'], 'store_id' => $store, 'category' => 'Manuals'];
            $libraryFile = $context + ['kind' => 'attachment', 'name' => 'Manual', 'data' => $file];
            $libraryImage = $context + ['kind' => 'image', 'name' => 'Cover', 'data' => ['src' => $qr['src']]];
            $libraryBlock = $context + ['kind' => 'block', 'name' => 'Intro', 'data' => ['type' => 'text', 'text' => 'Old']];
            $fileId = $catalog->run('library_save', $libraryFile, 2)['entry']['id'];
            $imageId = $catalog->run('library_save', $libraryImage, 2)['entry']['id'];
            $blockId = $catalog->run('library_save', $libraryBlock, 2)['entry']['id'];
            $doc['design']['blocks'][0]['columns'][0]['blocks'][0]['asset_id'] = $imageId;
            $doc['design']['blocks'][] = ['type' => 'text', 'text' => 'Old', 'shared_id' => $blockId, 'shared_version' => 1];
            $doc['mail']['attachments'][0] += ['asset_id' => $fileId, 'asset_version' => 1];
            $linked = $workspace->change('save', [$doc, $doc], 1)['ids'];
            $libraryFile['data'] = $assets->storeAttachment("Updated guide\n", 'notes.txt');
            $libraryImage['data'] = ['src' => '@logo'];
            $libraryBlock['data']['text'] = 'New';
            foreach ([$fileId => $libraryFile, $imageId => $libraryImage, $blockId => $libraryBlock] as $entryId => $item) {
                $usage = array_column($catalog->run('library_list', [], 1), null, 'id')[$entryId]['links'];
                $change = $catalog->run('library_save', $item + ['id' => $entryId, 'version' => 1, 'links' => $usage], 2);
                $check($change['changed'] === $linked, 'Unexpected revision targets.');
            }
            foreach ($linked as $linkedId) {
                $target = $workspace->get($linkedId)['document'];
                $check($target['design']['blocks'][2]['text'] === 'New'
                    && $target['design']['blocks'][0]['columns'][0]['blocks'][0]['src'] === '@logo'
                    && $target['mail']['attachments'][0]['filename'] === 'notes.txt'
                    && $target['mail']['attachments'][0]['skus'] === ['BAG-11']
                    && !$target['mail']['attachments'][0]['enabled'] && $target['version'] === 4,
                    'Linked block, image or attachment propagation failed.');
            }
            echo "Shared blocks, linked images and files propagated to two drafts with rules intact.\n";
            return $legacyId;
        } finally {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,
                \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $entry) {
                $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
            $check(!file_exists($root), 'Temporary storage cleanup failed.');
        }
    }
}
