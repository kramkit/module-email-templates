<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\Composition;
use KramKit\EmailTemplates\Model\Compiler;
use KramKit\EmailTemplates\Model\Library;
use KramKit\EmailTemplates\Model\Workspace;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Store\Model\StoreManagerInterface;
use RuntimeException;
use Throwable;
use Symfony\Component\Mime\Part\Multipart\AlternativePart;

final class IntegrationFailure extends RuntimeException
{
}

if (
    PHP_SAPI !== 'cli' || !in_array('--local', $argv, true)
    || !is_file(getcwd() . '/app/bootstrap.php')
) {
    fwrite(STDERR, "Run from the local Magento root with --local.\n");
    exit(2);
}
require getcwd() . '/app/bootstrap.php';
$bootstrap = Bootstrap::create(BP, $_SERVER);
$om = $bootstrap->getObjectManager();
$app = $om->get(\Magento\Framework\App\State::class);
if ($app->getMode() !== \Magento\Framework\App\State::MODE_DEVELOPER) {
    fwrite(STDERR, "Use a disposable developer installation.\n");
    exit(2);
}
$app->setAreaCode('adminhtml');
$om->configure($om->get(\Magento\Framework\ObjectManager\ConfigLoaderInterface::class)->load('adminhtml'));
$db = $om->get(ResourceConnection::class)->getConnection();
$resource = $om->get(ResourceConnection::class);
$workspace = $om->get(Workspace::class);
$composition = $om->get(Composition::class);
$library = $om->get(Library::class);
$stores = array_values($om->get(StoreManagerInterface::class)->getStores());
$check = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new IntegrationFailure($message);
    }
};
$input = static fn(string $source, int $store): array => [
    'name' => 'Integration test', 'source' => $source, 'store_id' => $store, 'scope' => 'stores',
    'design' => ['subject' => '', 'preheader' => '', 'theme' => Compiler::defaultTheme(),
        'blocks' => in_array($source, ['design_email_header_template','design_email_footer_template'], true)
            ? [['type' => 'text', 'text' => 'Shared layout']] : [['type' => 'native']]],
    'mail' => ['plain' => true, 'pdf' => false, 'file' => '', 'filename' => ''],
];
$selection = static fn(array $document): array => [
    'id' => $document['id'], 'version' => $document['version'],
    'published' => $document['published'], 'assigned' => $document['assigned'],
];
$connectionStarted = false;
try {
    $check(count($stores) >= 2, 'Two store views are required.');
    $events = $library->all();
    $check(count($events) >= 34, 'Expected storefront events are unavailable.');
    $db->beginTransaction();
    $connectionStarted = true;
    require_once __DIR__ . '/WorkflowChecks.php';
    $legacyId = WorkflowChecks::run($om, (int)$stores[0]->getId(), (int)$stores[1]->getId(), $check);
    require_once __DIR__ . '/StudioChecks.php';
    StudioChecks::run($om, (int)$stores[0]->getId(), (int)$stores[1]->getId(), $check);
    require_once __DIR__ . '/ReleaseChecks.php';
    ReleaseChecks::run($om, (int)$stores[0]->getId(), $check);
    require_once __DIR__ . '/CommerceChecks.php';
    CommerceChecks::run($om, (int)$stores[0]->getId(), $check);
    require_once __DIR__ . '/ExperimentChecks.php';
    ExperimentChecks::run($om, (int)$stores[0]->getId(), $check);
    $count = 0;
    foreach (array_slice($stores, 0, 2) as $store) {
        foreach ($events as $source => $event) {
            set_error_handler(static function (int $severity): never {
                throw new IntegrationFailure('Magento emitted a warning while rendering a preview.');
            });
            try {
                $preview = $composition->preview($input($source, (int) $store->getId()));
            } finally {
                restore_error_handler();
            }
            $check(trim($preview['html']) !== '' && trim($preview['subject']) !== '', 'Empty preview: ' . $source);
            $check(!preg_match('/\{\{(?:var|trans|layout|block|depend|if|template)\b/', $preview['html'] . $preview['subject']), 'Unresolved directive: ' . $source);
            $check(!str_contains($preview['html'], 'Error filtering template'), 'Template filter failure: ' . $source);
            $check(
                !str_contains($preview['html'], '/key/') && !str_contains($preview['html'], 'preview-only'),
                'Unexpected private link in sample.'
            );
            $count++;
        }
    }
    echo "Event previews passed: $count\n";
    $store = (int) $stores[0]->getId();
    $source = 'newsletter_subscription_success_email_template';
    $path = $events[$source]['path'];
    $config = $resource->getTableName('core_config_data');
    $query = $db->select()->from($config, ['value'])->where('scope = ?', 'stores')
        ->where('scope_id = ?', $store)->where('path = ?', $path);
    $prior = $db->fetchRow($query);
    $check($prior === false, 'Choose a store that inherits the newsletter template.');
    $doc = $input($source, $store);
    $phrases = $composition->preview($doc)['phrases'];
    $check(count($phrases) >= 1, 'Expected editable newsletter wording.');
    $doc['design']['blocks'][0]['copy'] = [array_key_first($phrases) => 'Welcome to the circle!'];
    $check(str_contains($composition->preview($doc)['html'], 'Welcome to the circle!'), 'Wording replacement failed.');
    $first = $workspace->change('save', [$doc], 0)['ids'][0];
    $second = $workspace->change('save', [$doc], 0)['ids'][0];
    $a = $workspace->get($first)['document'];
    $b = $workspace->get($second)['document'];
    $theme = Compiler::defaultTheme();
    $theme['accent'] = '#456789';
    $workspace->change('theme', [$selection($a), $selection($b)], 0, $theme);
    foreach ([$first, $second] as $id) {
        $history = $workspace->get($id);
        $check($history['document']['version'] === 2 && count($history['history']) === 2, 'Revision history failed.');
        $check($history['document']['design']['theme']['accent'] === '#456789', 'Theme replication failed.');
        $check($workspace->get($id, 1)['document']['design']['theme']['accent'] !== '#456789', 'Revision restore lookup failed.');
    }
    $workspace->change('assign', [$selection($workspace->get($first)['document'])], 0);
    $published = $workspace->get($first)['document'];
    $templateId = $published['template_id'];
    $check($templateId > 0 && $published['assigned'] && $published['published'] === 2, 'Publication failed.');
    $check((string) $db->fetchOne($query) === (string) $templateId, 'Assignment did not use the public template ID.');
    $builder = $om->create(TransportBuilder::class);
    $transport = $builder->setTemplateIdentifier($templateId)
        ->setTemplateOptions(['area' => 'frontend', 'store' => $store])
        ->setTemplateVars(['subscriber_data' => ['confirmation_link' => 'https://example.com/confirm']])
        ->setFromByScope('general', $store)->addTo('preview@example.com')->getTransport();
    $message = $transport->getMessage();
    $check(
        \KramKit\EmailTemplates\Model\Mail\Message::fromMagento($message)?->body() instanceof AlternativePart,
        'Published email did not produce multipart alternative.'
    );
    $check(
        str_contains(\KramKit\EmailTemplates\Model\Mail\Message::fromMagento($message)->body()->getParts()[1]->getBody(), 'Welcome to the circle!'),
        'Published content does not match the preview.'
    );
    $workspace->change('restore', [$selection($published)], 0);
    $check($db->fetchRow($query) === false, 'Restore did not restore inherited configuration.');
    echo "Versions, theme replication, publication, MIME and inheritance passed.\n";
    foreach ($argv as $arg) {
        if (preg_match('/^--order=([1-9][0-9]*)$/D', $arg, $match)) {
            $order = $om->get(\Magento\Sales\Api\OrderRepositoryInterface::class)->get((int) $match[1]);
            $orderSource = 'sales_email_order_' . ($order->getCustomerIsGuest() ? 'guest_' : '') . 'template';
            $result = $composition->preview($input($orderSource, (int) $order->getStoreId()), (int) $match[1]);
            $check(trim($result['html']) !== '' && trim($result['subject']) !== '', 'Order preview failed.');
            $check(str_contains($result['html'], (string)$order->getIncrementId()), 'Order identity was not rendered.');
            $orderDoc = $input($orderSource, (int)$order->getStoreId());
            $orderDoc['mail']['show_sku'] = false;
            $result = $composition->preview($orderDoc, (int)$match[1]);
            $check(!str_contains($result['html'], 'class="sku"'), 'The SKU setting was ignored.');
            $orderDoc['design']['blocks'][0]['sales'] = [
                'layout' => 'stacked', 'hidden' => ['payment'], 'labels' => ['item_name' => 'Product reference',
                    'billing' => 'Billing test', 'item_unit_price' => 'Custom unit', 'total_grand_total' => 'Order balance'],
                'items' => ['thumbnail' => true, 'unit_price' => true],
            ];
            $html = $composition->preview($orderDoc, (int)$match[1])['html'];
            foreach (['Product reference', 'Billing test', 'Custom unit', 'Order balance'] as $label) {
                $check(str_contains($html, $label), 'Missing sales detail ' . $label);
            }
            $check(!str_contains($html, 'kramkit-sales:') && !str_contains($html, 'class="sku"'), 'Sales formatting failed.');
            echo "Selected order preview, SKU, sections, labels, unit price and totals passed.\n";
            $salesId = $workspace->change('save', [$orderDoc], 1)['ids'][0];
            $workspace->change('assign', [$selection($workspace->get($salesId)['document'])], 1);
            $active = $workspace->get($salesId)['document'];
            $fresh = $om->get(\KramKit\EmailTemplates\Model\Delivery\Reissue::class)->render(
                $orderSource, (int)$order->getStoreId(), $active['template_id'], (int)$match[1]
            );
            $check(str_contains($fresh['html'], (string)$order->getIncrementId()), 'Sales regeneration failed.');
            $workspace->change('restore', [$selection($active)], 1);
            try {
                $om->get(\KramKit\EmailTemplates\Model\Delivery\Reissue::class)->render(
                    $orderSource, (int)$order->getStoreId(), $active['template_id'], (int)$match[1]
                );
                throw new IntegrationFailure('Reissued an unassigned design.');
            } catch (\Magento\Framework\Exception\LocalizedException) {
                echo "Regeneration of the current sales design passed. Unassigned content rejected.\n";
            }
            $line = current($order->getAllVisibleItems());
            if (!$line) {
                throw new IntegrationFailure('The test order needs a visible line.');
            }
            foreach (['invoice', 'shipment', 'creditmemo'] as $kind) {
                $documentTable = $resource->getTableName('sales_' . $kind);
                $lineTable = $resource->getTableName('sales_' . $kind . '_item');
                $reference = 'DEMO' . bin2hex(random_bytes(5));
                $data = ['order_id' => $order->getEntityId(), 'increment_id' => $reference,
                    'store_id' => (int)$order->getStoreId(), 'send_email' => 0, 'email_sent' => 0];
                if ($kind !== 'shipment') {
                    $data += ['grand_total' => '24.00', 'subtotal' => '24.00',
                        'base_currency_code' => $order->getBaseCurrencyCode(), 'order_currency_code' => $order->getOrderCurrencyCode()];
                }
                $db->insert($documentTable, $data);
                $entity = (int)$db->fetchOne('SELECT LAST_INSERT_ID()');
                $db->insert($lineTable, ['parent_id' => $entity, 'order_item_id' => $line->getItemId(),
                    'product_id' => $line->getProductId(), 'sku' => $line->getSku(), 'name' => 'Studio item',
                    'qty' => 1, 'price' => '24.00', 'row_total' => '24.00']);
                $event = str_replace('_order_', '_' . $kind . '_', $orderSource);
                $docFixture = $input($event, (int)$order->getStoreId());
                $found = $om->get(\KramKit\EmailTemplates\Model\Dynamic\RecordSearch::class)
                    ->search($event, (int)$order->getStoreId(), ['increment' => $reference]);
                $check((int)($found['records'][0]['entity_id'] ?? 0) === $entity, 'Document finder failed for ' . $kind);
                $proof = $composition->preview($docFixture, $entity);
                $check(str_contains($proof['html'] . $proof['subject'], $reference), 'Document preview failed for ' . $kind);
                $insertedDocuments[$documentTable] = $entity;
            }
            echo "Rollback-only invoice, shipment and credit memo selection and preview passed.\n";
        }
    }
} catch (Throwable $e) {
    // Avoid printing rendered mail, customer data, or exception messages from Magento internals.
    if (in_array('--trace', $argv, true)) {
        for ($caught = $e; $caught; $caught = $caught->getPrevious()) {
            fwrite(STDERR, get_class($caught) . ' at ' . basename($caught->getFile()) . ':' . $caught->getLine() . PHP_EOL);
            foreach (array_slice($caught->getTrace(), 0, 8) as $frame) {
                fwrite(STDERR, basename($frame['file'] ?? '') . ':' . ($frame['line'] ?? '') . ' ' . $frame['function'] . PHP_EOL);
            }
        }
    }
    fwrite(STDERR, 'Integration failed: ' . ($e instanceof IntegrationFailure ? $e->getMessage() : get_class($e)) . "\n");
    $failed = true;
} finally {
    if ($connectionStarted) {
        $db->rollBack();
        $om->get(\Magento\Framework\App\Cache\TypeListInterface::class)->cleanType('config');
        $om->get(\Magento\Framework\App\Config\ReinitableConfigInterface::class)->reinit();
        foreach ($insertedDocuments ?? [] as $table => $value) {
            $check(!$db->fetchOne($db->select()->from($table, 'entity_id')->where('entity_id = ?', $value)),
                'Sales fixture rollback failed.');
        }
        if (isset($legacyId)) {
            foreach (['email_template' => 'template_id', 'kramkit_email_migration' => 'legacy_template_id'] as $name => $column) {
                $check(!$db->fetchOne($db->select()->from($resource->getTableName($name), $column)
                    ->where($column . ' = ?', $legacyId)), 'Migration rollback failed.');
            }
        }
        if (isset($first) && $db->fetchOne($db->select()->from($resource->getTableName('kramkit_email_design'), 'design_id')->where('design_id = ?', $first))) {
            fwrite(STDERR, "Integration rollback verification failed.\n");
            $failed = true;
        }
    }
}

