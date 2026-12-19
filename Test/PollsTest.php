<?php
namespace Kanboard\Plugin\Quorum\Test;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Security\Role;
use Kanboard\Model\TaskModel;
use Kanboard\Plugin\Quorum\Model\Slots;
use Kanboard\Plugin\Quorum\Plugin;
use KanboardTests\units\Base;

final class PollsTest extends Base
{
    use QuorumHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpQuorum();
    }

    public function testVersionAndRecommendations(): void
    {
        $meta = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true);
        self::assertSame($meta['version'], (new Plugin($this->container))->getPluginVersion());
        self::assertSame(['Harbor', 'Switchboard', 'McpServer'], array_column($meta['recommends'], 'plugin'));
        self::assertSame(['2.8.0', '1.4.0', '0.7.0'], array_column($meta['recommends'], 'min_version'));
        self::assertSame([], $meta['requires']);
    }

    public function testTimesAreReadInTheOrganizerZone(): void
    {
        $errors = [];
        $rows = [['date' => '2031-03-06', 'time' => '19:00'], ['date' => '', 'time' => ''],
            ['date' => '2031-03-04', 'time' => '18:00']];
        self::assertSame([1930410000, 1930586400], Slots::parse($rows, 'Europe/Berlin', self::NOW, $errors));
        self::assertSame([], $errors);

        $cases = [
            'gap' => [['date' => '2031-03-30', 'time' => '02:30'], 'time.0', 'clocks change'],
            'past' => [['date' => '2031-03-01', 'time' => '12:59'], 'time.0', 'future'],
            'half' => [['date' => '2031-03-04', 'time' => ''], 'time.0', 'both'],
            'fake' => [['date' => '2031-02-30', 'time' => '10:00'], 'time.0', 'real date'],
            'hour' => [['date' => '2031-03-04', 'time' => '25:00'], 'time.0', 'real date'],
            'type' => [['date' => ['x'], 'time' => '10:00'], 'time.0', 'both'],
        ];
        foreach ($cases as $name => [$row, $key, $text]) {
            $errors = [];
            self::assertNull(Slots::parse([$row], 'Europe/Berlin', self::NOW, $errors), $name);
            self::assertStringContainsString($text, $errors[$key] ?? '', $name);
        }
        $errors = [];
        self::assertNull(Slots::parse([$rows[0], $rows[0]], 'Europe/Berlin', self::NOW, $errors));
        self::assertStringContainsString('twice', $errors['time.1']);
        $errors = [];
        self::assertNull(Slots::parse([], 'Europe/Berlin', self::NOW, $errors));
        self::assertStringContainsString('at least one', $errors['times']);
        $errors = [];
        $many = array_map(static fn ($h) => ['date' => '2031-04-01', 'time' => sprintf('%02d:00', $h)], range(6, 18));
        self::assertNull(Slots::parse($many, 'Europe/Berlin', self::NOW, $errors));
        self::assertStringContainsString('up to 12', $errors['times']);
        $errors = [];
        self::assertNull(Slots::parse('nope', 'Europe/Berlin', self::NOW, $errors));
        // The ambiguous hour when clocks go back takes its first occurrence.
        $errors = [];
        self::assertSame([(new \DateTimeImmutable('2031-10-26 00:30 UTC'))->getTimestamp()],
            Slots::parse([['date' => '2031-10-26', 'time' => '02:30']], 'Europe/Berlin', self::NOW, $errors));
        // The same wall clock in New York is another instant.
        self::assertSame([1930431600], Slots::parse([['date' => '2031-03-04', 'time' => '18:00']], 'America/New_York', self::NOW, $errors));
    }

    public function testCreateOnceAndRejectBadInput(): void
    {
        $key = str_repeat('ab', 16);
        $id = $this->poll(['key' => $key]);
        $errors = [];
        $duplicate = false;
        self::assertSame($id, $this->polls->create($this->p, ['title' => 'Other', 'length' => '60', 'key' => $key,
            'times' => [['date' => '2031-05-01', 'time' => '10:00']]], $errors, $duplicate));
        self::assertTrue($duplicate);
        self::assertSame(1, $this->container['db']->table('quorum_polls')->count());
        self::assertSame(3, $this->container['db']->table('quorum_options')->count());
        $row = $this->row($id);
        self::assertSame('Seed swap planning', $row['title']);
        self::assertSame('Europe/Berlin', $row['zone']);
        self::assertSame($this->lead, (int)$row['organizer_id']);
        self::assertSame('open', $row['status']);

        $good = ['title' => 'Ok', 'length' => '60', 'key' => bin2hex(random_bytes(16)),
            'times' => [['date' => '2031-05-01', 'time' => '10:00']]];
        $cases = [
            'title' => ['title' => '  '],
            'long' => ['title' => str_repeat('a', 201)],
            'note' => ['note' => str_repeat('n', 2001)],
            'length' => ['length' => '50'],
            'key' => ['key' => 'short'],
            'times' => ['times' => []],
            'form' => ['title' => "Bad\0byte"],
        ];
        foreach ($cases as $field => $change) {
            $errors = [];
            self::assertSame(0, $this->polls->create($this->p, $change + $good, $errors), $field);
            self::assertArrayHasKey($field === 'long' ? 'title' : $field, $errors, $field);
        }
        self::assertSame(1, $this->container['db']->table('quorum_polls')->count());
    }

    public function testRolesDecideWhoAnswersCreatesAndManages(): void
    {
        $poll = $this->poll();
        $viewer = $this->user('viewer', Role::PROJECT_VIEWER);
        self::assertTrue($this->polls->allowed($this->p, 'view'));
        self::assertTrue($this->polls->allowed($this->p, 'answer'));
        self::assertFalse($this->polls->allowed($this->p, 'create'));
        self::assertFalse($this->polls->allowed($this->p, 'manage', $this->row($poll)));
        self::assertSame(0, $this->polls->create($this->p, ['title' => 'x'], $errors));

        $this->container['projectRoleModel']->create($this->p, 'Helper');
        $helper = $this->user('helper', 'Helper');
        self::assertTrue($this->polls->allowed($this->p, 'answer'));
        self::assertFalse($this->polls->allowed($this->p, 'create'));

        $member = $this->user('member', Role::PROJECT_MEMBER);
        self::assertTrue($this->polls->allowed($this->p, 'create'));
        self::assertFalse($this->polls->allowed($this->p, 'manage', $this->row($poll)));
        self::assertFalse($this->act($poll, 'cancel'));
        $own = $this->poll();
        self::assertTrue($this->polls->allowed($this->p, 'manage', $this->row($own)));
        self::assertTrue($this->polls->allowed($this->p, 'schedule', $this->row($own)));
        // Demoted to viewer, the organizer keeps answering but loses control.
        $this->container['projectUserRoleModel']->changeUserRole($this->p, $member, Role::PROJECT_VIEWER);
        $this->as($member);
        self::assertFalse($this->polls->allowed($this->p, 'manage', $this->row($own)));
        self::assertTrue($this->polls->allowed($this->p, 'answer'));

        // A manager runs everyone's polls; a group role counts like a direct one.
        $group = $this->container['groupModel']->create('Organisers');
        $boss = $this->user('boss');
        $this->container['groupMemberModel']->addUser($group, $boss);
        $this->container['projectGroupRoleModel']->addGroup($this->p, $group, Role::PROJECT_MANAGER);
        $this->as($boss);
        self::assertTrue($this->polls->allowed($this->p, 'manage', $this->row($own)));
        self::assertNotNull($this->polls->poll($this->p, $own));

        // No role, or an inactive project or account, sees nothing. Administrators need a role too.
        foreach (['stranger' => $this->user('stranger'), 'admin' => 1] as $name => $id) {
            $this->as($id);
            self::assertFalse($this->polls->allowed($this->p, 'view'), $name);
            self::assertNull($this->polls->poll($this->p, $poll), $name);
            self::assertSame([], $this->polls->page($this->p), $name);
            self::assertFalse($this->polls->answer($this->p, $poll, $this->options($poll)[0], 'yes'), $name);
        }
        $this->as($viewer);
        $this->container['projectModel']->disable($this->p);
        self::assertFalse($this->polls->allowed($this->p, 'view'));
        $this->container['projectModel']->enable($this->p);
        $this->container['userModel']->disable($viewer);
        $this->as($viewer);
        self::assertFalse($this->polls->allowed($this->p, 'view'));
        unset($helper);
    }

    public function testAnswersAreUpsertedAndLockedOutsideOpenTimes(): void
    {
        $poll = $this->poll();
        [$a, $b, $c] = $this->options($poll);
        $viewer = $this->user('viewer', Role::PROJECT_VIEWER, 'America/New_York');
        self::assertTrue($this->polls->answer($this->p, $poll, $a, 'yes'));
        self::assertTrue($this->polls->answer($this->p, $poll, $a, 'yes'));
        self::assertTrue($this->polls->answer($this->p, $poll, $a, 'maybe'));
        self::assertSame(1, $this->container['db']->table('quorum_answers')->count());
        self::assertSame(['maybe'], $this->container['db']->table('quorum_answers')->findAllByColumn('answer'));
        $error = null;
        self::assertFalse($this->polls->answer($this->p, $poll, $a, 'perhaps', $error));
        // An option id from another poll, or a poll id from another project, is refused.
        $other = $this->container['projectModel']->create(['name' => 'Elsewhere']);
        $this->container['projectUserRoleModel']->addUser($other, $viewer, Role::PROJECT_MEMBER);
        $this->as($viewer);
        $foreign = $this->poll([], $other);
        self::assertFalse($this->polls->answer($this->p, $poll, $this->options($foreign)[0], 'yes'));
        self::assertFalse($this->polls->answer($this->p, $foreign, $this->options($foreign)[0], 'yes'));
        // Past times take no answers.
        $this->polls->now = 1930410000 + 1;
        self::assertFalse($this->polls->answer($this->p, $poll, $a, 'yes', $error));
        self::assertStringContainsString('passed', $error);
        $this->polls->now = self::NOW;
        // Withdrawn times and closed polls are locked.
        $this->as($this->lead);
        self::assertTrue($this->act($poll, 'withdraw', ['option' => $b]));
        $this->as($viewer);
        self::assertFalse($this->polls->answer($this->p, $poll, $b, 'yes', $error));
        $this->as($this->lead);
        self::assertTrue($this->act($poll, 'cancel'));
        $this->as($viewer);
        self::assertFalse($this->polls->answer($this->p, $poll, $c, 'yes', $error));
        self::assertStringContainsString('cancelled', $error);
        self::assertSame(1, $this->container['db']->table('quorum_answers')->eq('option_id', $a)->count());
    }

    public function testSummaryRanksTimesAndListsWhoHasNotAnswered(): void
    {
        $poll = $this->poll();
        [$a, $b, $c] = $this->options($poll);
        $votes = ['ann' => ['yes', 'yes', 'no'], 'ben' => ['no', 'maybe', 'yes'], 'cy' => ['no', 'yes', 'maybe']];
        foreach ($votes as $name => $answers) {
            $this->user($name, Role::PROJECT_MEMBER);
            foreach ([$a, $b, $c] as $i => $option) {
                self::assertTrue($this->polls->answer($this->p, $poll, $option, $answers[$i]));
            }
        }
        $quiet = $this->user('quiet', Role::PROJECT_VIEWER);
        $gone = $this->user('gone', Role::PROJECT_MEMBER);
        $this->container['userModel']->disable($gone);
        $group = $this->container['groupModel']->create('Neighbours');
        $this->container['groupMemberModel']->addUser($group, $this->user('grouped'));
        $this->container['projectGroupRoleModel']->addGroup($this->p, $group, Role::PROJECT_VIEWER);
        $this->as($quiet);
        $view = $this->polls->poll($this->p, $poll);
        self::assertSame($b, $view['best']);
        self::assertSame(['yes' => 2, 'maybe' => 1, 'no' => 0], array_intersect_key($view['options'][$b], array_flip(Slots::ANSWERS)));
        self::assertSame(['Grouped Example', 'Lead Example', 'Quiet Example'], array_values($view['pending']));
        self::assertSame([], $view['mine']);
        self::assertSame(1930410000 + 5400, $view['options'][$a]['ends_at']);
        // A tie on yes plus maybe goes to more yes, then the earlier time.
        $this->as($this->lead);
        self::assertTrue($this->act($poll, 'withdraw', ['option' => $b]));
        $view = $this->polls->poll($this->p, $poll);
        self::assertSame($c, $view['best']);
        self::assertTrue($view['options'][$b]['withdrawn']);
        self::assertSame(Slots::best([
            ['id' => 1, 'starts_at' => 20, 'yes' => 1, 'maybe' => 1, 'withdrawn' => false, 'past' => false],
            ['id' => 2, 'starts_at' => 10, 'yes' => 1, 'maybe' => 1, 'withdrawn' => false, 'past' => false],
            ['id' => 3, 'starts_at' => 5, 'yes' => 3, 'maybe' => 0, 'withdrawn' => false, 'past' => true],
        ]), 2);
        self::assertNull(Slots::best([]));
    }

    public function testScheduleCreatesOneDatedTaskAndLocksAnswers(): void
    {
        $poll = $this->poll();
        [$a, $b] = $this->options($poll);
        $ann = $this->user('ann', Role::PROJECT_MEMBER);
        self::assertTrue($this->polls->answer($this->p, $poll, $b, 'yes'));
        $this->as($this->lead);
        $revision = $this->revision($poll);
        self::assertTrue($this->act($poll, 'schedule', ['option' => $b], $revision, $errors, $notice));
        self::assertNull($notice);
        $tasks = $this->tasks();
        self::assertCount(1, $tasks);
        $task = $tasks[0];
        self::assertSame('Seed swap planning', $task['title']);
        self::assertSame(1930498200, (int)$task['date_started']);
        self::assertSame(1930498200 + 5400, (int)$task['date_due']);
        self::assertSame($this->lead, (int)$task['owner_id']);
        self::assertSame((int)$this->container['columnModel']->getFirstColumnId($this->p), (int)$task['column_id']);
        self::assertStringContainsString('Ann Example', $task['description']);
        self::assertStringContainsString('Wed 5 Mar 2031, 18:30', $task['description']);
        $row = $this->row($poll);
        self::assertSame(['scheduled', $b, (int)$task['id']], [$row['status'], (int)$row['final_option_id'], (int)$row['task_id']]);
        // A double click, or the same choice from a stale page, adds nothing. Another choice is refused.
        self::assertTrue($this->act($poll, 'schedule', ['option' => $b], $revision));
        self::assertFalse($this->act($poll, 'schedule', ['option' => $a], $revision, $errors));
        self::assertArrayHasKey('stale', $errors);
        self::assertCount(1, $this->tasks());
        $this->as($ann);
        $error = null;
        self::assertFalse($this->polls->answer($this->p, $poll, $a, 'yes', $error));
        self::assertStringContainsString('scheduled', $error);
        self::assertSame((int)$task['id'], $this->polls->poll($this->p, $poll)['task']['id']);
        // Past or withdrawn times cannot be scheduled.
        $this->as($this->lead);
        $next = $this->poll();
        $this->polls->now = 1930410000 + 60;
        self::assertFalse($this->act($next, 'schedule', ['option' => $this->options($next)[0]]));
        $this->polls->now = self::NOW;
        self::assertTrue($this->act($next, 'withdraw', ['option' => $this->options($next)[1]]));
        self::assertFalse($this->act($next, 'schedule', ['option' => $this->options($next)[1]]));
        self::assertCount(1, $this->tasks());
    }

    public function testAssigneeFallsBackWhenTheOrganizerCannotBeAssigned(): void
    {
        $member = $this->user('member', Role::PROJECT_MEMBER);
        $poll = $this->poll();
        $this->container['projectUserRoleModel']->changeUserRole($this->p, $member, Role::PROJECT_VIEWER);
        $this->as($this->lead);
        self::assertTrue($this->act($poll, 'schedule', ['option' => $this->options($poll)[0]]));
        self::assertSame($this->lead, (int)$this->tasks()[0]['owner_id']);
    }

    public function testReopenKeepsAnswersAndReschedulingMovesTheSameTask(): void
    {
        $poll = $this->poll();
        [$a, $b] = $this->options($poll);
        $this->user('ann', Role::PROJECT_MEMBER);
        self::assertTrue($this->polls->answer($this->p, $poll, $a, 'maybe'));
        $this->as($this->lead);
        self::assertTrue($this->act($poll, 'schedule', ['option' => $a]));
        $task = (int)$this->tasks()[0]['id'];
        $revision = $this->revision($poll);
        self::assertTrue($this->act($poll, 'reopen', [], $revision));
        self::assertTrue($this->act($poll, 'reopen', [], $revision));
        self::assertSame('open', $this->row($poll)['status']);
        self::assertSame(1, $this->container['db']->table('quorum_answers')->count());
        self::assertTrue($this->polls->answer($this->p, $poll, $b, 'yes'));
        self::assertTrue($this->act($poll, 'edit', ['title' => 'Seed swap', 'note' => '', 'length' => '60', 'times' => []]));
        self::assertTrue($this->act($poll, 'schedule', ['option' => $b]));
        $tasks = $this->tasks();
        self::assertCount(1, $tasks);
        self::assertSame($task, (int)$tasks[0]['id']);
        self::assertSame('Seed swap', $tasks[0]['title']);
        self::assertSame(1930498200, (int)$tasks[0]['date_started']);
        self::assertSame(1930498200 + 3600, (int)$tasks[0]['date_due']);
    }

    public function testDeletedOrMovedTaskIsReplacedOnlyOnRequest(): void
    {
        $poll = $this->poll();
        [$a] = $this->options($poll);
        self::assertTrue($this->act($poll, 'schedule', ['option' => $a]));
        $first = (int)$this->tasks()[0]['id'];
        $this->container['taskModel']->remove($first);
        self::assertNull($this->row($poll)['task_id']);
        self::assertNull($this->polls->poll($this->p, $poll)['task']);
        $revision = $this->revision($poll);
        self::assertTrue($this->act($poll, 'task', [], $revision));
        self::assertTrue($this->act($poll, 'task', [], $revision));
        self::assertCount(1, $this->tasks());
        $second = (int)$this->tasks()[0]['id'];
        self::assertSame($second, (int)$this->row($poll)['task_id']);

        // Moved to another project, the task is no longer this poll's: not shown, not changed.
        $other = $this->container['projectModel']->create(['name' => 'Other']);
        $this->container['db']->table('tasks')->eq('id', $second)->update(['project_id' => $other]);
        self::assertNull($this->polls->poll($this->p, $poll)['task']);
        self::assertTrue($this->act($poll, 'reopen'));
        self::assertTrue($this->act($poll, 'schedule', ['option' => $this->options($poll)[2]]));
        $tasks = $this->tasks();
        self::assertCount(2, $tasks);
        self::assertSame(1930410000, (int)$tasks[0]['date_started']);
        self::assertSame($this->p, (int)$tasks[1]['project_id']);
    }

    public function testReschedulingRewritesOnlyQuorumsTextAndReopensTheTask(): void
    {
        $poll = $this->poll();
        [$a, $b, $c] = $this->options($poll);
        self::assertTrue($this->polls->answer($this->p, $poll, $a, 'yes'));
        self::assertTrue($this->act($poll, 'schedule', ['option' => $a]));
        $task = (int)$this->row($poll)['task_id'];
        $generated = $this->tasks()[0]['description'];
        self::assertStringContainsString('Tue 4 Mar 2031, 18:00–19:30', $generated);
        self::assertStringContainsString('Yes: Lead Example.', $generated);
        // People add their own text around it; a browser form posts CRLF line endings.
        $this->container['taskModificationModel']->update(['id' => $task,
            'description' => "Agenda first.\r\n\r\n".str_replace("\n", "\r\n", $generated)."\r\n\r\nBring the seed tins."]);
        $this->container['taskStatusModel']->close($task);
        self::assertTrue($this->act($poll, 'reopen'));
        // Kanboard's own listeners (activity, notifications, actions) hear the change as an update and a reopen.
        $heard = [];
        foreach ([TaskModel::EVENT_UPDATE, TaskModel::EVENT_OPEN] as $event) {
            $this->container['dispatcher']->addListener($event, function ($e) use (&$heard, $event) {
                $heard[] = [$event, (int)$e['task_id'], $e['task']['title'] ?? null];
            });
        }
        self::assertTrue($this->act($poll, 'schedule', ['option' => $b], null, $errors, $notice));
        self::assertNull($notice);
        self::assertSame([[TaskModel::EVENT_UPDATE, $task, 'Seed swap planning'], [TaskModel::EVENT_OPEN, $task, 'Seed swap planning']],
            $heard);
        $row = $this->tasks()[0];
        self::assertSame(1, (int)$row['is_active'], 'a closed task reopens when the poll is rescheduled');
        self::assertStringStartsWith('Agenda first.', $row['description']);
        self::assertStringEndsWith('Bring the seed tins.', $row['description']);
        self::assertStringContainsString('Scheduled with Quorum for Wed 5 Mar 2031, 18:30–20:00', $row['description']);
        self::assertStringNotContainsString('4 Mar', $row['description']);
        self::assertStringNotContainsString('Yes: Lead Example.', $row['description']);
        self::assertSame(1, substr_count($row['description'], 'Scheduled with Quorum'));

        // A Quorum paragraph rewritten by hand is kept; the new one goes on top.
        $this->container['taskModificationModel']->update(['id' => $task, 'description' => 'My own notes only.']);
        self::assertTrue($this->act($poll, 'reopen'));
        self::assertTrue($this->act($poll, 'schedule', ['option' => $c]));
        $description = $this->tasks()[0]['description'];
        self::assertStringStartsWith('Scheduled with Quorum for Thu 6 Mar 2031, 19:00–20:30', $description);
        self::assertStringEndsWith("\n\nMy own notes only.", $description);
        self::assertCount(1, $this->tasks());
    }

    public function testACopyOfADeletedTaskIsNeverAdopted(): void
    {
        $poll = $this->poll();
        [$a, $b] = $this->options($poll);
        self::assertTrue($this->act($poll, 'schedule', ['option' => $a]));
        $original = (int)$this->row($poll)['task_id'];
        $copy = (int)$this->container['taskDuplicationModel']->duplicate($original);
        $tasks = array_column($this->tasks(), null, 'id');
        self::assertSame($tasks[$original]['reference'], $tasks[$copy]['reference'], 'Kanboard copies the reference');
        $copyStart = (int)$tasks[$copy]['date_started'];
        $this->container['taskModel']->remove($original);
        self::assertSame('scheduled', $this->row($poll)['status']);
        self::assertNull($this->polls->poll($this->p, $poll)['task']);
        self::assertNull($this->api->getAvailabilitySummary($poll)['task_id']);
        self::assertTrue($this->act($poll, 'task'));
        $replacement = (int)$this->row($poll)['task_id'];
        self::assertNotContains($replacement, [0, $copy]);
        self::assertTrue($this->act($poll, 'reopen'));
        self::assertTrue($this->act($poll, 'schedule', ['option' => $b]));
        $tasks = array_column($this->tasks(), null, 'id');
        self::assertCount(2, $tasks);
        self::assertSame($copyStart, (int)$tasks[$copy]['date_started']);
        self::assertSame(1930498200, (int)$tasks[$replacement]['date_started']);
    }

    public function testListenerFaultsNeverYieldASecondTask(): void
    {
        $hook = $this->container['hook'];
        // 1. Refused before saving: the poll is scheduled, the task can be created later, once.
        $once = true;
        $hook->on('model:task:creation:prepare', function () use (&$once) {
            if ($once) {
                $once = false;
                throw new \RuntimeException('Refused before saving');
            }
        });
        $poll = $this->poll();
        self::assertTrue($this->act($poll, 'schedule', ['option' => $this->options($poll)[0]], null, $errors, $notice));
        self::assertNotNull($notice);
        self::assertSame('scheduled', $this->row($poll)['status']);
        self::assertCount(0, $this->tasks());
        self::assertTrue($this->act($poll, 'task'));
        self::assertCount(1, $this->tasks());
    }

    public function testRewrittenReferenceThenThrowLeavesThePollUnlinked(): void
    {
        $this->container['hook']->on('model:task:creation:prepare', function (array &$values) {
            $values['reference'] = 'rewritten';
        });
        $this->container['hook']->on('model:task:creation:aftersave', function () {
            throw new \RuntimeException('Interrupted after save');
        });
        $poll = $this->poll();
        self::assertTrue($this->act($poll, 'schedule', ['option' => $this->options($poll)[0]], null, $errors, $notice));
        // Neither the returned ID nor the reference identifies the saved task, so Quorum links nothing and says so.
        self::assertStringContainsString('Check the board', (string)$notice);
        self::assertCount(1, $this->tasks());
        $row = $this->row($poll);
        self::assertSame(['scheduled', null, null], [$row['status'], $row['task_id'], $row['task_ref']]);
    }

    public function testRewrittenReferenceIsLinkedByTheReturnedId(): void
    {
        $this->container['hook']->on('model:task:creation:prepare', function (array &$values) {
            $values['reference'] = 'rewritten';
        });
        $poll = $this->poll();
        self::assertTrue($this->act($poll, 'schedule', ['option' => $this->options($poll)[0]], null, $errors, $notice));
        self::assertNull($notice);
        self::assertSame((int)$this->tasks()[0]['id'], (int)$this->row($poll)['task_id']);
    }

    public function testStaleRevisionsAreRefusedByEveryClaim(): void
    {
        $poll = $this->poll();
        $old = $this->revision($poll);
        self::assertTrue($this->act($poll, 'edit', ['title' => 'Renamed', 'note' => '', 'length' => '60', 'times' => []]));
        foreach (['cancel', 'schedule'] as $action) {
            self::assertFalse($this->act($poll, $action, ['option' => $this->options($poll)[0]], $old, $errors), $action);
            self::assertArrayHasKey('stale', $errors, $action);
        }
        self::assertSame('open', $this->row($poll)['status']);
        self::assertTrue($this->act($poll, 'cancel'));
        $cancelled = $this->revision($poll);
        self::assertTrue($this->act($poll, 'reopen', [], $cancelled));
        self::assertTrue($this->act($poll, 'cancel'));
        self::assertFalse($this->act($poll, 'delete', [], $cancelled, $errors));
        self::assertFalse($this->act($poll, 'reopen', [], $old, $errors));
        self::assertSame('cancelled', $this->row($poll)['status']);
        self::assertTrue($this->act($poll, 'reopen'));
        self::assertTrue($this->act($poll, 'schedule', ['option' => $this->options($poll)[0]]));
        $scheduled = $this->revision($poll);
        self::assertTrue($this->act($poll, 'reopen'));
        self::assertTrue($this->act($poll, 'schedule', ['option' => $this->options($poll)[1]]));
        self::assertFalse($this->act($poll, 'reopen', [], $scheduled, $errors));
        self::assertSame('scheduled', $this->row($poll)['status']);
    }

    public function testListenerRollbackLeavesNoTaskAndARetryWorks(): void
    {
        $once = true;
        $db = $this->container['db'];
        $this->container['hook']->on('model:task:creation:prepare', function () use (&$once, $db) {
            if ($once) {
                $db->startTransaction();
            }
        });
        $this->container['hook']->on('model:task:creation:aftersave', function () use (&$once, $db) {
            if ($once) {
                $once = false;
                $db->cancelTransaction();
            }
        });
        $poll = $this->poll();
        self::assertTrue($this->act($poll, 'schedule', ['option' => $this->options($poll)[0]], null, $errors, $notice));
        self::assertNotNull($notice);
        self::assertCount(0, $this->tasks());
        self::assertSame('scheduled', $this->row($poll)['status']);
        self::assertTrue($this->act($poll, 'task'));
        self::assertCount(1, $this->tasks());
    }

    public function testListenerThatCommitsThenThrowsIsLinked(): void
    {
        $db = $this->container['db'];
        $this->container['hook']->on('model:task:creation:aftersave', function () use ($db) {
            $db->closeTransaction();
            throw new \RuntimeException('Interrupted after commit');
        });
        $poll = $this->poll();
        self::assertTrue($this->act($poll, 'schedule', ['option' => $this->options($poll)[0]]));
        self::assertSame((int)$this->tasks()[0]['id'], (int)$this->row($poll)['task_id']);
        self::assertTrue($this->act($poll, 'task'));
        self::assertCount(1, $this->tasks());
    }

    public function testRescheduleLeavesATaskMovedOutOfTheProjectBeforeTheWrite(): void
    {
        $poll = $this->poll();
        [$a, $b] = $this->options($poll);
        self::assertTrue($this->act($poll, 'schedule', ['option' => $a]));
        $task = (int)$this->row($poll)['task_id'];
        $this->container['taskStatusModel']->close($task);
        self::assertTrue($this->act($poll, 'reopen'));
        // A project where the scheduler has no role.
        $other = $this->container['projectModel']->create(['name' => 'Elsewhere', 'is_private' => 1]);
        $read = fn () => $this->container['db']->table('tasks')->eq('id', $task)->findOne();
        $before = $read();
        // The task moves to that project after Quorum has selected it and before its write.
        $this->race(self::TASK_UPDATE, static fn () => ["UPDATE tasks SET project_id=$other WHERE id=$task"]);
        self::assertTrue($this->act($poll, 'schedule', ['option' => $b], null, $errors, $notice));
        self::assertTrue($this->raced());
        $after = $read();
        self::assertSame($other, (int)$after['project_id']);
        foreach (['title', 'description', 'date_started', 'date_due', 'is_active', 'date_completed', 'date_modification'] as $field) {
            self::assertSame($before[$field], $after[$field], "Quorum changed $field of a task in another project");
        }
        self::assertStringContainsString('#'.$task, (string)$notice);
        self::assertStringContainsString('left this project', (string)$notice);
        // The poll stays scheduled with no task, and Create the task adds one in its own project.
        $row = $this->row($poll);
        self::assertSame(['scheduled', $b, null, null],
            [$row['status'], (int)$row['final_option_id'], $row['task_id'], $row['task_ref']]);
        self::assertNull($this->polls->poll($this->p, $poll)['task']);
        self::assertTrue($this->act($poll, 'task'));
        $new = $this->container['db']->table('tasks')->eq('id', (int)$this->row($poll)['task_id'])->findOne();
        self::assertNotSame($task, (int)$new['id']);
        self::assertSame([$this->p, 1930498200], [(int)$new['project_id'], (int)$new['date_started']]);
        self::assertSame($before['date_started'], $read()['date_started']);
    }

    public function testScheduleAndCreateTaskAtOnceMakeOneTask(): void
    {
        $poll = $this->poll();
        [$a] = $this->options($poll);
        $retry = null;
        $retryErrors = [];
        // Create the task is pressed in another tab while the schedule's own task is being saved.
        $this->race(self::TASK_INSERT, function () use ($poll, &$retry, &$retryErrors) {
            $retry = $this->act($poll, 'task', [], null, $retryErrors);
            return [];
        });
        self::assertTrue($this->act($poll, 'schedule', ['option' => $a], null, $errors, $notice));
        self::assertTrue($this->raced());
        $tasks = $this->tasks();
        self::assertCount(1, $tasks, 'the schedule and the retry each created a task');
        self::assertNull($notice);
        self::assertFalse($retry);
        self::assertStringContainsString('still creating', $retryErrors['form'] ?? '');
        self::assertSame((int)$tasks[0]['id'], (int)$this->row($poll)['task_id']);
        // Once linked, pressing it again changes nothing.
        self::assertTrue($this->act($poll, 'task'));
        self::assertCount(1, $this->tasks());

        // A creation cut off before it linked anything keeps Create the task waiting; Reopen and Schedule reserve anew.
        $next = $this->poll();
        self::assertTrue($this->act($next, 'schedule', ['option' => $this->options($next)[0]]));
        $this->container['taskModel']->remove((int)$this->row($next)['task_id']);
        $this->container['db']->table('quorum_polls')->eq('id', $next)->update(['task_ref' => 'quorum-cut-off']);
        self::assertFalse($this->act($next, 'task', [], null, $errors));
        self::assertStringContainsString('still creating', $errors['form']);
        self::assertTrue($this->act($next, 'reopen'));
        self::assertTrue($this->act($next, 'schedule', ['option' => $this->options($next)[1]], null, $errors, $notice));
        self::assertNull($notice);
        self::assertSame(1930498200, (int)$this->container['db']->table('tasks')->eq('id', (int)$this->row($next)['task_id'])
            ->findOneColumn('date_started'));
    }

    public function testATaskThatLostItsLinkIsReported(): void
    {
        $poll = $this->poll();
        [$a, $b] = $this->options($poll);
        // While this schedule's task is being saved, another tab reopens the poll and schedules another time.
        $this->race(self::TASK_INSERT, function () use ($poll, $b) {
            self::assertTrue($this->act($poll, 'reopen'));
            self::assertTrue($this->act($poll, 'schedule', ['option' => $b]));
            return [];
        });
        self::assertTrue($this->act($poll, 'schedule', ['option' => $a], null, $errors, $notice));
        self::assertTrue($this->raced());
        $tasks = array_column($this->tasks(), null, 'id');
        self::assertCount(2, $tasks);
        $linked = (int)$this->row($poll)['task_id'];
        self::assertSame(1930498200, (int)$tasks[$linked]['date_started']);
        $unlinked = (int)current(array_diff(array_keys($tasks), [$linked]));
        self::assertStringContainsString('task #'.$unlinked, (string)$notice);
    }

    public function testThrownCreationNeverAdoptsAnotherTaskWithTheSameTitle(): void
    {
        $tasks = $this->container['taskCreationModel'];
        $column = (int)$this->container['columnModel']->getFirstColumnId($this->p);
        $project = $this->p;
        $lead = $this->lead;
        $unrelated = 0;
        $this->container['hook']->on('model:task:creation:prepare', function (array &$values) use (&$unrelated, $tasks, $column, $project, $lead) {
            if ($unrelated !== 0 || !str_starts_with((string)($values['reference'] ?? ''), 'quorum-')) {
                return;
            }
            // The same person saves an unrelated task with the same title in another tab; then this creation fails.
            $unrelated = -1;
            $unrelated = (int)$tasks->create(['title' => 'Seed swap planning', 'project_id' => $project,
                'column_id' => $column, 'creator_id' => $lead, 'owner_id' => $lead]);
            throw new \RuntimeException('Refused before saving');
        });
        $poll = $this->poll();
        self::assertTrue($this->act($poll, 'schedule', ['option' => $this->options($poll)[0]], null, $errors, $notice));
        self::assertGreaterThan(0, $unrelated);
        $row = $this->row($poll);
        self::assertNotSame($unrelated, (int)$row['task_id'], 'Quorum adopted an unrelated task with the same title');
        self::assertSame([null, null], [$row['task_id'], $row['task_ref']]);
        self::assertStringContainsString('Check the board', (string)$notice);
        self::assertCount(1, $this->tasks());
        // The poll can still get its own task.
        self::assertTrue($this->act($poll, 'task'));
        self::assertNotContains((int)$this->row($poll)['task_id'], [0, $unrelated]);
        self::assertCount(2, $this->tasks());
    }

    public function testWithdrawKeepsAnswersAndUndoRestores(): void
    {
        $poll = $this->poll();
        [$a, $b, $c] = $this->options($poll);
        self::assertTrue($this->polls->answer($this->p, $poll, $b, 'yes'));
        $revision = $this->revision($poll);
        self::assertTrue($this->act($poll, 'withdraw', ['option' => $b], $revision));
        self::assertTrue($this->act($poll, 'withdraw', ['option' => $b], $revision));
        self::assertSame($revision + 1, $this->revision($poll), 'one claim; the repeat changes nothing');
        self::assertSame(1, $this->container['db']->table('quorum_answers')->count());
        self::assertTrue($this->act($poll, 'withdraw', ['option' => $a]));
        self::assertFalse($this->act($poll, 'withdraw', ['option' => $c], null, $errors));
        self::assertStringContainsString('at least one', $errors['form']);
        self::assertTrue($this->act($poll, 'restore', ['option' => $b]));
        self::assertFalse($this->polls->poll($this->p, $poll)['options'][$b]['withdrawn']);
        self::assertSame('yes', $this->polls->poll($this->p, $poll)['mine'][$b]);
        self::assertFalse($this->act($poll, 'withdraw', ['option' => 999]));
    }

    public function testOnlyActiveFutureTimesCountAndAWithdrawnTimeComesBack(): void
    {
        $times = array_map(static fn ($h) => ['date' => '2031-04-01', 'time' => sprintf('%02d:00', $h)], range(6, 17));
        $edit = ['title' => 'Plot rota', 'note' => '', 'length' => '60'];
        $add = static fn (string ...$at) => $edit + ['times' => array_map(static fn ($t) => ['date' => substr($t, 0, 10),
            'time' => substr($t, 11)], $at)];

        $poll = $this->poll(['times' => $times]);
        $ids = $this->options($poll);
        self::assertTrue($this->polls->answer($this->p, $poll, $ids[1], 'yes'));
        foreach (array_slice($ids, 1) as $o) {
            self::assertTrue($this->act($poll, 'withdraw', ['option' => $o]));
        }
        self::assertTrue($this->act($poll, 'edit', $add('2031-04-02 10:00'), null, $errors), json_encode($errors));
        // Adding a withdrawn time again brings it back with its answers.
        self::assertTrue($this->act($poll, 'edit', $add('2031-04-01 07:00'), null, $errors), json_encode($errors));
        self::assertCount(13, $this->options($poll));
        $view = $this->polls->poll($this->p, $poll);
        self::assertFalse($view['options'][$ids[1]]['withdrawn']);
        self::assertSame('yes', $view['options'][$ids[1]]['answers'][$this->lead]);
        self::assertFalse($this->act($poll, 'edit', $add('2031-04-01 07:00'), null, $errors));
        self::assertSame('This time is already on the poll.', $errors['time.0']);

        // Past times leave room as well; twelve active future times are the limit, for adding and restoring.
        $full = $this->poll(['times' => $times]);
        self::assertFalse($this->act($full, 'edit', $add('2031-04-02 10:00'), null, $errors));
        self::assertStringContainsString('up to 12 times', $errors['times']);
        $this->polls->now = (new \DateTimeImmutable('2031-04-01 07:30', new \DateTimeZone('Europe/Berlin')))->getTimestamp();
        self::assertTrue($this->act($full, 'edit', $add('2031-04-02 10:00', '2031-04-02 11:00'), null, $errors), json_encode($errors));
        self::assertFalse($this->act($full, 'edit', $add('2031-04-02 12:00'), null, $errors));
        self::assertStringContainsString('up to 12 times', $errors['times']);
        $last = $this->options($full)[11];
        self::assertTrue($this->act($full, 'withdraw', ['option' => $last]));
        self::assertTrue($this->act($full, 'edit', $add('2031-04-02 12:00'), null, $errors), json_encode($errors));
        self::assertFalse($this->act($full, 'restore', ['option' => $last], null, $errors));
        self::assertStringContainsString('up to 12 times', $errors['form']);
        self::assertTrue($this->polls->poll($this->p, $full)['options'][$last]['withdrawn']);
    }

    public function testTwoWithdrawsAtOnceLeaveATime(): void
    {
        $poll = $this->poll();
        [$a, $b, $c] = $this->options($poll);
        $active = fn () => $this->container['db']->table('quorum_options')->eq('poll_id', $poll)->eq('withdrawn', 0)
            ->findAllByColumn('id');
        self::assertTrue($this->act($poll, 'withdraw', ['option' => $c]));
        // Another manager withdraws b while this request is between its check and its write.
        $this->race('UPDATE quorum_', static fn () => ["UPDATE quorum_options SET withdrawn=1 WHERE id=$b"]);
        $ok = $this->act($poll, 'withdraw', ['option' => $a], null, $errors);
        self::assertTrue($this->raced());
        self::assertFalse($ok);
        self::assertStringContainsString('at least one', $errors['form']);
        // (The simulated request wrote inside this request's transaction, so the refusal rolled it back as well.)
        self::assertContains($a, array_map('intval', $active()));

        // Two forms drawn from the same page: the second is refused as stale, and its repeat is harmless.
        self::assertTrue($this->act($poll, 'restore', ['option' => $b]));
        self::assertTrue($this->act($poll, 'restore', ['option' => $c]));
        $revision = $this->revision($poll);
        self::assertTrue($this->act($poll, 'withdraw', ['option' => $a], $revision));
        self::assertTrue($this->act($poll, 'withdraw', ['option' => $a], $revision));
        self::assertFalse($this->act($poll, 'withdraw', ['option' => $b], $revision, $errors));
        self::assertArrayHasKey('stale', $errors);
        self::assertCount(2, $active());
    }

    public function testAnAnswerLandingAsThePollIsScheduledIsRefused(): void
    {
        $poll = $this->poll();
        [$a] = $this->options($poll);
        $this->user('ann', Role::PROJECT_MEMBER);
        $answers = fn () => $this->container['db']->table('quorum_answers')->count();
        $this->race('INSERT INTO quorum_answers', static fn () => [
            "UPDATE quorum_polls SET status='scheduled', final_option_id=$a, revision=revision+1 WHERE id=$poll",
        ]);
        $ok = $this->polls->answer($this->p, $poll, $a, 'yes', $error);
        self::assertTrue($this->raced());
        self::assertFalse($ok);
        self::assertSame('This poll is scheduled, so answers are locked.', $error);
        self::assertSame(0, $answers());
        // Once open again, the same answer twice in one second is still a success.
        $this->container['db']->table('quorum_polls')->eq('id', $poll)->update(['status' => 'open', 'final_option_id' => null]);
        self::assertTrue($this->polls->answer($this->p, $poll, $a, 'yes'));
        self::assertTrue($this->polls->answer($this->p, $poll, $a, 'yes', $error), (string)$error);
        self::assertSame(1, $answers());
    }

    public function testStaleEditKeepsItsTextAndRepeatsAreHarmless(): void
    {
        $poll = $this->poll();
        $edit = ['title' => 'Seed swap at the hall', 'note' => 'Bring jars', 'length' => '120',
            'times' => [['date' => '2031-03-07', 'time' => '10:00'], ['date' => '', 'time' => '']]];
        self::assertTrue($this->act($poll, 'edit', $edit, 1));
        self::assertTrue($this->act($poll, 'edit', $edit, 1));
        self::assertSame(2, $this->revision($poll));
        self::assertCount(4, $this->options($poll));
        self::assertSame(['Seed swap at the hall', 'Bring jars', 120],
            [$this->row($poll)['title'], $this->row($poll)['note'], (int)$this->row($poll)['length']]);
        self::assertFalse($this->act($poll, 'edit', ['title' => 'Another'] + $edit, 1, $errors));
        self::assertArrayHasKey('stale', $errors);
        self::assertSame('Seed swap at the hall', $this->row($poll)['title']);
        self::assertFalse($this->act($poll, 'edit', ['times' => [['date' => '2031-03-04', 'time' => '18:00']]] + $edit, 2, $errors));
        self::assertArrayHasKey('time.0', $errors);
        self::assertFalse($this->act($poll, 'edit', ['length' => '7'] + $edit, 2, $errors));
        self::assertArrayHasKey('length', $errors);
        self::assertTrue($this->act($poll, 'schedule', ['option' => $this->options($poll)[0]]));
        self::assertFalse($this->act($poll, 'edit', $edit, null, $errors));
        self::assertArrayHasKey('form', $errors);
    }

    public function testCancelDeleteAndRepeats(): void
    {
        $poll = $this->poll();
        self::assertTrue($this->polls->answer($this->p, $poll, $this->options($poll)[0], 'yes'));
        self::assertFalse($this->act($poll, 'delete'));
        $revision = $this->revision($poll);
        self::assertTrue($this->act($poll, 'cancel', [], $revision));
        self::assertTrue($this->act($poll, 'cancel', [], $revision));
        self::assertSame('cancelled', $this->row($poll)['status']);
        self::assertTrue($this->act($poll, 'reopen'));
        self::assertTrue($this->act($poll, 'cancel'));
        $revision = $this->revision($poll);
        self::assertTrue($this->act($poll, 'delete', [], $revision));
        self::assertTrue($this->act($poll, 'delete', [], $revision));
        foreach (['quorum_polls', 'quorum_options', 'quorum_answers'] as $table) {
            self::assertSame(0, $this->container['db']->table($table)->count(), $table);
        }
        // A scheduled poll keeps its task when it is cancelled after reopening and then deleted.
        $next = $this->poll();
        self::assertTrue($this->act($next, 'schedule', ['option' => $this->options($next)[0]]));
        self::assertFalse($this->act($next, 'cancel'));
        self::assertTrue($this->act($next, 'reopen'));
        self::assertTrue($this->act($next, 'cancel'));
        self::assertTrue($this->act($next, 'delete'));
        self::assertCount(1, $this->tasks());
    }

    public function testRemovalCascadesAndMembershipEndsAccess(): void
    {
        $poll = $this->poll();
        $ann = $this->user('ann', Role::PROJECT_MEMBER);
        $own = $this->poll();
        self::assertTrue($this->polls->answer($this->p, $poll, $this->options($poll)[0], 'yes'));
        $ben = $this->user('ben', Role::PROJECT_MEMBER);
        self::assertTrue($this->polls->answer($this->p, $poll, $this->options($poll)[1], 'maybe'));
        // Removed from the project: no access, answers stay.
        $this->container['projectUserRoleModel']->removeUser($this->p, $ann);
        $this->as($ann);
        self::assertNull($this->polls->poll($this->p, $poll));
        $this->as($this->lead);
        $view = $this->polls->poll($this->p, $poll);
        self::assertSame(1, $view['options'][$this->options($poll)[0]]['yes']);
        self::assertSame('Ann Example', $view['people'][$ann]);
        // Deleted account: answers go, organized polls stay under a former organizer.
        $this->container['userModel']->remove($ann);
        self::assertSame(1, $this->container['db']->table('quorum_answers')->count());
        self::assertNull($this->row($own)['organizer_id']);
        self::assertNull($this->polls->poll($this->p, $own)['organizer']);
        self::assertTrue($this->polls->allowed($this->p, 'manage', $this->row($own)));
        $this->as($ben);
        self::assertFalse($this->polls->allowed($this->p, 'manage', $this->row($own)));
        // Deleted project: everything goes.
        $this->container['projectModel']->remove($this->p);
        foreach (['quorum_polls', 'quorum_options', 'quorum_answers'] as $table) {
            self::assertSame(0, $this->container['db']->table($table)->count(), $table);
        }
    }

    public function testPagesByStatusFlagUnansweredPolls(): void
    {
        $polls = [];
        for ($i = 0; $i < 31; $i++) {
            $polls[] = $this->poll(['title' => 'Poll '.$i]);
        }
        $this->as($this->user('ann', Role::PROJECT_VIEWER));
        self::assertTrue($this->polls->answer($this->p, $polls[30], $this->options($polls[30])[0], 'yes'));
        $more = null;
        $page = $this->polls->page($this->p, 'open', 0, $more);
        self::assertCount(30, $page);
        self::assertTrue($more);
        self::assertSame('Poll 30', $page[0]['title']);
        self::assertFalse($page[0]['needs_answer']);
        self::assertTrue($page[1]['needs_answer']);
        self::assertSame(1, $page[0]['answered']);
        self::assertCount(1, $this->polls->page($this->p, 'open', 30, $more));
        self::assertFalse($more);
        self::assertSame([], $this->polls->page($this->p, 'scheduled'));
        self::assertSame([], $this->polls->page($this->p, 'bogus'));
    }

    public function testPaletteSearchStaysInsideTheUsersProjects(): void
    {
        $this->poll(['title' => 'Harvest 100% dinner']);
        $other = $this->container['projectModel']->create(['name' => 'Private']);
        $this->container['projectUserRoleModel']->addUser($other, $this->lead, Role::PROJECT_MANAGER);
        $this->as($this->lead);
        $hidden = $this->poll(['title' => 'Harvest secret'], $other);
        $this->container['projectUserRoleModel']->removeUser($other, $this->lead);
        $this->as($this->user('ann', Role::PROJECT_VIEWER));
        $found = $this->polls->search('harvest', null, 10);
        self::assertSame(['Harvest 100% dinner'], array_column($found['entries'], 'title'));
        self::assertStringContainsString('poll_id=', $found['entries'][0]['url']);
        self::assertSame([], $this->polls->search('100_', null, 10)['entries']);
        self::assertCount(1, $this->polls->search('100%', null, 10)['entries']);
        $this->as($this->user('stranger'));
        self::assertSame([], $this->polls->search('harvest', null, 10)['entries']);
        unset($hidden);
    }

    public function testRpcMirrorsThePages(): void
    {
        $poll = $this->poll();
        [$a] = $this->options($poll);
        $ann = $this->user('ann', Role::PROJECT_VIEWER);
        self::assertTrue($this->polls->answer($this->p, $poll, $a, 'yes'));
        $list = $this->api->getProjectPolls($this->p);
        self::assertNull($list['next_offset']);
        self::assertSame(['id', 'title', 'status', 'organizer', 'length_minutes', 'times', 'answered', 'starts_at', 'ends_at', 'task_id'],
            array_keys($list['polls'][0]));
        self::assertSame([$poll, 'open', 'Lead Example', 90, 3, 1, null, null, null],
            [$list['polls'][0]['id'], $list['polls'][0]['status'], $list['polls'][0]['organizer'], $list['polls'][0]['length_minutes'],
                $list['polls'][0]['times'], $list['polls'][0]['answered'], $list['polls'][0]['starts_at'], $list['polls'][0]['ends_at'],
                $list['polls'][0]['task_id']]);
        $summary = $this->api->getAvailabilitySummary($poll);
        self::assertSame('2031-03-04T17:00:00Z', $summary['options'][0]['start']);
        self::assertSame('2031-03-04T18:30:00Z', $summary['options'][0]['end']);
        self::assertSame([['user_id' => $ann, 'name' => 'Ann Example', 'answer' => 'yes']], $summary['options'][0]['answers']);
        self::assertSame($a, $summary['best_option_id']);
        self::assertSame([['user_id' => $this->lead, 'name' => 'Lead Example']], $summary['pending']);
        $json = json_encode([$list, $summary]);
        foreach (['example.test', 'form_key', 'task_ref', 'revision'] as $secret) {
            self::assertStringNotContainsString($secret, $json);
        }
        // Scheduled polls report the time and task; withdrawn times are left out.
        $this->as($this->lead);
        self::assertTrue($this->act($poll, 'withdraw', ['option' => $this->options($poll)[1]]));
        self::assertTrue($this->act($poll, 'schedule', ['option' => $a]));
        $this->as($ann);
        $row = $this->api->getProjectPolls($this->p, 'scheduled')['polls'][0];
        self::assertSame(['2031-03-04T17:00:00Z', '2031-03-04T18:30:00Z', (int)$this->tasks()[0]['id']],
            [$row['starts_at'], $row['ends_at'], $row['task_id']]);
        self::assertCount(2, $this->api->getAvailabilitySummary($poll)['options']);

        $other = $this->container['projectModel']->create(['name' => 'Other']);
        $denied = [
            fn () => $this->api->getProjectPolls($other),
            fn () => $this->api->getProjectPolls($this->p, 'all'),
            fn () => $this->api->getProjectPolls($this->p, 'open', -1),
            fn () => $this->api->getProjectPolls('1 OR 1'),
            fn () => $this->api->getAvailabilitySummary(99999),
            fn () => $this->api->getAvailabilitySummary([$poll]),
        ];
        $this->as($this->user('stranger'));
        $denied[] = fn () => $this->api->getAvailabilitySummary($poll);
        foreach ($denied as $i => $call) {
            try {
                $call();
                self::fail('call '.$i.' was allowed');
            } catch (AccessDeniedException) {
                self::assertTrue(true);
            }
        }
        $this->as($ann);
        $this->container['api']->global = true;
        $this->expectException(AccessDeniedException::class);
        $this->api->getProjectPolls($this->p);
    }

    public function testJsonRpcDispatchReachesOnlyTheTwoReads(): void
    {
        $handler = $this->container['api']->getProcedureHandler();
        foreach (['id', 'polls', '__construct'] as $name) {
            try {
                $handler->executeProcedure($name, ['123']);
                self::fail($name.' was callable over JSON-RPC');
            } catch (\BadFunctionCallException) {
                self::assertTrue(true);
            }
        }
        $poll = $this->poll();
        $list = $handler->executeProcedure('getProjectPolls', ['project_id' => $this->p, 'status' => 'open']);
        self::assertSame($poll, $list['polls'][0]['id']);
        self::assertSame($poll, $handler->executeProcedure('getAvailabilitySummary', [$poll])['id']);
        $this->container['api']->global = true;
        $this->expectException(AccessDeniedException::class);
        $handler->executeProcedure('getAvailabilitySummary', [$poll]);
    }
}
