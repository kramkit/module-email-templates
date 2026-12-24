<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\Composition;
use KramKit\EmailTemplates\Model\Delivery\Policy;
use KramKit\EmailTemplates\Model\Delivery\Repository;
use KramKit\EmailTemplates\Model\Dynamic\Manager;
use KramKit\EmailTemplates\Model\Library;
use KramKit\EmailTemplates\Model\Studio\LanguageService;
use KramKit\EmailTemplates\Model\Studio\ReferenceImage;
use KramKit\EmailTemplates\Model\Studio\Resources;
use KramKit\EmailTemplates\Model\Studio\TemplateDesigner;
use Magento\Framework\App\Config\ScopeConfigInterface;
use KramKit\EmailTemplates\Model\Studio\Review;
use KramKit\EmailTemplates\Model\Studio\Translation;
use KramKit\EmailTemplates\Model\Workspace;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManagerInterface;

/** Integration.php owns the surrounding transaction and verifies rollback. */
final class StudioChecks
{
    private static function generatedDesigns(ObjectManagerInterface $om, array $doc, callable $check): void
    {
        $service = new class extends LanguageService {
            public function __construct()
            {
            }

            public function generate(string $prompt, ?string $jpeg = null): array
            {
                if (str_contains($prompt, 'Member offer') || str_contains($prompt, 'Review sample')) {
                    throw new \RuntimeException('Draft data in the design request.');
                }
                return [
                    'subject' => 'An update for you', 'preheader' => 'Review the details below',
                    'theme' => ['accent' => '#184344', 'ink' => '#122222', 'muted' => '#415252',
                        'surface' => '#FFFFFF', 'background' => '#EEEEEE', 'font' => 'Georgia'],
                    'blocks' => [
                        ['type' => $jpeg ? 'logo' : 'brand'], ['type' => 'divider'],
                        ['type' => 'heading', 'text' => 'Your update'],
                        ['type' => 'text', 'text' => 'Please review this information.'],
                        ['type' => 'native'], ['type' => 'spacer', 'size' => 12],
                        ['type' => 'note', 'text' => 'Thank you for visiting.'],
                        ['type' => 'button', 'text' => 'Visit the store'],
                    ],
                ];
            }
        };
        $composer = $om->get(Composition::class);
        $designer = new TemplateDesigner($service, $composer, $om->get(Library::class), $om->get(ScopeConfigInterface::class));
        $doc['design']['blocks'][] = ['type' => 'sales_section', 'section' => 'totals'];
        $order = $designer->propose($doc, 'Calm with a serif heading', null);
        $check(array_column($order['design']['blocks'], 'type') === [
            'brand', 'divider', 'heading', 'text', 'native', 'sales_section', 'spacer', 'note', 'button',
        ] && str_contains($order['preview']['html'], 'Your update'), 'Generated order layout lost sales content.');
        $doc['source'] = 'customer_password_forgot_email_template';
        $doc['design']['blocks'] = [['type' => 'native']];
        $doc['design']['theme']['direction'] = 'rtl';
        $doc['design']['subject'] = 'Password help';
        ob_start();
        try {
            imagepng(imagecreatetruecolor(32, 32));
            $jpeg = ReferenceImage::jpeg((string)ob_get_contents());
        } finally {
            ob_end_clean();
        }
        $account = $designer->propose($doc, '', $jpeg);
        $doc['design'] = $account['design'];
        $canvas = $composer->preview($doc, 0, true);
        $check($doc['design']['theme']['direction'] === 'rtl' && $doc['design']['blocks'][0]['src'] === '@logo'
            && str_contains($canvas['html'], 'Your update') && str_contains($canvas['html'], 'data-kk-edit')
            && str_contains(strtolower($account['preview']['html']), 'password'), 'Generated account preview failed.');
        echo "Generated order, sales section and editable RTL password previews passed using a model fixture.\n";
    }

