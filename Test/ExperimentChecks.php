<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\Delivery\Experiments;
use KramKit\EmailTemplates\Model\Delivery\Policy;
use KramKit\EmailTemplates\Model\Delivery\Repository;
use KramKit\EmailTemplates\Model\Delivery\Variant;
use KramKit\EmailTemplates\Model\Workspace;
use Magento\Framework\App\Area;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Mail\Address;
use Magento\Framework\Mail\EmailMessageInterfaceFactory;
use Magento\Framework\Mail\MimeMessageInterfaceFactory;
use Magento\Framework\Mail\MimePartInterfaceFactory;
use Magento\Framework\ObjectManagerInterface;
use Magento\Sales\Model\Order;

/** Run only from the rollback transaction in Integration.php. Sends no email. */
final class ExperimentChecks
{
    public static function run(ObjectManagerInterface $om, int $store, callable $check): void
    {
        $resource = $om->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $check($db->getTransactionLevel() === 1, 'Expected a rollback transaction.');
        $policy = $om->get(Policy::class);
        $writer = $om->get(WriterInterface::class);
        $refresh = static function () use ($om): void {
            $om->get(TypeListInterface::class)->cleanType('config');
            $om->get(ReinitableConfigInterface::class)->reinit();
        };
        foreach (['enabled', 'experiments', 'clicks', 'purchases', 'revenue'] as $setting) {
            $writer->save('kramkit_email_templates/delivery/' . $setting, '1', 'stores', $store);
        }
        $refresh();
        $check($policy->enabled($store) && $policy->flag('experiments', $store), 'Experiment opt-in did not load.');
        $workspace = $om->get(Workspace::class);
        $experiments = $om->get(Experiments::class);
        $base = [
            'name' => 'Experiment control', 'source' => 'sales_email_order_guest_template',
            'store_id' => $store, 'scope' => 'stores',
            'design' => ['subject' => 'Your order confirmation', 'blocks' => [['type' => 'native']]],
            'mail' => [],
        ];
        $alternative = $base;
        $alternative['name'] = 'Experiment variant';
        $alternative['design']['subject'] = 'Thank you for your order';
        [$control, $variant] = $workspace->change('save', [$base, $alternative], 1)['ids'];
        $read = static fn(int $id): array => $workspace->get($id)['document'];
        $workspace->change('review', [$read($control), $read($variant)], 1);
        $workspace->change('approve', [$read($control), $read($variant)], 2);
        $workspace->change('assign', [$read($control)], 2);
        $workspace->change('publish', [$read($variant)], 2);
        $publications = array_column($workspace->listing(), 'template_id', 'id');
        $a = (int)$publications[$control];
        $b = (int)$publications[$variant];
        try {
            $experiments->start($store, $a, $b, 'design', 20, 2);
            $check(false, 'Incorrect experiment type was accepted.');
        } catch (LocalizedException) {
            // Expected before a test is written.
        }
        $configuration = $experiments->start($store, $a, $b, 'subject', 20, 2);
        $id = (int)$configuration['experiments'][0]['experiment_id'];
        $arms = [];
        for ($i = 0; $i < 100; ++$i) {
            $hash = $policy->recipientHash('experiment-' . $i . '@example.com');
            $test = $experiments->choose($store, $a, $hash);
            $check($test && $test['arm'] === Experiments::arm($id, $hash, 20)
                && (int)$test['template']['template_id'] === ($test['arm'] === 'A' ? $a : $b),
                'Unexpected test allocation.');
            $arms[$test['arm']] = 'experiment-' . $i . '@example.com';
        }
        $check(isset($arms['A'], $arms['B']), 'The cohort did not expose both arms.');
        self::renderVariant($om, $store, $a, $b, $arms['B'], $check);

        $repository = $om->get(Repository::class);
        $sales = $resource->getTableName('sales_order');
        foreach ([
            ['A', 'USD', '50.00', '6.75', 'processing', '0.1.1'],
            ['A', 'EUR', '23.95', '0', 'complete', '0.1.1'],
            ['B', 'USD', '18.50', '3.50', 'closed', '2'],
            ['B', 'USD', '19.99', '0', 'canceled', '2'],
            ['B', 'USD', '0', '0', 'pending_payment', '2'],
        ] as [$arm, $currency, $paid, $refund, $state, $block]) {
            $suffix = bin2hex(random_bytes(6));
            $email = 'experiment-' . $suffix . '@example.com';
            $db->insert($sales, [
                'increment_id' => 'experiment-' . $suffix, 'store_id' => $store, 'state' => $state,
                'order_currency_code' => $currency, 'total_paid' => $paid, 'total_refunded' => $refund,
            ]);
            $order = (int)$db->lastInsertId($sales);
            $token = $policy->token();
            $delivery = $repository->start([[
                'store_id' => $store, 'template_code' => (string)($arm === 'A' ? $a : $b), 'source' => $base['source'],
                'revision' => 1, 'experiment_id' => $id, 'experiment_arm' => $arm,
                'recipient_hash' => $policy->recipientHash($email), 'recipient_mask' => $policy->mask($email),
                'status' => 'pending', 'created_at' => time(), 'expires_at' => time() + 1200,
            ]], [[
                'token' => $policy->reference($token), 'product_id' => 42, 'campaign' => 'check', 'block_path' => $block,
            ]]);
            $repository->finish($delivery, 'submitted');
            $repository->click($store, $token, 42, 'check');
            $repository->attribute($store, $email, $order, [42], true);
            $repository->attribute($store, $email, $order, [42], true);
        }
        $totals = [];
        foreach ($repository->revenue($store, 1)['rows'] as $row) {
            if ((int)$row['experiment_id'] === $id) {
                $check((int)$row['revision'] === 1 && (int)$row['orders'] === 1, 'Revenue duplicated or lost the revision.');
                $totals[$row['experiment_arm'] . '/' . $row['currency'] . '/' . $row['revenue_block']] = (float)$row['revenue'];
            }
        }
        ksort($totals);
        $check($totals === ['A/EUR/0.1.1' => 23.95, 'A/USD/0.1.1' => 43.25, 'B/USD/2' => 15.0],
            'Revenue failed currency grouping, refunds or eligible order checks.');
        $workspace->change('save', [$read($variant)], 1);
        $hash = $policy->recipientHash('experiment@example.com');
        $check($experiments->choose($store, $a, $hash) === null, 'A stale publication remained in the experiment.');
        $experiments->stop($store, $id, 2);
        $check($experiments->choose($store, $a, $hash) === null, 'A stopped experiment remained eligible.');
        $workspace->change('restore', [$read($control)], 2);
        echo "Approved experiments, sticky cohorts, currency and block attribution, refunds and stop checks passed.\n";
    }
    private static function renderVariant(
        ObjectManagerInterface $om,
        int $store,
        int $control,
        int $variant,
        string $email,
        callable $check
    ): void {
        $controlBody = '<html><body class="kk-email">Control content</body></html>';
        $part = $om->get(MimePartInterfaceFactory::class)->create(['content' => $controlBody, 'type' => 'text/html']);
        $message = $om->get(EmailMessageInterfaceFactory::class)->create([
            'subject' => 'Your order confirmation', 'to' => [new Address($email, null)],
            'body' => $om->get(MimeMessageInterfaceFactory::class)->create(['parts' => [$part]]),
        ]);
        $order = $om->create(Order::class);
        $order->setEntityId(1000000000)->setIncrementId('fixture-1000000000')->setStoreId($store)->setCustomerEmail($email);
        $state = [
            'id' => $control, 'options' => ['area' => Area::AREA_FRONTEND, 'store' => $store],
            'vars' => ['order' => $order],
        ];
        $result = $om->get(Variant::class)->apply($message, $state);
        $check(($result['rendered_template'] ?? null) === $variant && ($result['experiment_arm'] ?? null) === 'B'
            && $message->getSubject() === 'Thank you for your order'
            && str_contains($message->getBodyText(), 'Control content'), 'The subject variant did not render on the real Magento message.');
    }

}
