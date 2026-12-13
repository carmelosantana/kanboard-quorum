<?php
namespace Kanboard\Plugin\Quorum\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Quorum\Controller\QuorumController;
use KanboardTests\units\Base;

final class ControllerTest extends Base
{
    use QuorumHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpQuorum();
    }

    /** Runs one controller action and returns [body, redirect location]. PHP warnings fail the test. */
    private function call(string $action, array $query, ?array $post = null, bool $csrf = true, bool $ajax = false): array
    {
        if ($post !== null && $csrf) {
            $post['csrf_token'] = $this->container['token']->getCSRFToken();
        }
        $server = ['REQUEST_METHOD' => $post === null ? 'GET' : 'POST', 'SCRIPT_NAME' => '/index.php', 'PHP_SELF' => '/index.php'];
        if ($ajax) {
            $server['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        }
        unset($this->container['request'], $this->container['response']);
        $this->container['request'] = new Request($this->container, $server,
            $query + ['plugin' => 'Quorum', 'project_id' => $this->p], $post ?? []);
        $this->container['response'] = $response = new class ($this->container) extends Response {
            public string $body = '';
            public ?string $location = null;
            public function withBody($body) { $this->body = $body; return parent::withBody($body); }
            public function withHeader($header, $value)
            {
                if ($header === 'Location') {
                    $this->location = $value;
                }
                return parent::withHeader($header, $value);
            }
            public function send() {}
        };
        set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
            if ($level & (E_DEPRECATED | E_USER_DEPRECATED)) {
                return true;
            }
            throw new \ErrorException($message, 0, $level, $file, $line);
        });
        try {
            $controller = new QuorumController($this->container);
            $controller->$action();
        } finally {
            restore_error_handler();
        }
        return [$response->body, $response->location];
    }

    private function forbidden(callable $call, string $label): void
    {
        try {
            $call();
            self::fail($label.' was allowed');
        } catch (AccessForbiddenException) {
            self::assertTrue(true);
        }
    }

    private static function query(?string $location): array
    {
        parse_str((string)parse_url((string)$location, PHP_URL_QUERY), $query);
        return $query;
    }

    private const FORM = ['title' => 'Plot <b>tour</b>', 'note' => 'Meet at the gate', 'length' => '60',
        'times' => [['date' => '2031-03-04', 'time' => '18:00'], ['date' => '2031-03-05', 'time' => '09:30']]];

    public function testListShowsTheCreateFormOnlyToCreators(): void
    {
        [$body] = $this->call('index', []);
        self::assertStringContainsString('class="quorum-new" open', $body);
        self::assertMatchesRegularExpression('/name="key" value="[0-9a-f]{32}"/', $body);
        self::assertStringContainsString('Europe/Berlin', $body);
        $this->poll(['title' => 'Plot <b>tour</b>']);
        [$body] = $this->call('index', []);
        self::assertStringContainsString('Plot &lt;b&gt;tour&lt;/b&gt;', $body);
        self::assertStringNotContainsString('<b>tour</b>', $body);
        self::assertStringNotContainsString('class="quorum-new" open', $body);
        $this->user('viewer', Role::PROJECT_VIEWER);
        [$body] = $this->call('index', []);
        self::assertStringNotContainsString('name="key"', $body);
        self::assertStringContainsString('Needs your answer', $body);
        $this->user('stranger');
        $this->forbidden(fn () => $this->call('index', []), 'outsider list');
    }

    public function testCreateChecksMethodTokenAndRoleAndKeepsRejectedInput(): void
    {
        $key = str_repeat('c', 32);
        $this->forbidden(fn () => $this->call('save', []), 'GET save');
        $this->forbidden(fn () => $this->call('save', [], ['key' => $key] + self::FORM, false), 'save without token');
        self::assertSame(0, $this->container['db']->table('quorum_polls')->count());

        [$body, $location] = $this->call('save', [], ['key' => $key, 'title' => '', 'times' => [
            ['date' => '2031-03-04', 'time' => '18:00'], ['date' => '2031-03-30', 'time' => '02:30']]] + self::FORM);
        self::assertNull($location);
        self::assertStringContainsString('Enter a title', $body);
        self::assertStringContainsString('clocks change', $body);
        self::assertStringContainsString('value="2031-03-30"', $body);
        self::assertStringContainsString('value="'.$key.'"', $body);
        self::assertStringContainsString('aria-invalid="true"', $body);

        [, $location] = $this->call('save', [], ['key' => $key] + self::FORM);
        $poll = (int)self::query($location)['poll_id'];
        self::assertGreaterThan(0, $poll);
        self::assertSame('show', self::query($location)['action']);
        [, $again] = $this->call('save', [], ['key' => $key] + self::FORM);
        self::assertSame($poll, (int)self::query($again)['poll_id']);
        self::assertSame(1, $this->container['db']->table('quorum_polls')->count());

        $this->user('viewer', Role::PROJECT_VIEWER);
        $this->forbidden(fn () => $this->call('save', [], ['key' => str_repeat('d', 32)] + self::FORM), 'viewer save');
    }

    public function testShowEscapesAndRefusesForeignIds(): void
    {
        $poll = $this->poll(['title' => '<script>x</script>', 'note' => '"quoted" & <i>raw</i>']);
        [$body] = $this->call('show', ['poll_id' => $poll]);
        self::assertStringNotContainsString('<script>x', $body);
        self::assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $body);
        self::assertStringContainsString('&quot;quoted&quot; &amp; &lt;i&gt;raw&lt;/i&gt;', $body);
        self::assertStringContainsString('Tue 4 Mar 2031', $body);
        $other = $this->container['projectModel']->create(['name' => 'Other']);
        $this->container['projectUserRoleModel']->addUser($other, $this->lead, Role::PROJECT_MANAGER);
        $this->as($this->lead);
        $foreign = $this->poll([], $other);
        try {
            $this->call('show', ['poll_id' => $foreign]);
            self::fail('foreign poll shown');
        } catch (PageNotFoundException) {
            self::assertTrue(true);
        }
        $this->user('stranger');
        $this->forbidden(fn () => $this->call('show', ['poll_id' => $poll]), 'outsider show');
    }

    public function testViewerSeesTheirZoneAndTheOrganizers(): void
    {
        $poll = $this->poll();
        $this->user('ny', Role::PROJECT_VIEWER, 'America/New_York');
        [$body] = $this->call('show', ['poll_id' => $poll]);
        self::assertStringContainsString('America/New_York', $body);
        self::assertStringContainsString('12:00', $body);
        self::assertStringContainsString('18:00 in Europe/Berlin', $body);
        self::assertStringNotContainsString('name="operation"', $body);
    }

    public function testAnswerRedirectsOrRedrawsInPlace(): void
    {
        $poll = $this->poll();
        [$a, $b] = $this->options($poll);
        $viewer = $this->user('viewer', Role::PROJECT_VIEWER);
        $this->forbidden(fn () => $this->call('answer', ['poll_id' => $poll], ['option' => $a, 'answer' => 'yes'], false), 'answer without token');
        [, $location] = $this->call('answer', ['poll_id' => $poll], ['option' => $a, 'answer' => 'yes']);
        self::assertStringEndsWith('#time-'.$a, $location, json_encode(session_get('flash')));
        [$body, $location] = $this->call('answer', ['poll_id' => $poll], ['option' => $b, 'answer' => 'maybe'], true, true);
        self::assertNull($location);
        self::assertStringContainsString('id="quorum-poll"', $body);
        self::assertStringNotContainsString('<html', $body);
        self::assertMatchesRegularExpression('/value="maybe"[^>]*aria-pressed="true"/', $body);
        self::assertSame(['yes', 'maybe'], $this->container['db']->table('quorum_answers')->eq('user_id', $viewer)
            ->asc('option_id')->findAllByColumn('answer'));
        // A rejected answer redraws with its reason.
        $this->as($this->lead);
        $this->act($poll, 'cancel');
        $this->as($viewer);
        [$body] = $this->call('answer', ['poll_id' => $poll], ['option' => $a, 'answer' => 'no'], true, true);
        self::assertStringContainsString('This poll was cancelled.', $body);
        // The project in the URL must be the poll's.
        $other = $this->container['projectModel']->create(['name' => 'Other']);
        $this->container['projectUserRoleModel']->addUser($other, $viewer, Role::PROJECT_MEMBER);
        $this->as($viewer);
        [, $location] = $this->call('answer', ['poll_id' => $poll, 'project_id' => $other], ['option' => $a, 'answer' => 'no']);
        self::assertSame('yes', $this->container['db']->table('quorum_answers')->eq('option_id', $a)->findOneColumn('answer'));
        self::assertStringContainsString('project_id='.$other, (string)$location);
    }

    public function testOrganizerActionsCheckRolesAndKeepStaleEdits(): void
    {
        $poll = $this->poll();
        [$a] = $this->options($poll);
        $this->user('member', Role::PROJECT_MEMBER);
        $this->forbidden(fn () => $this->call('update', ['poll_id' => $poll], ['operation' => 'cancel', 'revision' => 1]), 'member cancel');
        $this->as($this->lead);
        $this->forbidden(fn () => $this->call('update', ['poll_id' => $poll], ['operation' => 'cancel', 'revision' => 1], false), 'cancel without token');
        $this->forbidden(fn () => $this->call('update', ['poll_id' => $poll]), 'GET update');
        self::assertSame('open', $this->row($poll)['status']);

        $this->act($poll, 'edit', ['title' => 'Changed elsewhere', 'note' => '', 'length' => '60', 'times' => []]);
        [$body, $location] = $this->call('update', ['poll_id' => $poll], ['operation' => 'edit', 'revision' => 1,
            'title' => 'My <em>typed</em> title', 'note' => 'Typed note', 'length' => '45',
            'times' => [['date' => '2031-03-09', 'time' => '08:15']]]);
        self::assertNull($location);
        self::assertStringContainsString('Your changes are still in the form', $body);
        self::assertStringContainsString('value="My &lt;em&gt;typed&lt;/em&gt; title"', $body);
        self::assertStringContainsString('value="2031-03-09"', $body);
        self::assertStringContainsString('name="revision" value="2"', $body);
        self::assertSame('Changed elsewhere', $this->row($poll)['title']);

        [, $location] = $this->call('update', ['poll_id' => $poll], ['operation' => 'withdraw', 'revision' => 2, 'option' => $a]);
        self::assertSame((string)$a, self::query($location)['undo']);
        [$body] = $this->call('show', ['poll_id' => $poll, 'undo' => $a]);
        // Withdrawing claims the revision, so Undo carries the new one.
        self::assertMatchesRegularExpression('/name="operation" value="restore"><input type="hidden" name="revision" value="3">/', $body);
        self::assertStringContainsString('Undo', $body);

        [, $location] = $this->call('update', ['poll_id' => $poll], ['operation' => 'cancel', 'revision' => 3]);
        self::assertSame('show', self::query($location)['action']);
        [, $location] = $this->call('update', ['poll_id' => $poll], ['operation' => 'delete', 'revision' => 4]);
        self::assertSame('index', self::query($location)['action']);
        self::assertSame(0, $this->container['db']->table('quorum_polls')->count());
    }

    public function testEditOfAPollNoLongerOpenRedirectsWithTheTypedText(): void
    {
        $poll = $this->poll();
        [$a] = $this->options($poll);
        self::assertTrue($this->act($poll, 'schedule', ['option' => $a]));
        [, $location] = $this->call('update', ['poll_id' => $poll], ['operation' => 'edit', 'revision' => 1,
            'title' => 'My <em>typed</em> title', 'note' => 'Typed 100% note', 'length' => '45',
            'times' => [['date' => '2031-03-09', 'time' => '08:15'], ['date' => '', 'time' => '']]]);
        // A redirect, so reloading the page cannot post the edit again.
        self::assertSame('show', self::query($location)['action']);
        $flash = session_get('flash')['failure'] ?? '';
        foreach (['Only open polls can be edited.', 'My <em>typed</em> title', 'Typed 100% note', '2031-03-09 08:15'] as $kept) {
            self::assertStringContainsString($kept, $flash);
        }
        [$body] = $this->call('show', ['poll_id' => $poll]);
        self::assertStringContainsString('My &lt;em&gt;typed&lt;/em&gt; title', $body);
        self::assertStringNotContainsString('<em>typed', $body);
        self::assertSame('Seed swap planning', $this->row($poll)['title']);
    }

    public function testScheduleFromThePage(): void
    {
        $poll = $this->poll();
        [$a, $b] = $this->options($poll);
        $this->polls->answer($this->p, $poll, $b, 'yes');
        [$body] = $this->call('show', ['poll_id' => $poll]);
        self::assertMatchesRegularExpression('/<option value="'.$b.'" selected/', $body);
        [, $location] = $this->call('update', ['poll_id' => $poll], ['operation' => 'schedule', 'revision' => 1, 'option' => $b]);
        self::assertStringEndsWith('#quorum-poll', $location);
        $task = (int)$this->row($poll)['task_id'];
        self::assertGreaterThan(0, $task);
        [$body] = $this->call('show', ['poll_id' => $poll]);
        self::assertStringContainsString('task_id='.$task, $body);
        self::assertStringContainsString('Reopen', $body);
        self::assertStringNotContainsString('name="answer"', $body);
        unset($a);
    }
}
