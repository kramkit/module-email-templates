<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Studio;

use KramKit\EmailTemplates\Model\Composition;
use KramKit\EmailTemplates\Model\Workspace;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Acl\Builder;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;

/** Notes stay on their original revision. A merge returns an editable proposal only. */
class Collaboration
{
    private const ASSIGNEE_LIMIT = 25;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Workspace $workspace,
        private readonly Composition $composer,
        private readonly Builder $acl
    ) {
    }

    public function run(string $action, array $input, int $author): array
    {
        $id = (int)($input['id'] ?? 0);
        $db = $this->resource->getConnection();
        $notes = $this->resource->getTableName('kramkit_email_note');
        $presence = $this->resource->getTableName('kramkit_email_presence');
        $revision = $input['version'] ?? 0;
        $version = (int)$db->fetchOne($db->select()->from($this->resource->getTableName('kramkit_email_design'), 'version')
            ->where('design_id = ?', $id)->where('deleted_at IS NULL'));
        if (!$version || !is_int($revision) || $revision < 1 || $revision > $version) {
            throw new LocalizedException(__('Open a saved design before collaborating.'));
        }
        if ($action === 'team_board' && array_key_exists('assignee_search', $input)) {
            $search = $input['assignee_search'];
            if (!is_string($search) || mb_strlen($search) > 128) {
                throw new LocalizedException(__('Enter up to 128 characters to search for a teammate.'));
            }
            return $this->assignees(trim($search), $author);
        }
        if ($action === 'team_merge') {
            $base = $this->workspace->get($id, $revision)['document'];
            $current = $this->workspace->get($id);
            $mine = $this->composer->normalize($input['document'] ?? []);
            $merged = self::combine($this->composer->normalize($base), $mine, $this->composer->normalize($current['document']));
            $current['document'] = array_replace($current['document'], $this->composer->normalize($merged));
            return $current;
        }
        if ($action === 'team_post') {
            $body = trim((string)($input['body'] ?? ''));
            $path = (string)($input['anchor'] ?? '');
            $who = (int)($input['assignee'] ?? 0);
            if ($revision !== $version || !$body || mb_strlen($body) > 1600
                || ($path !== '' && !preg_match('/^\d{1,2}(?:\.\d{1,2}){0,6}$/D', $path))) {
                throw new LocalizedException(__('Check the current revision, block and comment (up to 1,600 characters).'));
            }
            if ($who && !$this->people($this->activePeople()->where('a.user_id = ?', $who), 1)) {
                throw new LocalizedException(__('Choose an active teammate with access to the team workspace.'));
            }
            $db->insert($notes, ['design_id' => $id, 'author' => $author, 'body' => $body, 'anchor' => $path,
                'revision' => $version, 'assignee' => $who ?: null]);
        }
        if ($action === 'team_close') {
            $db->update($notes, ['closed_by' => !empty($input['close']) ? $author : null], [
                'design_id = ?' => $id, 'note_id = ?' => (int)$input['note_id'],
            ]);
        }
        $now = time();
        $db->insertOnDuplicate($presence, ['author' => $author, 'design_id' => $id, 'seen_at' => $now], ['seen_at']);
        $editors = $db->fetchCol($db->select()->from($presence, 'author')->where('design_id = ?', $id)
            ->where('author != ?', $author)->where('seen_at > ?', $now - 75));
        $query = $db->select()->from($notes)->where('design_id = ?', $id);
        $open = (int)$db->fetchOne((clone $query)->reset('columns')->columns('COUNT(*)')->where('closed_by IS NULL'));
        $response = compact('version', 'editors', 'open');
        if ($action !== 'team_presence') {
            $response['notes'] = $db->fetchAll($query->order(['note_id DESC']));
        }
        if ($action === 'team_board') {
            $participants = [$author, ...$editors];
            foreach ($response['notes'] as $note) {
                array_push($participants, $note['author'], $note['assignee'], $note['closed_by']);
            }
            $response['people'] = $this->people($this->activePeople()
                ->where('a.user_id IN (?)', array_unique(array_filter($participants))));
            $response += $this->assignees('', $author);
        }
        return $response;
    }

    private function activePeople(): Select
    {
        return $this->resource->getConnection()->select()
            ->from(['a' => $this->resource->getTableName('admin_user')], ['user_id', 'firstname', 'lastname'])
            ->join(['r' => $this->resource->getTableName('authorization_role')], 'a.user_id = r.user_id', 'role_id')
            ->where('a.is_active = ?', 1)
            ->where('r.role_type = ?', 'U')
            ->where('r.user_type = ?', UserContextInterface::USER_TYPE_ADMIN);
    }

    private function people(Select $query, ?int $limit = null): array
    {
        $acl = $this->acl->getAcl();
        $rows = $this->resource->getConnection()->query($query);
        $people = [];
        while (count($people) !== $limit && ($row = $rows->fetch())) {
            if ($acl->hasRole($row['role_id']) && $acl->isAllowed($row['role_id'], 'KramKit_EmailTemplates::team')) {
                $id = (int)$row['user_id'];
                $people[$id] = ['id' => $id, 'name' => trim($row['firstname'] . ' ' . $row['lastname'])];
            }
        }
        return array_values($people);
    }

    private function assignees(string $search, int $author): array
    {
        $query = $this->activePeople();
        if ($search !== '') {
            if (str_starts_with($search, '#') && ctype_digit(substr($search, 1))) {
                $query->where('a.user_id = ?', (int)substr($search, 1));
            } else {
                $pattern = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
                $query->where("CONCAT_WS(' ', a.firstname, a.lastname) LIKE ? ESCAPE '!'", $pattern);
            }
        } else {
            $db = $this->resource->getConnection();
            $query->order(new \Zend_Db_Expr($db->quoteInto('a.user_id <> ?', $author)));
        }
        $assignees = $this->people($query->order(['a.firstname', 'a.lastname', 'a.user_id']), self::ASSIGNEE_LIMIT + 1);
        return [
            'assignees' => array_slice($assignees, 0, self::ASSIGNEE_LIMIT),
            'more_assignees' => count($assignees) > self::ASSIGNEE_LIMIT,
        ];
    }

    public static function combine(array $base, array $mine, array $other): array
    {
        $result = $other;
        foreach (['name', 'mail'] as $key) {
            $result[$key] = self::choose($base[$key], $mine[$key], $other[$key], $key);
        }
        $a = $base['design'];
        $b = $mine['design'];
        $c = $other['design'];
        foreach (['subject', 'preheader', 'campaign'] as $field) {
            $result['design'][$field] = self::choose($a[$field] ?? '', $b[$field] ?? '', $c[$field] ?? '', $field);
            unset($a[$field], $b[$field], $c[$field]);
        }
        // Keep linked themes and structural edits atomic. In a stable layout merge independent rows.
        if ($a !== $b && $a !== $c && $b !== $c
            && $a['blocks'] !== $b['blocks'] && $a['blocks'] !== $c['blocks']
            && Translation::shape($a['blocks']) === Translation::shape($b['blocks'])
            && Translation::shape($a['blocks']) === Translation::shape($c['blocks'])) {
            foreach ($a['blocks'] as $i => $block) {
                $c['blocks'][$i] = self::choose($block, $b['blocks'][$i], $c['blocks'][$i], (string)__('block %1', $i + 1));
            }
            $b['blocks'] = $a['blocks'];
        }
        $design = self::choose($a, $b, $c, 'layout');
        $result['design'] = $design + array_intersect_key($result['design'], array_flip(['subject','preheader','campaign']));
        return $result;
    }

    private static function choose(mixed $base, mixed $mine, mixed $other, string $field): mixed
    {
        if ($mine !== $base && $other !== $base && $mine !== $other) {
            throw new LocalizedException(__('Both editors changed %1. Use History to compare and reconcile this change.', $field));
        }
        return $mine !== $base ? $mine : $other;
    }
}
