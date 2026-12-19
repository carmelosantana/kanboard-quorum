<?php
namespace Kanboard\Plugin\Quorum\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Model\TaskModel;
use PDO;
use PDOStatement;

/**
 * Project availability polls: times, answers, and the one task a scheduled poll owns.
 *
 * Every public method checks the signed-in user's role in the project itself, so controllers, JSON-RPC and the
 * palette share one rule.
 */
final class Polls extends Base
{
    public const PAGE_SIZE = 30;
    public const PENDING_LIMIT = 200;
    public const STATUSES = ['open', 'scheduled', 'cancelled'];
    public const ACTIONS = ['edit', 'withdraw', 'restore', 'schedule', 'task', 'reopen', 'cancel', 'delete'];
    private const STALE = 'Someone changed this poll after you opened it.';
    private const NOT_CREATED = 'Kanboard did not create the task. Use Create the task to try again.';
    private const UNSURE = 'Kanboard reported an error while creating the task. Check the board before you use Create the task,'
        .' which adds a new one.';
    private const IN_FLIGHT = 'Quorum is still creating the task for this poll. Reload the page in a moment.';

    /** Test clock. */
    public ?int $now = null;

    public function now(): int
    {
        return $this->now ?? time();
    }

    private function me(): int
    {
        return (int)$this->userSession->getId();
    }

    public function zoneName(): string
    {
        return Slots::zone((string)$this->timezoneModel->getCurrentTimezone())->getName();
    }

    /** Active projects where the user has a role: id => name. */
    public function projects(): array
    {
        $user = $this->me();
        return $user && $this->userModel->isActive($user)
            ? $this->projectUserRoleModel->getActiveProjectsByUser($user) : [];
    }

    /** The user's role in an active project, or '' when they have none or either is inactive. */
    public function role(int $project): string
    {
        $user = $this->me();
        if ($project < 1 || !$user || !$this->userModel->isActive($user)
            || empty($this->projectModel->getById($project)['is_active'])) {
            return '';
        }
        return (string)$this->projectUserRoleModel->getUserRole($project, $user);
    }

    /** Actions: view, answer, create, manage (needs the poll), schedule (needs the poll). */
    public function allowed(int $project, string $action, ?array $poll = null): bool
    {
        $role = $this->role($project);
        if ($role === '') {
            return false;
        }
        $standard = in_array($role, [Role::PROJECT_MEMBER, Role::PROJECT_MANAGER], true);
        return match ($action) {
            'view', 'answer' => true,
            'create' => $standard,
            'manage' => $poll !== null && (int)$poll['project_id'] === $project
                && ($role === Role::PROJECT_MANAGER || ($standard && (int)($poll['organizer_id'] ?? 0) === $this->me())),
            'schedule' => $this->allowed($project, 'manage', $poll) && $this->column($project) > 0
                && $this->helper->user->hasProjectAccess('TaskModificationController', 'update', $project),
            default => false,
        };
    }

    /** The first column, when the user may create a task there. */
    private function column(int $project): int
    {
        $column = (int)$this->columnModel->getFirstColumnId($project);
        return $column && $this->helper->projectRole->canCreateTaskInColumn($project, $column)
            && $this->helper->user->hasProjectAccess('TaskCreationController', 'save', $project) ? $column : 0;
    }

    private function run(string $sql, array $args = []): PDOStatement
    {
        $statement = $this->db->getConnection()->prepare($sql);
        $statement->execute($args);
        return $statement;
    }

    private static function ids(array $ids): string
    {
        return implode(',', array_map('intval', $ids ?: [0]));
    }

    private static function name(array $user): string
    {
        return trim((string)($user['name'] ?? '')) !== '' ? trim($user['name']) : (string)$user['username'];
    }

