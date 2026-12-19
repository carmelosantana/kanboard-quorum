<?php
namespace Kanboard\Plugin\Quorum\Test;

require_once __DIR__.'/McpTestCase.php';

use Kanboard\Core\Security\Role;

final class McpToolsTest extends McpTestCase
{
    private const TABLES = ['quorum_polls', 'quorum_options', 'quorum_answers', 'tasks'];
    /** 2031-03-01 12:00 UTC. */
    private const NOW = 1930132800;
    private const SWAP = ['title' => 'Seed swap', 'note' => 'Bring a list',
        'times' => ['2031-03-05T18:30+01:00', '2031-03-04T12:00-05:00']];
    private int $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['quorumPolls']->now = self::NOW;
        $this->project = (int) $this->container['projectModel']->create(['name' => 'Garden club']);
        $this->signInAs('member', $this->project, Role::PROJECT_MEMBER, 'Europe/Berlin');
    }

    private function create(array $values = []): array
    {
        return $this->call('createPoll', $values + self::SWAP + ['project_id' => $this->project])['item'];
    }

    private function poll(int $id): array
    {
        return $this->call('getPoll', ['poll_id' => $id])['item'];
    }

    /** A write on a poll with the revision it has now. */
    private function write(string $handler, int $id, array $args = []): array
    {
        return $this->call($handler, $args + ['poll_id' => $id, 'revision' => $this->poll($id)['revision']]);
    }

    private function list(array $args = []): array
    {
        return $this->call('listPolls', $args + ['project_id' => $this->project]);
    }

    /** Catches: a lost default, a time read in the wrong zone, and a second poll for a repeated request_key. */
    public function testCreateReturnsThePollOnce(): void
    {
        $poll = $this->create(['request_key' => 'swap']);
        self::assertSame(['Seed swap', 'Bring a list', 'open', 60, 'Europe/Berlin', 1],
            [$poll['title'], $poll['note'], $poll['status'], $poll['length_minutes'], $poll['organizer_zone'], $poll['revision']]);
        self::assertSame(['2031-03-04T17:00:00Z', '2031-03-05T17:30:00Z'], array_column($poll['options'], 'start'));
        self::assertSame(['2031-03-04T18:00:00Z', '2031-03-05T18:30:00Z'], array_column($poll['options'], 'end'));
        self::assertSame([[], ['answer' => true, 'manage' => true, 'schedule' => true]], [$poll['my_answers'], $poll['can']]);
        self::assertSame($poll, $this->create(['request_key' => 'swap', 'title' => 'Again']));
        self::assertNotSame($poll['id'], $this->create(['request_key' => 'other'])['id']);
        self::assertSame(90, $this->create(['length_minutes' => 90])['length_minutes']);
        $this->signInAs('manager', $this->project, Role::PROJECT_MANAGER);
        self::assertNotSame($poll['id'], $this->create(['request_key' => 'swap'])['id'], 'the key is the caller\'s own');
        self::assertCount(4, $this->list()['items']);
    }

    /** Catches: a time without its offset, or one the form's rules would move or refuse. */
    public function testTimes(): void
    {
        $before = $this->rows(...self::TABLES);
        foreach (['2031-03-04T18:00', '2031-03-04', '2031-03-04T18:00:30Z', 'tomorrow', '', '2031-02-30T10:00Z', '2031-03-04T25:00Z', '2031-03-04T10:00+99:00'] as $bad) {
            self::assertInvalid(fn () => $this->create(['times' => ['2031-03-04T10:00Z', $bad]]), 'times[1]: Use a start with its offset');
        }
        $hours = static fn (int $count) => array_map(static fn ($h) => sprintf('2031-04-01T%02d:00Z', $h), range(1, $count));
        self::assertInvalid(fn () => $this->create(['times' => ['2031-03-01T13:00+01:00']]), 'times[0]: Pick a time in the future');
        self::assertInvalid(fn () => $this->create(['times' => ['2031-03-04T10:00Z', '2031-03-04T11:00+01:00']]), 'times[1]: This time is listed twice');
        self::assertInvalid(fn () => $this->create(['times' => []]), 'times: Add at least one');
        self::assertInvalid(fn () => $this->create(['times' => $hours(13)]), 'times: A poll can hold up to 12');
        // Berlin repeats 02:00 to 03:00 on 26 October 2031, and Quorum keeps wall times, which mean the first one.
        self::assertInvalid(fn () => $this->create(['times' => ['2031-10-26T02:30+01:00']]), 'times[0]: The clocks go back');
        self::assertSame($before, $this->rows(...self::TABLES));

        // There is no 02:30 in Berlin on 30 March 2031, but the moment itself is real.
        $poll = $this->create(['times' => ['2031-10-26T02:30+02:00', '2031-03-30T02:30+01:00', '2031-04-02T10:00:00Z']]);
        self::assertSame(['2031-03-30T01:30:00Z', '2031-04-02T10:00:00Z', '2031-10-26T00:30:00Z'], array_column($poll['options'], 'start'));
        self::assertCount(12, $this->create(['times' => $hours(12)])['options']);
    }

    /** Catches: a field message lost on the way or under a name the caller does not know. */
    public function testBadValuesAreRefusedWithTheReason(): void
    {
        $id = $this->create()['id'];
        $before = $this->rows(...self::TABLES);
        foreach (['title' => ' ', 'note' => str_repeat('x', 2001), 'length_minutes' => 50] as $field => $bad) {
            self::assertInvalid(fn () => $this->create([$field => $bad]), $field.': ');
            self::assertInvalid(fn () => $this->write('updatePoll', $id, [$field => $bad]), $field.': ');
        }
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: an update that clears what was left out, replaces the times, or takes any revision. */
    public function testUpdateMergesAndNeedsTheRevision(): void
    {
        $poll = $this->create(['length_minutes' => 90]);
        $new = $this->write('updatePoll', $poll['id'], ['title' => 'Plant swap', 'times' => ['2031-03-03T10:00Z']])['item'];
        self::assertSame(['Plant swap', 'Bring a list', 90, 2], [$new['title'], $new['note'], $new['length_minutes'], $new['revision']]);
        self::assertSame(['2031-03-03T10:00:00Z', '2031-03-04T17:00:00Z', '2031-03-05T17:30:00Z'], array_column($new['options'], 'start'));
        self::assertSame('', $this->write('updatePoll', $poll['id'], ['note' => ''])['item']['note']);
        self::assertInvalid(fn () => $this->write('updatePoll', $poll['id'], ['times' => ['2031-03-03T10:00Z']]), 'times[0]: This time is already on the poll');

        $before = $this->rows(...self::TABLES);
        $args = ['poll_id' => $poll['id'], 'title' => 'Late', 'option_id' => $poll['options'][0]['id']];
        foreach (['updatePoll', 'schedulePoll', 'cancelPoll'] as $handler) {
            foreach ([1, 4] as $revision) {
                self::assertInvalid(fn () => $this->call($handler, $args + ['revision' => $revision]), 'changed since that revision');
            }
        }
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: an answer stored for someone else or added twice, and one taken after the poll or the time closed. */
    public function testAnswersAreTheCallersOwn(): void
    {
        $poll = $this->create();
        [$early, $late] = array_column($poll['options'], 'id');
        $answer = fn (int $option, string $value) => $this->call('answerPoll', ['poll_id' => $poll['id'], 'option_id' => $option, 'answer' => $value])['item'];
        $answer($early, 'no');
        self::assertSame([['option_id' => $early, 'answer' => 'maybe']], $answer($early, 'maybe')['my_answers']);
        $this->signInAs('viewer', $this->project, Role::PROJECT_VIEWER);
        $answer($early, 'maybe');
        $seen = $answer($late, 'yes');
        self::assertSame([['option_id' => $early, 'answer' => 'maybe'], ['option_id' => $late, 'answer' => 'yes']], $seen['my_answers']);
        self::assertSame([$early, 2, 1], [$seen['best_option_id'], $seen['options'][0]['maybe'], $seen['options'][1]['yes']]);
        self::assertSame(['member', 'viewer'], array_column($seen['options'][0]['answers'], 'name'));
        self::assertSame([], $seen['pending']);

        $foreign = $this->polls()->create($this->other('member'), ['title' => 'x', 'length' => 60, 'key' => md5('x'),
            'times' => [['date' => '2031-03-04', 'time' => '10:00']]]);
        self::assertGreaterThan(0, $foreign);
        $option = (int) $this->container['db']->table('quorum_options')->eq('poll_id', $foreign)->findOneColumn('id');
        $this->signIn('member');
        foreach ([$option, 99999] as $id) {
            self::assertDenied(fn () => $answer($id, 'yes'));
        }
        self::assertInvalid(fn () => $answer($early, 'perhaps'), 'answer');
        $this->polls()->now = 1930410000;
        self::assertInvalid(fn () => $answer($early, 'yes'), 'That time has passed');
        $this->write('schedulePoll', $poll['id'], ['option_id' => $late]);
        self::assertInvalid(fn () => $answer($late, 'yes'), 'answers are locked');
    }

    private function polls(): \Kanboard\Plugin\Quorum\Model\Polls
    {
        return $this->container['quorumPolls'];
    }

    /** Another project where $name is a member and signed in. */
    private function other(string $name): int
    {
        $project = (int) $this->container['projectModel']->create(['name' => 'Cabin']);
        $this->container['projectUserRoleModel']->addUser($project, $this->users[$name], Role::PROJECT_MEMBER);
        $this->signIn($name);
        return $project;
    }

    /** Catches: a second task for one poll, or a reschedule that leaves the old dates. */
    public function testScheduleMovesOneTask(): void
    {
        $poll = $this->create();
        [$early, $late] = array_column($poll['options'], 'id');
        $done = $this->write('schedulePoll', $poll['id'], ['option_id' => $early]);
        $task = $done['item']['task_id'];
        self::assertSame(['item'], array_keys($done));
        self::assertSame(['scheduled', $early], [$done['item']['status'], $done['item']['scheduled_option_id']]);
        $row = $this->container['taskFinderModel']->getById($task);
        self::assertEquals(['Seed swap', strtotime('2031-03-04T17:00Z'), strtotime('2031-03-04T18:00Z'), $this->users['member']],
            [$row['title'], $row['date_started'], $row['date_due'], $row['owner_id']]);

        self::assertSame($done, $this->write('schedulePoll', $poll['id'], ['option_id' => $early, 'revision' => 1]));
        self::assertInvalid(fn () => $this->write('schedulePoll', $poll['id'], ['option_id' => $late]), 'Reopen the poll');
        self::assertInvalid(fn () => $this->write('cancelPoll', $poll['id']), 'Reopen the poll');
        self::assertInvalid(fn () => $this->write('updatePoll', $poll['id'], ['title' => 'x']), 'Only open polls');
        self::assertSame(['open', null, $task], array_values(array_intersect_key($this->write('reopenPoll', $poll['id'])['item'],
            ['status' => 1, 'scheduled_option_id' => 1, 'task_id' => 1])));
        self::assertSame($task, $this->write('schedulePoll', $poll['id'], ['option_id' => $late])['item']['task_id']);
        self::assertEquals(strtotime('2031-03-05T17:30Z'), $this->container['taskFinderModel']->getById($task)['date_started']);
        self::assertSame(1, $this->container['db']->table('tasks')->count());
        self::assertSame([$poll['id']], array_column($this->list(['status' => 'scheduled'])['items'], 'id'));

        $cancelled = $this->create()['id'];
        self::assertSame('cancelled', $this->write('cancelPoll', $cancelled)['item']['status']);
        self::assertSame([$cancelled], array_column($this->list(['status' => 'cancelled'])['items'], 'id'));
        self::assertSame('open', $this->write('reopenPoll', $cancelled)['item']['status']);
        self::assertDenied(fn () => $this->write('schedulePoll', $cancelled, ['option_id' => $late]), 'a time of another poll');
    }

    /** Catches: a schedule without its task reported as complete, or a notice that names a button nobody can see. */
    public function testScheduleWithoutATaskSaysSo(): void
    {
        $poll = $this->create();
        $this->container['hook']->on('model:task:creation:prepare', fn () => throw new \RuntimeException('Refused'));
        $done = $this->write('schedulePoll', $poll['id'], ['option_id' => $poll['options'][0]['id']]);
        self::assertSame(['scheduled', null], [$done['item']['status'], $done['item']['task_id']]);
        self::assertStringContainsString('Check the board before you use Create the task on the poll page', $done['notice']);
    }

    /** Catches: a dropped or weakened check on any action, for every role below the required one. */
    public function testRolesOnEveryAction(): void
    {
        $poll = $this->create();
        $id = $poll['id'];
        $option = $poll['options'][0]['id'];
        $cancelled = $this->create()['id'];
        $this->write('cancelPoll', $cancelled);
        $this->container['projectRoleModel']->create($this->project, 'helper');
        $args = ['project_id' => $this->project, 'poll_id' => $id, 'revision' => 1, 'option_id' => $option, 'answer' => 'yes', 'title' => 'Swap'];
        $any = ['listPolls' => [], 'getPoll' => [], 'answerPoll' => []];
        $manage = ['updatePoll' => [], 'schedulePoll' => [], 'cancelPoll' => [], 'reopenPoll' => ['poll_id' => $cancelled, 'revision' => 2]];

        $this->signInAs('other', $this->project, Role::PROJECT_MEMBER);
        self::assertSame(['answer' => true, 'manage' => false, 'schedule' => false], $this->poll($id)['can']);
        $this->create();
        foreach (['viewer' => Role::PROJECT_VIEWER, 'helper' => 'helper', 'other' => ''] as $name => $role) {
            $this->signInAs($name, $this->project, $role);
            foreach ($any as $handler => $own) {
                self::assertIsArray($this->call($handler, $own + $args), "$name $handler");
            }
            $before = $this->rows(...self::TABLES);
            foreach ($manage + ($name === 'other' ? [] : ['createPoll' => self::SWAP]) as $handler => $own) {
                self::assertDenied(fn () => $this->call($handler, $own + $args), "$name $handler");
            }
            self::assertSame($before, $this->rows(...self::TABLES));
        }
        $refuseAll = function (string $why, array $args) use ($any, $manage): void {
            foreach ($any + $manage + ['createPoll' => self::SWAP] as $handler => $own) {
                self::assertDenied(fn () => $this->call($handler, $own + $args), "$why $handler");
            }
        };
        foreach (['stranger', 'admin'] as $name) {
            $this->signIn($name);
            $refuseAll($name, $args);
        }
        $this->signInAs('manager', $this->project, Role::PROJECT_MANAGER);
        foreach (['updatePoll', 'reopenPoll', 'cancelPoll'] as $handler) {
            self::assertNotEmpty($this->write($handler, $id, ['title' => 'Swap'])['item'], "manager $handler");
        }
        $this->signIn('member');
        $theirs = $this->create();
        $this->signIn('manager');
        self::assertSame('scheduled', $this->write('schedulePoll', $theirs['id'], ['option_id' => $theirs['options'][0]['id']])['item']['status']);
        foreach ($any + $manage as $handler => $own) {
            if ($handler !== 'listPolls') {
                self::assertDenied(fn () => $this->call($handler, ['poll_id' => 99999] + $args), "missing $handler");
            }
        }
        foreach (['listPolls' => [], 'createPoll' => self::SWAP] as $handler => $own) {
            self::assertDenied(fn () => $this->call($handler, ['project_id' => 99999] + $own), "missing project $handler");
        }
        $this->container['projectModel']->disable($this->project);
        $refuseAll('disabled project', $args);
    }

    public function testListsArePagedBoundedAndWriteNothing(): void
    {
        foreach (range(1, 51) as $n) {
            $id = $this->create(['title' => "Poll $n"])['id'];
        }
        $before = $this->rows(...self::TABLES);
        self::assertPagesOf51(fn (array $args) => $this->list($args));
        $this->poll($id);
        self::assertSame(['id', 'title', 'status', 'organizer', 'length_minutes', 'times', 'answered', 'starts_at', 'ends_at', 'task_id'],
            array_keys($this->list()['items'][0]));
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: one answer row per person in a project of any size. */
    public function testPeopleInOnePollAreBounded(): void
    {
        $poll = $this->create();
        $option = $poll['options'][0]['id'];
        $db = $this->container['db'];
        $db->startTransaction();
        foreach (range(1, 202) as $n) {
            $db->table('users')->insert(['username' => "guest$n", 'password' => 'x']);
            $user = (int) $db->getLastId();
            $db->table('project_has_users')->insert(['project_id' => $this->project, 'user_id' => $user, 'role' => Role::PROJECT_VIEWER]);
            $db->table('quorum_answers')->insert(['option_id' => $option, 'user_id' => $user, 'answer' => 'yes', 'answered_at' => self::NOW]);
        }
        $db->closeTransaction();
        $times = $this->poll($poll['id'])['options'];
        self::assertSame([202, 200, true], [$times[0]['yes'], count($times[0]['answers']), $times[0]['truncated']]);
        self::assertArrayNotHasKey('truncated', $times[1]);
    }
}