// Exercise rejected changes in independent outer transactions. A nested rollback
// invalidates the enclosing Magento transaction, so each failure ends its case.
if (empty($failed)) {
    foreach (['stale draft', 'foreign assignment', 'foreign edit', 'duplicate scope', 'missing event block', 'self approval', 'unapproved publish'] as $case) {
        $db->beginTransaction();
        try {
            $draft = $input($source, $store);
            if ($case === 'missing event block') {
                $draft['design']['blocks'] = [['type' => 'text', 'text' => 'A standalone message']];
            }
            $id = $workspace->change('save', [$draft], 17)['ids'][0];
            $latest = $workspace->get($id)['document'];
            $operation = 'assign';
            $batch = [$selection($latest)];
            if (in_array($case, ['self approval', 'unapproved publish'], true)) {
                $workspace->change('review', $batch, 1);
                $operation = $case === 'self approval' ? 'approve' : 'publish';
            } elseif ($case === 'stale draft') {
                $workspace->change('save', [$latest], 0);
                $operation = 'save';
                $batch = [$latest];
            } elseif ($case === 'duplicate scope') {
                $other = $workspace->change('save', [$draft], 0)['ids'][0];
                $batch[] = $selection($workspace->get($other)['document']);
            } elseif (in_array($case, ['foreign assignment', 'foreign edit'], true)) {
                $workspace->change('assign', $batch, 0);
                $current = $workspace->get($id)['document'];
                $batch = [$selection($current)];
                if ($case === 'foreign assignment') {
                    $db->update($config, ['value' => $source], [
                        'scope = ?' => 'stores', 'scope_id = ?' => $store, 'path = ?' => $path,
                    ]);
                    $operation = 'restore';
                } else {
                    $db->update(
                        $resource->getTableName('email_template'),
                        ['template_subject' => 'External edit'],
                        ['template_id = ?' => $current['template_id']]
                    );
                    $operation = 'publish';
                }
            }
            try {
                $workspace->change($operation, $batch, 17);
                throw new IntegrationFailure('Guard did not reject ' . $case);
            } catch (\Magento\Framework\Exception\LocalizedException $expected) {
                echo "Rejected $case.\n";
            }
        } catch (Throwable $e) {
            fwrite(STDERR, 'Guard failed: ' . $case . ' (' . get_class($e) . ")\n");
            $failed = true;
        } finally {
            $db->rollBack();
            $om->get(\Magento\Framework\App\Cache\TypeListInterface::class)->cleanType('config');
            $om->get(\Magento\Framework\App\Config\ReinitableConfigInterface::class)->reinit();
        }
        if (
            $db->fetchRow($query) !== $prior || $db->fetchOne(
                $db->select()->from($resource->getTableName('kramkit_email_design'), 'design_id')->where('design_id = ?', $id)
            )
        ) {
            fwrite(STDERR, "Guard cleanup verification failed.\n");
            $failed = true;
            break;
        }
    }
}
exit(!empty($failed) ? 1 : 0);