    public static function run(ObjectManagerInterface $om, int $store, int $other, callable $check): void
    {
        $database = $om->get(ResourceConnection::class);
        $db = $database->getConnection();
        $workspace = $om->get(Workspace::class);
        $composer = $om->get(Composition::class);
        $catalog = $om->get(Resources::class);
        $review = $om->get(Review::class);
        $translator = $om->get(Translation::class);
        $manager = $om->get(Manager::class);
        $context = ['source' => 'sales_email_order_guest_template', 'store_id' => $store];
        $profile = $manager->run('dynamic_list', $context, 1);
        $manager->run('dynamic_save', $context + ['revision' => $profile['revision'], 'settings' => [
            'variables' => [['code' => 'tagline', 'label' => 'Tagline', 'value' => 'Market square']],
            'tracking' => [['code' => 'standard', 'type' => 'method', 'url' => 'https://example.com/parcel/{number}']],
        ]], 1);
        $check(count($manager->run('dynamic_variables', $context, 1)['variables']) === 1, 'Variable catalogue failed.');
        foreach (['order', 'invoice', 'shipment', 'creditmemo'] as $kind) {
            $result = $manager->run('dynamic_search', ['source' => 'sales_email_' . $kind . '_guest_template',
                'store_id' => $store, 'from' => '2000-01-01', 'to' => '2099-12-31'], 1);
            $check($result['kind'] === $kind && $result['guest'], 'Incorrect document selection.');
            foreach ($result['records'] as $record) {
                $check(!isset($record['customer_email']), 'Finder exposed the customer email.');
            }
        }
        $tree = ['mode' => 'all', 'children' => [['field' => 'order_total', 'operator' => 'gte', 'value' => '20']]];
        $doc = $context + ['name' => 'Review sample', 'design' => [
            'subject' => 'Hello [[kk_global.tagline]]', 'preheader' => 'Delivery',
            'blocks' => [
                ['type' => 'columns', 'columns' => [
                    ['width' => 60, 'blocks' => [['type' => 'text', 'rich' => ['text' => '<strong>Member offer</strong>'], 'rules' => $tree]]],
                    ['width' => 40, 'blocks' => [['type' => 'text', 'text' => 'Shop at [[store.frontend_name]]']]],
                ]],
                ['type' => 'native'],
            ],
        ]];
        $visible = $composer->preview($doc, 0, false, 'normal', ['order_total' => '30']);
        $hidden = $composer->preview($doc, 0, false, 'normal', ['order_total' => '1']);
        $check(str_contains($visible['html'], 'Member offer') && !str_contains($hidden['html'], 'Member offer'),
            'Nested conditional rendering failed.');
        $check(str_contains($visible['subject'], 'Market square'), 'Global subject evaluation failed.');
        $check(!str_contains($visible['html'], '<!--kk-condition:'), 'Unresolved conditional marker.');
        $invalid = $doc;
        $invalid['design']['blocks'][0]['columns'][1]['blocks'][0]['text'] = '[[kk_global.missing]]';
        $findings = $review->run('health', ['document' => $invalid], 1);
        $check(in_array('0.1.0', array_column($findings['issues'], 'path'), true), 'Nested health navigation failed.');
        $check($findings['bytes'] > 0 && Review::contrast('#000000', '#FFFFFF') === 21.0, 'Rendered checks failed.');
        $health = $review->run('health', ['document' => $doc], 1);
        $check(($health['spam_risk']['level'] ?? null) === 'low', 'Transactional health risk score is missing or elevated.');
        $spam = $doc;
        $spam['design']['subject'] = 'CLAIM YOUR CASH PRIZE!!!';
        $spam['design']['blocks'][0]['columns'][1]['blocks'][0] = ['type' => 'text', 'text' => 'Double your money.'];
        $health = $review->run('health', ['document' => $spam], 1);
        $check(($health['spam_risk']['level'] ?? null) === 'moderate'
            && in_array('pressure_copy', array_column($health['spam_risk']['signals'], 'code'), true),
            'Health did not assess the rendered subject and message.');
        echo "Scoped record search, global values, nested rules, block health and spam risk passed.\n";
        $doc = $composer->normalize($doc);
        self::generatedDesigns($om, $doc, $check);
        $kit = $context + ['name' => 'Identity', 'kind' => 'brand', 'data' => [
            'theme' => $doc['design']['theme'], 'blocks' => [['brand_slot' => 'header', 'type' => 'brand', 'text' => 'North']],
        ]];
        $asset = $catalog->run('library_save', $kit, 1)['entry'];
        $id = $asset['id'];
        $draft = $catalog->run('library_apply', ['id' => $id, 'version' => 1, 'document' => $doc], 1)['document'];
        $draftId = $workspace->change('save', [$draft], 1)['ids'][0];
        $read = static fn() => $workspace->get($draftId)['document'];
        $entry = static fn() => array_column($catalog->run('library_list', [], 1), null, 'id')[$id];
        $check(count($entry()['links']) === 1, 'Linked resource usage was not reported.');
        $review->run('baseline', $read(), 1);
        $kit['data']['blocks'][0]['text'] = 'South';
        $catalog->run('library_save', $kit + ['id' => $id, 'version' => 1, 'links' => $entry()['links'], 'override' => true], 2);
        $check($read()['version'] === 2 && $read()['design']['blocks'][0]['text'] === 'South', 'Brand propagation failed.');
        $check($review->run('compare', $read(), 1)['changed'], 'Baseline missed a change.');
        $catalog->run('library_restore', ['id' => $id, 'revision' => 1, 'version' => 2, 'links' => $entry()['links']], 2);
        $check($read()['design']['blocks'][0]['text'] === 'North' && $read()['design']['brand_version'] === 3,
            'Resource restoration failed.');
        $check(count($review->run('coverage', $context, 1)) >= 34, 'Incomplete template coverage.');
        echo "Brand scopes, resource propagation, history, coverage and baseline passed.\n";
        $target = ['store_id' => $other];
        $request = $read() + ['targets' => [$target]];
        $reviewRows = $translator->run('translate', $request, 1)[0]['rows'];
        $check(isset($reviewRows['1.1.0.text']), 'Nested translation field is missing.');
        $request['targets'][0]['values'] = ['1.1.0.text' => 'Discover [[store.frontend_name]]'];
        $new = $translator->run('translate_save', $request, 1)['ids'][0];
        $request['targets'][0] = $target + ['id' => $new, 'version' => 1];
        $result = $translator->run('translate', $request, 1);
        $check($result[0]['rows']['1.1.0.text']['value'] === 'Discover [[store.frontend_name]]', 'Translation retention failed.');
        $request['targets'][0]['values'] = ['1.1.0.text' => 'Missing token'];
        try {
            $translator->run('translate_save', $request, 1);
            $check(false, 'Translation removed a token.');
        } catch (LocalizedException) {
            // Expected.
        }
        $changed = $read();
        $nested = &$changed['design']['blocks'][1]['columns'][1]['blocks'];
        array_unshift($nested, ['type' => 'text', 'text' => 'New paragraph']);
        $workspace->change('save', [$changed], 2);
        $updated = $translator->run('translate', $read() + ['targets' => [$target + ['id' => $new, 'version' => 1]]], 1);
        $check($updated[0]['rows']['1.1.0.text']['value'] === 'New paragraph'
            && $updated[0]['rows']['1.1.1.text']['value'] === 'Discover [[store.frontend_name]]',
            'An inserted block displaced a translation.');
        $workspace->change('delete', [$read()], 1);
        $trash = array_column($workspace->listing(true), null, 'id');
        $workspace->change('recover', [$trash[$draftId]], 1);
        $check(count($workspace->get($draftId)['history']) === 4, 'Trash lost revisions.');
        $workspace->change('review', [$read()], 2);
        $workspace->change('approve', [$read()], 3);
        $workspace->change('schedule', [$read() + ['at' => gmdate('Y-m-d H:i:s', time() + 1800)]], 3);
        $check($read()['workflow'] === 'scheduled', 'Scheduling failed.');
        $workspace->change('cancel', [$read()], 3);
        $table = $database->getTableName('kramkit_email_design');
        $scheduler = 0;
        if (!$db->fetchOne($db->select()->from($table, 'design_id')->where('workflow = ?', 'scheduled'))) {
            $acl = $om->get(\Magento\Framework\Acl\Builder::class)->getAcl();
            $people = $db->fetchAll($db->select()->from(['a' => $database->getTableName('admin_user')], ['user_id'])
                ->join(['r' => $database->getTableName('authorization_role')], 'a.user_id = r.user_id', 'role_id')
                ->where('a.is_active = 1')->where('r.role_type = ?', 'U')->where('r.user_type = ?', 2));
            foreach ($people as $person) {
                if ($acl->isAllowed($person['role_id'], 'KramKit_EmailTemplates::publish')
                    && $acl->isAllowed($person['role_id'], 'KramKit_EmailTemplates::edit')
                    && $acl->isAllowed($person['role_id'], 'KramKit_EmailTemplates::schedule')) {
                    $scheduler = (int)$person['user_id'];
                    break;
                }
            }
        }
        $workspace->change('schedule', [$read() + ['at' => gmdate('Y-m-d H:i:s', time() + 3600)]], $scheduler ?: 3);
        $db->update($database->getTableName('kramkit_email_design'), ['scheduled_at' => gmdate('Y-m-d H:i:s', time() - 3)],
            ['design_id = ?' => $draftId]);
        if ($scheduler) {
            $om->get(\KramKit\EmailTemplates\Model\Studio\Release::class)->execute();
            echo "Cron entry point exercised with the scheduling role check.\n";
        } else {
            $workspace->change('release', [$read() + ['scheduled_by' => 3]], 3);
        }
        $check(!array_filter($review->run('coverage', $context, 1),
            static fn($row) => $row['source'] === $context['source']
                && in_array((string)__('Published content is missing or changed outside the studio.'), $row['issues'], true)),
            'Published template digest failed coverage.');
        $check($read()['published'] === 4 && $read()['workflow'] === 'published', 'Due publication failed.');
        $workspace->change('save', [$read()], 2);
        $check($read()['workflow'] === 'draft' && $read()['requires_review'] && !$read()['reviewer'], 'Review gate was lost.');
        echo "Translation preservation, token protection, trash, review and timed publication passed.\n";
        self::delivery($om, $store, $check);
    }

