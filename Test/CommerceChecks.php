<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\Composition;
use KramKit\EmailTemplates\Model\Dynamic\Manager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Magento\SalesRule\Model\Rule;
use Magento\Store\Model\StoreManagerInterface;

/** Integration.php owns the disposable database transaction. */
final class CommerceChecks
{
    public static function run(ObjectManagerInterface $om, int $storeId, callable $check): void
    {
        $resource = $om->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $check($db->getTransactionLevel() === 1, 'Expected a rollback transaction for commerce checks.');
        $store = $om->get(StoreManagerInterface::class)->getStore($storeId);
        $tag = bin2hex(random_bytes(5));
        $reference = 'TEST-' . $tag;
        $paymentMethod = 'checkmo';
        $context = ['source' => 'sales_email_order_guest_template', 'store_id' => $storeId];
        $insert = static function (string $table, array $data) use ($db, $resource): int {
            $name = $resource->getTableName($table);
            $db->insert($name, $data);
            return (int) $db->lastInsertId($name);
        };

        $orderId = $insert('sales_order', [
            'store_id' => $storeId, 'increment_id' => $reference, 'state' => 'processing', 'status' => 'processing',
            'customer_is_guest' => 1, 'customer_group_id' => 0, 'is_virtual' => 1,
            'customer_firstname' => 'Alex', 'customer_lastname' => 'Morgan', 'customer_email' => 'alex@example.com',
            'order_currency_code' => 'USD', 'base_currency_code' => 'USD', 'store_currency_code' => 'USD',
            'subtotal' => 27, 'base_subtotal' => 27, 'grand_total' => 27, 'base_grand_total' => 27,
            'send_email' => 0, 'email_sent' => 0, 'total_qty_ordered' => 1, 'total_item_count' => 1,
        ]);
        $addressId = $insert('sales_order_address', [
            'parent_id' => $orderId, 'address_type' => 'billing', 'firstname' => 'Alex', 'lastname' => 'Morgan',
            'street' => '17 Fixture Boulevard', 'city' => 'Seattle', 'region' => 'Washington', 'postcode' => '98101',
            'country_id' => 'US', 'telephone' => '2025550145', 'email' => 'alex@example.com',
        ]);
        $db->update($resource->getTableName('sales_order'), ['billing_address_id' => $addressId], ['entity_id = ?' => $orderId]);
        $insert('sales_order_payment', ['parent_id' => $orderId, 'method' => $paymentMethod]);
        $insert('sales_order_item', [
            'order_id' => $orderId, 'store_id' => $storeId, 'product_type' => 'virtual',
            'sku' => $reference, 'name' => 'Recorded item ' . $tag, 'qty_ordered' => 1,
            'price' => 27, 'base_price' => 27, 'row_total' => 27, 'base_row_total' => 27, 'is_virtual' => 1,
        ]);
        $insert('sales_order_status_history', [
            'parent_id' => $orderId, 'status' => 'pending', 'is_visible_on_front' => 1, 'comment' => 'Private note fixture',
        ]);
        $insert('sales_order_status_history', [
            'parent_id' => $orderId, 'status' => 'holded', 'is_visible_on_front' => 0, 'comment' => 'Internal note fixture',
        ]);

        $code = 'OFFER-' . $tag;
        $ruleName = 'Rule ' . $tag;
        $ruleId = $insert('salesrule', [
            'name' => $ruleName, 'is_active' => 1, 'coupon_type' => Rule::COUPON_TYPE_SPECIFIC,
            'simple_action' => 'by_percent', 'discount_amount' => 10,
        ]);
        $insert('salesrule_website', ['rule_id' => $ruleId, 'website_id' => (int) $store->getWebsiteId()]);
        $insert('salesrule_customer_group', ['rule_id' => $ruleId, 'customer_group_id' => 0]);
        $couponId = $insert('salesrule_coupon', [
            'rule_id' => $ruleId, 'code' => $code, 'is_primary' => 1, 'usage_limit' => 1,
        ]);

        $manager = $om->get(Manager::class);
        $records = $manager->run('dynamic_search', $context + ['increment' => $reference], 1);
        $check((int) ($records['records'][0]['entity_id'] ?? 0) === $orderId
            && !isset($records['records'][0]['customer_email']), 'Scoped sales search returned the wrong fixture fields.');
        $group = $manager->run('dynamic_commerce_search', $context + ['kind' => 'group'], 1);
        $check(in_array('0', array_column($group['items'], 'value'), true), 'Customer group lookup missed the guest group.');
        foreach (['product', 'category'] as $kind) {
            $none = $manager->run('dynamic_commerce_search', $context + ['kind' => $kind, 'query' => 'Missing ' . $tag], 1);
            $check($none['items'] === [] && !$none['more'], 'Catalog lookup returned unrelated references.');
        }
        $offer = $manager->run('dynamic_commerce_search', $context + ['kind' => 'rule', 'query' => $tag], 1);
        $check($offer['items'] === [['value' => (string) $ruleId, 'label' => $ruleName]], 'Rule lookup exposed extra data.');

        $doc = $context + ['name' => 'Commerce test', 'design' => ['blocks' => [
            ['type' => 'sales_section', 'section' => 'items'],
            ['type' => 'native', 'sales' => ['labels' => ['payment' => 'Payment fixture', 'total_grand_total' => 'Recorded balance']]],
            ['type' => 'sales_section', 'section' => 'payment'],
            ['type' => 'sales_section', 'section' => 'totals'],
            ['type' => 'timeline', 'text' => 'Progress fixture'],
            ['type' => 'coupon', 'rule_id' => $ruleId, 'text' => 'Offer fixture'],
        ]]];
        $composer = $om->get(Composition::class);
        $sample = $composer->preview($doc)['html'];
        $check(str_contains($sample, 'Canvas tote') && str_contains($sample, 'Recorded balance')
            && str_contains($sample, 'EXAMPLE-OFFER') && !str_contains($sample, $code), 'Synthetic commerce preview failed.');
        $actual = $composer->preview($doc, $orderId)['html'];
        $item = 'Recorded item ' . $tag;
        $check(substr_count($actual, $item) === 1 && strpos($actual, $item) < strpos($actual, $reference)
            && str_contains($actual, '17 Fixture Boulevard') && str_contains($actual, 'Payment fixture')
            && str_contains($actual, 'Recorded balance') && str_contains($actual, 'Progress fixture')
            && str_contains($actual, 'EXAMPLE-OFFER') && !str_contains($actual, $code)
            && !str_contains($actual, 'note fixture') && !str_contains($actual, 'kk-sales-slot:'),
            'Actual sales preview failed to move data, preserve native details or mask private content.');
        $workspace = $om->get(\KramKit\EmailTemplates\Model\Workspace::class);
        $designId = $workspace->change('save', [$doc + ['scope' => 'stores']], 1)['ids'][0];
        $workspace->change('assign', [$workspace->get($designId)['document']], 1);
        $assigned = $workspace->get($designId)['document'];
        $resend = $om->get(\KramKit\EmailTemplates\Model\Delivery\Reissue::class);
        $mail = $resend->render($context['source'], $storeId, $assigned['template_id'], $orderId);
        $check(str_contains($mail['html'], $code) && !str_contains($mail['html'], 'EXAMPLE-OFFER'),
            'The customer resend did not replace the masked preview code.');
        $db->update($resource->getTableName('salesrule_coupon'), ['times_used' => 1], ['coupon_id = ?' => $couponId]);
        $check(!str_contains($composer->preview($doc, $orderId)['html'], 'Offer fixture'),
            'An exhausted coupon was included in the actual-record preview.');
        $mail = $resend->render($context['source'], $storeId, $assigned['template_id'], $orderId);
        $check(!str_contains($mail['html'], $code) && !str_contains($mail['html'], 'EXAMPLE-OFFER'),
            'The customer resend included an exhausted offer.');
        $workspace->change('restore', [$assigned], 1);
        echo "Commerce reference search, movable sales sections, timeline and coupon eligibility passed.\n";
    }
}
