<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\Composition;
use KramKit\EmailTemplates\Model\Library;
use KramKit\EmailTemplates\Model\Mail\Message;
use KramKit\EmailTemplates\Model\Studio\Collaboration;
use KramKit\EmailTemplates\Model\Studio\FileMatrix;
use KramKit\EmailTemplates\Model\Workspace;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\ObjectManagerInterface;

/** Integration.php opens and verifies the enclosing rollback transaction. */
final class ReleaseChecks
{
    public static function run(ObjectManagerInterface $om, int $store, callable $check): void
    {
        $resource = $om->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $check($db->getTransactionLevel() === 1, 'Expected rollback protection.');
        $workspace = $om->get(Workspace::class);
        $team = $om->get(Collaboration::class);
        $matrix = $om->get(FileMatrix::class);
        $save = static fn($d) => $workspace->change('save', [$d], 1)['ids'][0];
        $get = static fn($id) => $workspace->get($id)['document'];
        $draft = static fn($code, $blocks) => [
            'name' => 'Release check', 'source' => $code, 'store_id' => $store, 'scope' => 'stores',
            'design' => ['blocks' => $blocks],
        ];
        $base = $draft('sales_email_invoice_guest_template', [['type' => 'native']]);
        $a = $save($base + ['mail' => ['attachments' => [['type' => 'sales', 'filename' => 'invoice.pdf']]]]);
        $single = $workspace->change('save', [$base], 1, response: 'record');
        $b = $single['ids'][0];
        $check(!isset($single['list']) && $single['record']['document']['id'] === $b
            && count($single['record']['history']) === 1, 'Expected one saved revision without a library reload.');
        $plan = ['source' => $get($a), 'files' => [0], 'targets' => [$get($b)], 'mode' => 'add'];
        $check($matrix->run($plan, 2, false)[0]['changed'] && $get($b)['version'] === 1, 'Read-only matrix failed.');
        $matrix->run($plan, 2, true);
        $current = $get($b);
        $check($current['version'] === 2 && $current['mail']['attachments'][0]['filename'] === 'invoice.pdf',
            'File assignment did not create an intact draft.');
        $plan['targets'] = [$current];
        $check(!$matrix->run($plan, 1, true)['ids'], 'Duplicate file attachment was added.');
        $roster = $team->run('team_board', $current, 1);
        $check(is_array($roster['assignees']) && count($roster['assignees']) <= 25, 'Expected a bounded assignee list.');
        $person = $roster['assignees'][0] ?? null;
        $assignee = $person['id'] ?? 0;
        if ($person) {
            $check(array_keys($person) === ['id', 'name'] && is_int($assignee) && is_string($person['name']),
                'Unexpected fields or types in the assignee directory.');
            $exact = $team->run('team_board', $current + ['assignee_search' => '#' . $assignee], 3);
            $check($exact === ['assignees' => [$person], 'more_assignees' => false],
                'Assignee ID search returned unexpected data.');
            if ($person['name'] !== '' && !preg_match('/^#\d+$/D', $person['name'])) {
                $byName = $team->run('team_board', $current + ['assignee_search' => $person['name']], 3);
                $check(in_array($person, $byName['assignees'], true) || $byName['more_assignees'],
                    'Could not find the teammate by name.');
            }
        }
        $disabled = $db->fetchOne($db->select()->from($resource->getTableName('admin_user'), 'user_id')
            ->where('is_active = ?', 0)->limit(1));
        if ($disabled) {
            $byDisabledId = $team->run('team_board', $current + ['assignee_search' => '#' . $disabled], 3);
            $check(!$byDisabledId['assignees'], 'Assignee search exposed a disabled administrator.');
        }
        $posted = $team->run('team_post', $current + ['body' => 'Check the title', 'assignee' => $assignee, 'anchor' => '0'], 1);
        $check($posted['open'] === 1 && count($posted['notes']) === 1 && (int)$posted['notes'][0]['assignee'] === $assignee,
            'Failed to post a review task with the chosen assignee.');
        $review = $team->run('team_board', $current, 1);
        $check(!$person || in_array($person, $review['people'], true), 'Expected the task assignee in the board names.');
        $board = $team->run('team_close', $current + ['note_id' => $posted['notes'][0]['note_id'], 'close' => true], 2);
        $check(!$board['open'] && count($board['editors']) === 1, 'Team presence or resolution failed.');
        $remote = $mine = $current;
        $remote['design']['subject'] = 'Edited remotely';
        $mine['design']['preheader'] = 'Edited locally';
        $save($remote);
        $result = $team->run('team_merge', $current + ['document' => $mine], 2);
        $check($result['document']['design']['subject'] === 'Edited remotely'
            && $result['document']['design']['preheader'] === 'Edited locally'
            && $get($b)['design']['preheader'] === '', 'Merge proposal lost edits or wrote to the database.');
        $save($result['document']);
        $check($get($b)['version'] === 4, 'Merged revision was not saved.');
        echo "File matrix, idempotency, review tasks, presence and independent concurrent edits passed.\n";
        $events = $om->get(Library::class)->all();
        foreach (['design_email_header_template','design_email_footer_template','sales_cancellation_confirm_guest','contact_email_email_template'] as $source) {
            if (!isset($events[$source])) {
                continue;
            }
            $blocks = [['type' => 'text', 'text' => 'Release proof [[kk_global.tagline]]']];
            if (!isset($events[$source]['fragment'])) {
                $blocks[] = ['type' => 'native'];
            }
            $id = $save($draft($source, $blocks));
            $workspace->change('assign', [$get($id)], 1);
            $published = $get($id);
            $row = $db->fetchRow($db->select()->from($resource->getTableName('email_template'))
                ->where('template_id = ?', $published['template_id']));
            $check(str_contains($row['template_text'], 'Release proof'), 'Native template content missing for ' . $source);
            if ($source === 'sales_cancellation_confirm_guest') {
                $message = $om->create(TransportBuilder::class)->setTemplateIdentifier($source)
                    ->setTemplateOptions(['area' => 'frontend', 'store' => $store])
                    ->setTemplateVars(['customer_name' => 'Studio', 'order_id' => 'SAMPLE-001',
                        'guest_order_url' => 'https://example.com/confirm-cancellation'])
                    ->setFromByScope('general', $store)->addTo('preview@example.com')->getTransport()->getMessage();
                $body = Message::fromMagento($message)?->body();
                $check($body instanceof \Symfony\Component\Mime\Part\Multipart\AlternativePart
                    && str_contains($body->getParts()[1]->getBody(), 'Release proof')
                    && str_contains($body->getParts()[1]->getBody(), 'confirm-cancellation'), 'Guest cancellation assignment failed.');
            }
            if (isset($events[$source]['fragment'])) {
                $message = $om->create(TransportBuilder::class)->setTemplateIdentifier('contact_email_email_template')
                    ->setTemplateOptions(['area' => 'frontend', 'store' => $store])
                    ->setTemplateVars(['data' => new \Magento\Framework\DataObject(['name' => 'Alex','comment' => 'Form test'])])
                    ->setFromByScope('general', $store)->addTo('preview@example.com')->getTransport()->getMessage();
                $body = Message::fromMagento($message)?->body();
                $check($body instanceof \Symfony\Component\Mime\Part\TextPart
                    && str_contains($body->getBody(), 'Release proof Market square') && str_contains($body->getBody(), 'Form test'), 'Shared partial is absent from native mail.');
            }
            $workspace->change('restore', [$published], 1);
        }
        echo "Magento header, footer, contact and direct guest cancellation publication checks passed.\n";
    }
}