    private static function delivery(ObjectManagerInterface $om, int $store, callable $check): void
    {
        $writer = $om->get(\Magento\Framework\App\Config\Storage\WriterInterface::class);
        foreach (['enabled' => '1', 'postmark' => '1', 'provider' => 'postmark'] as $name => $value) {
            $writer->save('kramkit_email_templates/delivery/' . $name, $value, 'stores', $store);
        }
        $om->get(\Magento\Framework\App\Cache\TypeListInterface::class)->cleanType('config');
        $om->get(\Magento\Framework\App\Config\ReinitableConfigInterface::class)->reinit();
        $repository = $om->get(Repository::class);
        $policy = $om->get(Policy::class);
        $email = 'studio-test@example.com';
        $token = $policy->token();
        $hash = $policy->reference($token);
        $base = $repository->stats($store);
        $ids = $repository->start([['store_id' => $store, 'template_code' => 'test', 'source' => 'test',
            'recipient_mask' => $policy->mask($email), 'recipient_hash' => $policy->recipientHash($email),
            'created_at' => time(), 'expires_at' => time() + 600, 'open_token' => $hash, 'provider_ref' => $hash,
            'status' => 'pending']], [['token' => $hash, 'product_id' => 23, 'campaign' => 'test']]);
        $repository->finish($ids, 'submitted');
        $repository->provider($token, $email, 'delivered');
        $repository->open($store, $token);
        $repository->click($store, $token, 23, 'test');
        $repository->attribute($store, $email, 1000000000, [23]);
        $after = $repository->stats($store);
        foreach (['submitted', 'delivered', 'opened', 'clicked', 'purchased', 'recommended'] as $metric) {
            $check($after[$metric] === $base[$metric] + 1, 'Incorrect delivery count for ' . $metric);
        }
        $rows = $repository->listing(['store_id' => $store, 'template' => 'test', 'status' => 'delivered']);
        $check(!str_contains(json_encode($rows), $email) && count($rows['rows']) > 0, 'Delivery search or masking failed.');
        echo "Masked delivery records, provider status, clicks, opens and purchase attribution passed.\n";
    }
}