    /** Validated title, note and length, or null with field errors. */
    private function details(array $input, array &$errors): ?array
    {
        $text = static fn (string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        [$title, $note] = [$text('title'), $text('note')];
        if (!mb_check_encoding($title.$note, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $title.$note)) {
            $errors['form'] = 'Remove the unsupported characters and try again.';
            return null;
        }
        if ($title === '' || mb_strlen($title) > 200 || preg_match('/[\r\n]/', $title)) {
            $errors['title'] = 'Enter a title of up to 200 characters.';
        }
        if (mb_strlen($note) > 2000) {
            $errors['note'] = 'Notes can be up to 2,000 characters.';
        }
        $length = $input['length'] ?? '';
        $minutes = is_int($length) ? $length : (is_string($length) && ctype_digit($length) ? (int)$length : 0);
        if (!in_array($minutes, Slots::LENGTHS, true)) {
            $errors['length'] = 'Choose a length from the list.';
        }
        return array_intersect_key($errors, array_flip(['title', 'note', 'length'])) ? null : [$title, $note, $minutes];
    }

    /** Creates a poll and its times. A form key already used in the project returns that poll instead. */
    public function create(int $project, array $input, ?array &$errors = [], bool &$duplicate = false): int
    {
        $errors = [];
        $duplicate = false;
        if (!$this->allowed($project, 'create')) {
            $errors['form'] = 'You cannot create polls in this project.';
            return 0;
        }
        $key = $input['key'] ?? '';
        if (!is_string($key) || !preg_match('/^[0-9a-f]{32}$/D', $key)) {
            $errors['key'] = 'This form has expired. Reload the page and try again.';
            return 0;
        }
        $find = fn () => (int)$this->db->table('quorum_polls')->eq('project_id', $project)->eq('form_key', $key)
            ->findOneColumn('id');
        if ($existing = $find()) {
            $duplicate = true;
            return $existing;
        }
        $fields = $this->details($input, $errors);
        $zone = $this->zoneName();
        $times = Slots::parse($input['times'] ?? [], $zone, $this->now(), $errors);
        if ($fields === null || $times === null || $errors) {
            return 0;
        }
        $this->db->startTransaction();
        try {
            $suffix = DB_DRIVER === 'mysql' ? ' ON DUPLICATE KEY UPDATE id=id' : ' ON CONFLICT DO NOTHING';
            $inserted = $this->run('INSERT INTO quorum_polls (project_id,organizer_id,title,note,length,zone,status,form_key,
                revision,created_at) VALUES (?,?,?,?,?,?,?,?,1,?)'.$suffix,
                [$project, $this->me(), ...$fields, $zone, 'open', $key, $this->now()])->rowCount() === 1;
            $id = $find();
            if ($inserted) {
                foreach ($times as $ts) {
                    $this->run('INSERT INTO quorum_options (poll_id,starts_at,withdrawn) VALUES (?,?,0)', [$id, $ts]);
                }
            }
            $duplicate = !$inserted;
            $this->db->closeTransaction();
            return $id;
        } finally {
            $this->db->cancelTransaction();
        }
    }

    /** One poll with times, counts, answers and who has not answered, or null when the user cannot see it. */
    public function poll(int $project, int $id): ?array
    {
        if ($id < 1 || !$this->allowed($project, 'view')) {
            return null;
        }
        $poll = $this->db->table('quorum_polls')->eq('id', $id)->eq('project_id', $project)->findOne();
        return $poll ? $this->describe($poll) : null;
    }

    /** The project of a poll the user can see, or 0. */
    public function locate(int $id): int
    {
        $project = $id > 0 ? (int)$this->db->table('quorum_polls')->eq('id', $id)->findOneColumn('project_id') : 0;
        return $project && $this->allowed($project, 'view') ? $project : 0;
    }

    private function describe(array $poll): array
    {
        $project = (int)$poll['project_id'];
        $now = $this->now();
        $me = $this->me();
        $options = [];
        foreach ($this->run('SELECT id,starts_at,withdrawn FROM quorum_options WHERE poll_id=? ORDER BY starts_at,id',
            [$poll['id']]) as $o) {
            $start = (int)$o['starts_at'];
            $options[(int)$o['id']] = [
                'id' => (int)$o['id'], 'starts_at' => $start, 'ends_at' => $start + (int)$poll['length'] * 60,
                'withdrawn' => (bool)(int)$o['withdrawn'], 'past' => $start <= $now,
                'yes' => 0, 'maybe' => 0, 'no' => 0, 'answers' => [],
            ];
        }
        $people = [];
        $mine = [];
        $rows = $this->run('SELECT a.option_id,a.user_id,a.answer,u.username,u.name FROM quorum_answers a
            JOIN quorum_options o ON o.id=a.option_id JOIN users u ON u.id=a.user_id WHERE o.poll_id=?', [$poll['id']]);
        foreach ($rows as $a) {
            $option = (int)$a['option_id'];
            $user = (int)$a['user_id'];
            if (!in_array($a['answer'], Slots::ANSWERS, true)) {
                continue;
            }
            if ($user === $me) {
                $mine[$option] = $a['answer'];
            }
            if ($options[$option]['withdrawn']) {
                continue;
            }
            $options[$option][$a['answer']]++;
            $options[$option]['answers'][$user] = $a['answer'];
            $people[$user] = self::name($a);
        }
        asort($people, SORT_NATURAL | SORT_FLAG_CASE);
        $pending = $this->pending($project, array_keys($people), $total);
        $organizer = $poll['organizer_id'] ? $this->db->table('users')->columns('username', 'name')
            ->eq('id', $poll['organizer_id'])->findOne() : null;
        return [
            'id' => (int)$poll['id'], 'project_id' => $project, 'title' => $poll['title'], 'note' => $poll['note'],
            'length' => (int)$poll['length'], 'zone' => $poll['zone'], 'status' => $poll['status'],
            'revision' => (int)$poll['revision'], 'organizer_id' => $poll['organizer_id'] ? (int)$poll['organizer_id'] : null,
            'organizer' => $organizer ? self::name($organizer) : null,
            'final_option_id' => $poll['final_option_id'] ? (int)$poll['final_option_id'] : null,
            'task' => $this->task($poll), 'options' => $options, 'people' => $people, 'mine' => $mine,
            'best' => Slots::best(array_values($options)), 'pending' => $pending, 'pending_total' => $total,
            'can' => [
                'answer' => $poll['status'] === 'open' && $this->allowed($project, 'answer'),
                'manage' => $this->allowed($project, 'manage', $poll),
                'schedule' => $this->allowed($project, 'schedule', $poll),
            ],
        ];
    }

    /** Active project people, direct or through a group, who have not answered: id => name, sorted. */
    private function pending(int $project, array $answered, ?int &$total = 0): array
    {
        $direct = $this->db->table('project_has_users')->eq('project_id', $project)->findAllByColumn('user_id');
        $groups = $this->db->table('project_has_groups')->eq('project_id', $project)->findAllByColumn('group_id');
        $grouped = $groups ? $this->db->table('group_has_users')->in('group_id', $groups)->findAllByColumn('user_id') : [];
        $ids = array_diff(array_unique(array_map('intval', array_merge($direct, $grouped))), $answered);
        $names = [];
        if ($ids) {
            foreach ($this->db->table('users')->columns('id', 'username', 'name')->in('id', array_values($ids))
                ->eq('is_active', 1)->findAll() as $user) {
                $names[(int)$user['id']] = self::name($user);
            }
        }
        asort($names, SORT_NATURAL | SORT_FLAG_CASE);
        $total = count($names);
        return array_slice($names, 0, self::PENDING_LIMIT, true);
    }

    /**
     * The poll's task while it is still in the poll's project. Once linked, only the stored ID counts: Kanboard copies
     * a task's reference to duplicates and recurrences, so the reserved reference is kept (and looked up) only while a
     * task creation is waiting to be linked.
     */
    private function task(array $poll): ?array
    {
        $tasks = fn () => $this->db->table('tasks')->columns('id', 'title', 'is_active')->eq('project_id', $poll['project_id']);
        $task = $poll['task_id'] ? $tasks()->eq('id', $poll['task_id'])->findOne() : null;
        if (!$task && !$poll['task_id'] && $poll['task_ref']) {
            $task = $tasks()->eq('reference', $poll['task_ref'])->asc('id')->findOne();
        }
        return $task ? ['id' => (int)$task['id'], 'title' => $task['title'], 'open' => (int)$task['is_active'] === 1] : null;
    }

    /** A page of polls in one status, newest first. */
    public function page(int $project, string $status = 'open', int $offset = 0, ?bool &$more = null,
        int $size = self::PAGE_SIZE): array
    {
        $more = false;
        if (!in_array($status, self::STATUSES, true) || $offset < 0 || !$this->allowed($project, 'view')) {
            return [];
        }
        $rows = $this->run('SELECT id,title,status,organizer_id,length,final_option_id,task_id FROM quorum_polls
            WHERE project_id=? AND status=? ORDER BY id DESC LIMIT '.($size + 1).' OFFSET '.$offset,
            [$project, $status])->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) > $size) {
            $more = true;
            array_pop($rows);
        }
        if (!$rows) {
            return [];
        }
        $ids = self::ids(array_column($rows, 'id'));
        $times = [];
        foreach ($this->run("SELECT id,poll_id,starts_at,withdrawn FROM quorum_options WHERE poll_id IN ($ids) ORDER BY starts_at") as $o) {
            $times[(int)$o['poll_id']][(int)$o['id']] = [(int)$o['starts_at'], (bool)(int)$o['withdrawn']];
        }
        $answered = [];
        foreach ($this->run("SELECT o.poll_id, COUNT(DISTINCT a.user_id) AS n FROM quorum_answers a
            JOIN quorum_options o ON o.id=a.option_id WHERE o.poll_id IN ($ids) AND o.withdrawn=0 GROUP BY o.poll_id") as $r) {
            $answered[(int)$r['poll_id']] = (int)$r['n'];
        }
        $mine = array_map('intval', $this->run("SELECT DISTINCT o.poll_id FROM quorum_answers a
            JOIN quorum_options o ON o.id=a.option_id WHERE a.user_id=? AND o.withdrawn=0 AND o.poll_id IN ($ids)",
            [$this->me()])->fetchAll(PDO::FETCH_COLUMN));
        $organizers = [];
        $organizerIds = array_filter(array_column($rows, 'organizer_id'));
        if ($organizerIds) {
            foreach ($this->db->table('users')->columns('id', 'username', 'name')->in('id', array_values($organizerIds))->findAll() as $u) {
                $organizers[(int)$u['id']] = self::name($u);
            }
        }
        $taskIds = array_filter(array_column($rows, 'task_id'));
        $tasks = $taskIds ? array_map('intval', $this->db->table('tasks')->eq('project_id', $project)
            ->in('id', array_values($taskIds))->findAllByColumn('id')) : [];
        $now = $this->now();
        $list = [];
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $active = array_filter($times[$id] ?? [], static fn ($t) => !$t[1]);
            $final = $r['final_option_id'] ? ($times[$id][(int)$r['final_option_id']][0] ?? null) : null;
            $starts = array_column($active, 0);
            $list[] = [
                'id' => $id, 'title' => $r['title'], 'status' => $r['status'],
                'organizer' => $organizers[(int)$r['organizer_id']] ?? null, 'length' => (int)$r['length'],
                'times' => count($active), 'first' => $starts ? min($starts) : null, 'last' => $starts ? max($starts) : null,
                'answered' => $answered[$id] ?? 0,
                'needs_answer' => $r['status'] === 'open' && !in_array($id, $mine, true) && $starts && max($starts) > $now,
                'starts_at' => $final, 'ends_at' => $final === null ? null : $final + (int)$r['length'] * 60,
                'task_id' => in_array((int)$r['task_id'], $tasks, true) ? (int)$r['task_id'] : null,
            ];
        }
        return $list;
    }

    /** Records the user's answer for one time of an open poll. Repeating it keeps that answer. */
    public function answer(int $project, int $poll, int $option, string $answer, ?string &$error = null): bool
    {
        $error = null;
        if (!in_array($answer, Slots::ANSWERS, true) || !$this->allowed($project, 'answer')) {
            $error = 'You cannot answer this poll.';
            return false;
        }
        if (($error = $this->unanswerable($project, $poll, $option)) !== null) {
            return false;
        }
        // The write repeats the checks, so a poll scheduled or a time withdrawn since the read above takes no answer.
        // PostgreSQL also share-locks the poll row, so a schedule claim in flight is waited for and then seen.
        $now = $this->now();
        $lock = DB_DRIVER === 'postgres' ? ' FOR SHARE OF p' : '';
        $upsert = DB_DRIVER === 'mysql'
            ? ' ON DUPLICATE KEY UPDATE answer=VALUES(answer), answered_at=VALUES(answered_at)'
            : ' ON CONFLICT (option_id,user_id) DO UPDATE SET answer=excluded.answer, answered_at=excluded.answered_at';
        $written = $this->run('INSERT INTO quorum_answers (option_id,user_id,answer,answered_at)
            SELECT o.id, '.$this->me().', ?, '.$now.' FROM quorum_options o JOIN quorum_polls p ON p.id=o.poll_id
            WHERE o.id=? AND p.id=? AND p.project_id=? AND p.status=? AND o.withdrawn=0 AND o.starts_at>?'.$lock.$upsert,
            [$answer, $option, $poll, $project, 'open', $now])->rowCount();
        // MySQL counts an upsert that changed nothing as zero rows, so look again before reporting a failure.
        return $written > 0 || ($error = $this->unanswerable($project, $poll, $option)) === null;
    }

    /** Why the user's answer for this time cannot be taken now, or null when it can. */
    private function unanswerable(int $project, int $poll, int $option): ?string
    {
        $row = $this->run('SELECT p.status, o.starts_at, o.withdrawn FROM quorum_options o
            JOIN quorum_polls p ON p.id=o.poll_id WHERE o.id=? AND p.id=? AND p.project_id=?', [$option, $poll, $project])
            ->fetch(PDO::FETCH_ASSOC);
        return match (true) {
            !$row => 'That time is no longer on the poll.',
            $row['status'] === 'scheduled' => 'This poll is scheduled, so answers are locked.',
            $row['status'] !== 'open' => 'This poll was cancelled.',
            (bool)(int)$row['withdrawn'] => 'That time was withdrawn.',
            (int)$row['starts_at'] <= $this->now() => 'That time has passed.',
            default => null,
        };
    }

    /**
     * Organizer actions. Each carries the revision the form was drawn from; repeating an action whose result is
     * already in place succeeds. $notice reports a scheduled poll whose task Kanboard did not create.
     */
    public function change(int $project, int $id, string $action, int $revision, array $input = [], ?array &$errors = [],
        ?string &$notice = null): bool
    {
        $errors = [];
        $notice = null;
        if (!in_array($action, self::ACTIONS, true)) {
            return false;
        }
        $poll = $this->db->table('quorum_polls')->eq('id', $id)->eq('project_id', $project)->findOne();
        if (!$poll) {
            if ($action === 'delete' && $this->allowed($project, 'view')) {
                return true;
            }
            $errors['missing'] = 'This poll was deleted.';
            return false;
        }
        $need = in_array($action, ['schedule', 'task'], true) ? 'schedule' : 'manage';
        if (!$this->allowed($project, $need, $poll)) {
            $errors['form'] = $need === 'schedule'
                ? 'You cannot schedule this poll: it needs its organizer or a project manager who can add tasks here.'
                : 'Only the organizer or a project manager can change this poll.';
            return false;
        }
        $option = is_scalar($input['option'] ?? null) ? (int)$input['option'] : 0;
        switch ($action) {
            case 'edit':
                return $this->edit($poll, $revision, $input, $errors);
            case 'withdraw':
            case 'restore':
                return $this->toggle($poll, $option, $revision, $action === 'withdraw', $errors);
            case 'schedule':
                return $this->schedule($poll, $option, $revision, $errors, $notice);
            case 'task':
                return $this->retask($poll, $revision, $errors);
            case 'reopen':
                if ($poll['status'] === 'open'
                    || $this->claim($poll, $revision, ['status' => 'open', 'final_option_id' => null], ['scheduled', 'cancelled'])) {
                    return true;
                }
                return $this->stale($errors);
            case 'cancel':
                if ($poll['status'] === 'cancelled') {
                    return true;
                }
                if ($poll['status'] !== 'open') {
                    $errors['form'] = 'Reopen the poll before cancelling it.';
                    return false;
                }
                return $this->claim($poll, $revision, ['status' => 'cancelled'], ['open']) || $this->stale($errors);
            case 'delete':
                if ($poll['status'] !== 'cancelled') {
                    $errors['form'] = 'Cancel the poll before deleting it.';
                    return false;
                }
                return $this->run("DELETE FROM quorum_polls WHERE id=? AND project_id=? AND status='cancelled' AND revision=?",
                    [$poll['id'], $project, $revision])->rowCount() === 1 || $this->stale($errors);
        }
        return false;
    }

    private function stale(array &$errors): bool
    {
        $errors['stale'] = self::STALE.' The page shows the saved version.';
        return false;
    }

    /** One guarded update that also bumps the revision: true when this request won it. */
    private function claim(array $poll, int $revision, array $set, array $statuses, string $also = ''): bool
    {
        $columns = implode('', array_map(static fn ($c) => $c.'=?, ', array_keys($set)));
        $in = implode(',', array_fill(0, count($statuses), '?'));
        return $this->run("UPDATE quorum_polls SET {$columns}revision=revision+1
            WHERE id=? AND project_id=? AND revision=? AND status IN ($in)$also",
            [...array_values($set), $poll['id'], $poll['project_id'], $revision, ...$statuses])->rowCount() === 1;
    }

    private function fresh(array $poll): array
    {
        return $this->db->table('quorum_polls')->eq('id', $poll['id'])->findOne() ?: $poll;
    }

    private function edit(array $poll, int $revision, array $input, array &$errors): bool
    {
        if ($poll['status'] !== 'open') {
            $errors['form'] = 'Only open polls can be edited.';
            return false;
        }
        $fields = $this->details($input, $errors);
        $zone = $this->zoneName();
        $new = Slots::parse($input['times'] ?? [], $zone, $this->now(), $errors, [], 0);
        if ($fields === null || $new === null || $errors) {
            return false;
        }
        $existing = [];
        $active = [];
        $withdrawn = [];
        foreach ($this->db->table('quorum_options')->columns('id', 'starts_at', 'withdrawn')->eq('poll_id', $poll['id'])
            ->findAll() as $row) {
            $existing[] = $ts = (int)$row['starts_at'];
            if ((int)$row['withdrawn']) {
                $withdrawn[$ts] = (int)$row['id'];
            } elseif ($ts > $this->now()) {
                $active[] = $ts;
            }
        }
        if ((int)$poll['revision'] !== $revision) {
            // A repeated submit of a form that was already saved.
            if ([$poll['title'], $poll['note'], (int)$poll['length']] === $fields && !array_diff($new, $existing)) {
                return true;
            }
            $errors['stale'] = self::STALE.' Your changes are still in the form. Save again to apply them.';
            return false;
        }
        // Only active future times count toward the limit; adding a withdrawn time again restores it with its answers.
        if (Slots::parse($input['times'] ?? [], $zone, $this->now(), $errors, $active, 0) === null) {
            return false;
        }
        if (count($existing) + count(array_diff($new, array_keys($withdrawn))) > Slots::STORED) {
            $errors['times'] = 'This poll holds too many past and withdrawn times. Start a new poll for more.';
            return false;
        }
        $this->db->startTransaction();
        try {
            [$title, $note, $length] = $fields;
            if (!$this->claim($poll, $revision, ['title' => $title, 'note' => $note, 'length' => $length], ['open'])) {
                $errors['stale'] = self::STALE.' Your changes are still in the form. Save again to apply them.';
                return false;
            }
            foreach ($new as $ts) {
                if (isset($withdrawn[$ts])) {
                    $this->run('UPDATE quorum_options SET withdrawn=0 WHERE id=? AND poll_id=?', [$withdrawn[$ts], $poll['id']]);
                } else {
                    $this->run('INSERT INTO quorum_options (poll_id,starts_at,withdrawn) VALUES (?,?,0)', [$poll['id'], $ts]);
                }
            }
            $this->db->closeTransaction();
            return true;
        } finally {
            $this->db->cancelTransaction();
        }
    }

    /**
     * Withdraws or restores one time. The change claims the poll's revision first, so two forms drawn from the same
     * page apply once, and the limits are counted after the claim, while no other change to this poll can land.
     */
    private function toggle(array $poll, int $option, int $revision, bool $withdraw, array &$errors): bool
    {
        if ($poll['status'] !== 'open') {
            $errors['form'] = 'Only open polls can change their times.';
            return false;
        }
        $row = $this->db->table('quorum_options')->eq('id', $option)->eq('poll_id', $poll['id'])->findOne();
        if (!$row) {
            $errors['missing'] = 'That time is no longer on the poll.';
            return false;
        }
        if ((bool)(int)$row['withdrawn'] === $withdraw) {
            return true;
        }
        $this->db->startTransaction();
        try {
            if (!$this->claim($poll, $revision, [], ['open'])) {
                return $this->stale($errors);
            }
            $count = fn (string $where, array $args = []) => (int)$this->run('SELECT COUNT(*) FROM quorum_options
                WHERE poll_id=? AND withdrawn=0'.$where, [$poll['id'], ...$args])->fetchColumn();
            if ($withdraw && $count(' AND id<>?', [$option]) < 1) {
                $errors['form'] = 'Keep at least one time on the poll.';
                return false;
            }
            if (!$withdraw && (int)$row['starts_at'] > $this->now() && $count(' AND starts_at>?', [$this->now()]) >= Slots::MAX) {
                $errors['form'] = 'A poll can hold up to '.Slots::MAX.' times. Withdraw one before restoring this one.';
                return false;
            }
            $this->run('UPDATE quorum_options SET withdrawn=? WHERE id=? AND poll_id=?', [(int)$withdraw, $option, $poll['id']]);
            $this->db->closeTransaction();
            return true;
        } finally {
            $this->db->cancelTransaction();
        }
    }

    private function schedule(array $poll, int $option, int $revision, array &$errors, ?string &$notice): bool
    {
        if ($poll['status'] === 'scheduled' && (int)$poll['final_option_id'] === $option) {
            return true;
        }
        if ($poll['status'] !== 'open') {
            return $this->stale($errors);
        }
        $time = $this->db->table('quorum_options')->eq('id', $option)->eq('poll_id', $poll['id'])->findOne();
        if (!$time || (int)$time['withdrawn'] || (int)$time['starts_at'] <= $this->now()) {
            $errors['option'] = 'Pick a time that is still open.';
            return false;
        }
        $linked = $this->task($poll);
        $reference = $linked ? null : 'quorum-'.bin2hex(random_bytes(16));
        $set = ['status' => 'scheduled', 'final_option_id' => $option, 'task_ref' => $reference,
            'task_id' => $linked['id'] ?? null];
        if (!$this->claim($poll, $revision, $set, ['open'])) {
            $now = $this->fresh($poll);
            return ($now['status'] === 'scheduled' && (int)$now['final_option_id'] === $option) || $this->stale($errors);
        }
        $poll = $this->fresh($poll);
        if (!$linked) {
            if ($this->createTask($poll, $time, $reference, $problem) === 0) {
                $notice = 'Scheduled. '.$problem;
            }
            return true;
        }
        $notice = match ($this->moveTask($linked['id'], $poll, $time)) {
            'moved' => null,
            'gone' => 'Scheduled. Task #'.$linked['id'].' left this project, so Quorum left it alone. Use Create the task'
                .' to add one here.',
            default => 'Scheduled, but Kanboard did not update task #'.$linked['id'].'. Check its dates.',
        };
        return true;
    }

    /**
     * Creates the task again for a scheduled poll that has none in its project. A reserved reference with no task yet
     * means another request is still creating it, so this one waits instead of reserving a second task.
     */
    private function retask(array $poll, int $revision, array &$errors): bool
    {
        if ($poll['status'] !== 'scheduled') {
            $errors['form'] = 'Schedule a time first.';
            return false;
        }
        if ($task = $this->task($poll)) {
            if (!$poll['task_id']) {
                $this->link($poll, (string)$poll['task_ref'], $task['id']);
            }
            return true;
        }
        if ($poll['task_ref'] !== null) {
            $errors['form'] = self::IN_FLIGHT;
            return false;
        }
        $time = $this->db->table('quorum_options')->eq('id', $poll['final_option_id'])->eq('poll_id', $poll['id'])->findOne();
        $reference = 'quorum-'.bin2hex(random_bytes(16));
        if (!$time || !$this->claim($poll, $revision, ['task_ref' => $reference, 'task_id' => null], ['scheduled'],
            ' AND task_ref IS NULL')) {
            $now = $this->fresh($poll);
            if ($this->task($now) !== null) {
                return true;
            }
            if ($now['task_ref'] !== null) {
                $errors['form'] = self::IN_FLIGHT;
                return false;
            }
            return $this->stale($errors);
        }
        if ($this->createTask($this->fresh($poll), $time, $reference, $problem) > 0) {
            return true;
        }
        $errors['form'] = $problem;
        return false;
    }

    /** Links a task to the poll while the poll still holds the reference it was created under. */
    private function link(array $poll, string $reference, int $task): bool
    {
        return $this->run('UPDATE quorum_polls SET task_id=?, task_ref=NULL WHERE id=? AND task_ref=? AND task_id IS NULL',
            [$task, $poll['id'], $reference])->rowCount() === 1;
    }

    private function taskValues(array $poll, array $time): array
    {
        $start = (int)$time['starts_at'];
        $end = $start + (int)$poll['length'] * 60;
        $zone = (string)$poll['zone'];
        $timeFormat = 'H:i';
        [$day, $from] = Slots::local($start, $zone, $timeFormat);
        [, $to] = Slots::local($end, $zone, $timeFormat);
        $who = ['yes' => [], 'maybe' => []];
        foreach ($this->run('SELECT a.answer,u.username,u.name FROM quorum_answers a JOIN users u ON u.id=a.user_id
            WHERE a.option_id=? ORDER BY u.username', [$time['id']]) as $a) {
            if (isset($who[$a['answer']])) {
                $who[$a['answer']][] = self::markdown(self::name($a));
            }
        }
        $url = $this->helper->url->to('QuorumController', 'show', [
            'plugin' => 'Quorum', 'project_id' => $poll['project_id'], 'poll_id' => $poll['id'],
        ]);
        $description = implode("\n\n", array_filter([
            'Scheduled with Quorum for '.$day.', '.$from.'–'.$to.' ('.$zone.').',
            $who['yes'] ? 'Yes: '.implode(', ', $who['yes']).'.' : '',
            $who['maybe'] ? 'Maybe: '.implode(', ', $who['maybe']).'.' : '',
            '[Open the poll]('.$url.')',
        ]));
        return ['title' => $poll['title'], 'date_started' => $start, 'date_due' => $end, 'description' => $description];
    }

    private static function markdown(string $text): string
    {
        return preg_replace('/([\\\\`*_{}\[\]()#+\-.!|<>~])/', '\\\\$1', $text);
    }

    /**
     * Creates the poll's task after the claim has committed, so listeners never run while Quorum holds a row. Only the
     * ID Kanboard returns and the reserved reference identify the task; nothing else is guessed. Returns the linked
     * task, or 0 with the reason in $problem:
     * - no task found: the reference is released, so Create the task can reserve a new one;
     * - the poll took another reference meanwhile: the new task stays on the board, unlinked, and the reason names it.
     */
    private function createTask(array $poll, array $time, string $reference, ?string &$problem = null): int
    {
        $problem = null;
        $project = (int)$poll['project_id'];
        $release = fn () => $this->run('UPDATE quorum_polls SET task_ref=NULL WHERE id=? AND task_ref=? AND task_id IS NULL',
            [$poll['id'], $reference]);
        $column = $this->column($project);
        if (!$column) {
            $release();
            $problem = self::NOT_CREATED;
            return 0;
        }
        $organizer = (int)$poll['organizer_id'];
        $owner = $organizer && $this->projectPermissionModel->isAssignable($project, $organizer) ? $organizer : $this->me();
        $values = $this->taskValues($poll, $time);
        $before = (int)$this->db->table('tasks')->desc('id')->findOneColumn('id');
        $created = 0;
        $failed = false;
        try {
            $created = (int)$this->taskCreationModel->create($values + [
                'project_id' => $project, 'column_id' => $column, 'owner_id' => $owner, 'reference' => $reference,
            ]);
        } catch (\Throwable $e) {
            $failed = true;
            $this->logger->warning('Quorum task creation interrupted ('.$e::class.')');
        }
        // Count only committed work: discard anything a listener left open.
        $this->db->cancelTransaction();
        $tasks = fn () => $this->db->table('tasks')->eq('project_id', $project);
        $task = $created > $before ? (int)$tasks()->eq('id', $created)->findOneColumn('id') : 0;
        if (!$task) {
            $task = (int)$tasks()->eq('reference', $reference)->asc('id')->findOneColumn('id');
        }
        if (!$task) {
            $release();
            $problem = $failed ? self::UNSURE : self::NOT_CREATED;
            return 0;
        }
        if ($this->link($poll, $reference, $task) || (int)$this->fresh($poll)['task_id'] === $task) {
            return $task;
        }
        $this->logger->warning('Quorum left task #'.$task.' unlinked: its poll changed while it was created');
        $problem = 'Kanboard created task #'.$task.', but this poll was linked to another task meanwhile. Task #'.$task
            .' stays on the board; delete it if it is a duplicate.';
        return 0;
    }

    /**
     * Moves the poll's task to the new time: dates, title and Quorum's own paragraphs of the description, keeping text
     * people added around them. A closed task is opened again, since the meeting is back on.
     *
     * Every read and the write are bound to the poll's project, so a task that left it is never touched: the poll
     * forgets it ('gone'). Quorum writes the row itself under that condition, then sends Kanboard's update and open
     * events, so the activity stream, notifications and automatic actions still see the change.
     *
     * @return string 'moved', 'gone' or 'failed'
     */
    private function moveTask(int $task, array $poll, array $time): string
    {
        $project = (int)$poll['project_id'];
        $read = fn () => $this->db->table('tasks')->eq('id', $task)->eq('project_id', $project)->findOne();
        $original = $read();
        if (!$original) {
            return $this->forget($poll, $task);
        }
        $values = $this->taskValues($poll, $time);
        $values['description'] = self::summarize((string)$original['description'], $values['description'], (int)$poll['id']);
        $values['date_modification'] = time();
        $reopen = !(int)$original['is_active'];
        // Bound, not inlined: PostgreSQL stores is_active as a boolean and takes '1' only as a parameter.
        $set = $values + ($reopen ? ['is_active' => 1, 'date_completed' => 0] : []);
        $columns = implode(', ', array_map(static fn ($c) => $c.'=?', array_keys($set)));
        $written = $this->run("UPDATE tasks SET $columns WHERE id=? AND project_id=?",
            [...array_values($set), $task, $project])->rowCount() > 0;
        if ($written) {
            $this->events($task, [TaskModel::EVENT_CREATE_UPDATE, TaskModel::EVENT_UPDATE], $values, $original);
            if ($reopen) {
                $this->events($task, [TaskModel::EVENT_OPEN]);
            }
        }
        $row = $read();
        if (!$row) {
            return $this->forget($poll, $task);
        }
        return (int)$row['date_started'] === $values['date_started'] && (int)$row['date_due'] === $values['date_due']
            && (int)$row['is_active'] === 1 ? 'moved' : 'failed';
    }

    /** Unlinks a task that is no longer in the poll's project, so Create the task can add one there. */
    private function forget(array $poll, int $task): string
    {
        $this->run('UPDATE quorum_polls SET task_id=NULL WHERE id=? AND task_id=?', [$poll['id'], $task]);
        return 'gone';
    }

    /** Sends Kanboard's task events the way its own models do; a listener fault is logged, never thrown at the user. */
    private function events(int $task, array $names, array $changes = [], array $original = []): void
    {
        try {
            $this->queueManager->push($this->taskEventJob->withParams($task, $names, $changes, [], $original));
        } catch (\Throwable $e) {
            $this->logger->warning('Quorum task event interrupted ('.$e::class.')');
        }
        $this->db->cancelTransaction();
    }

    /**
     * Replaces the paragraphs Quorum wrote for this poll (the time line, the Yes and Maybe lines and the link back) with
     * the new ones. When they were edited by hand and no longer match, the new paragraphs go on top of the text.
     */
    private static function summarize(string $description, string $summary, int $poll): string
    {
        $gap = '(?:\r?\n){2}';
        $pattern = '/Scheduled with Quorum for [^\r\n]*(?:'.$gap.'(?:Yes|Maybe): [^\r\n]*)*'.$gap
            .'\[Open the poll\]\([^)\s]*[?&;]poll_id='.$poll.'(?![0-9])[^)\s]*\)/';
        $replaced = preg_replace_callback($pattern, static fn () => $summary, $description, 1, $count);
        if ($count === 1 && is_string($replaced)) {
            return $replaced;
        }
        return trim($description) === '' ? $summary : $summary."\n\n".ltrim($description, "\r\n");
    }

    /** Switchboard: poll titles in the user's active projects. */
    public function search(string $term, ?string $cursor, int $limit): array
    {
        $projects = $this->projects();
        $term = mb_strtolower(trim($term));
        if (!$projects || $limit < 1 || $term === '' || mb_strlen($term) > 200) {
            return ['entries' => [], 'cursor' => null];
        }
        $limit = min(self::PAGE_SIZE, $limit);
        $offset = ctype_digit($cursor ?? '') ? min((int)$cursor, 100000) : 0;
        $ids = self::ids(array_keys($projects));
        $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $rows = $this->run("SELECT id,title,project_id,status FROM quorum_polls
            WHERE project_id IN ($ids) AND LOWER(title) LIKE ? ESCAPE '!'
            ORDER BY id DESC LIMIT ".($limit + 1)." OFFSET $offset", [$pattern])->fetchAll(PDO::FETCH_ASSOC);
        $labels = ['open' => 'Open poll', 'scheduled' => 'Scheduled', 'cancelled' => 'Cancelled'];
        $entries = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $entries[] = [
                'id' => (int)$row['id'], 'title' => $row['title'], 'icon' => 'calendar-check-o',
                'subline' => $projects[$row['project_id']].' · '.($labels[$row['status']] ?? ''),
                'url' => $this->helper->url->to('QuorumController', 'show', [
                    'plugin' => 'Quorum', 'project_id' => $row['project_id'], 'poll_id' => $row['id'],
                ]),
            ];
        }
        return ['entries' => $entries, 'cursor' => count($rows) > $limit ? (string)($offset + $limit) : null];
    }
}
