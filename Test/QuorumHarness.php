<?php
namespace Kanboard\Plugin\Quorum\Test;

use JsonRPC\Server;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Quorum\Api\Procedure;
use Kanboard\Plugin\Quorum\Model\Polls;
use Kanboard\Plugin\Quorum\Plugin;

trait QuorumHarness
{
    private Polls $polls;
    private Procedure $api;
    private int $p;
    private int $lead;
    /** 2031-03-01 12:00 UTC, a Saturday. */
    private const NOW = 1930132800;

    private function setUpQuorum(): void
    {
        $this->container['api'] = new class extends Server {
            public bool $global = false;
            public function getUsername(): string { return $this->global ? 'jsonrpc' : 'reader'; }
        };
        (new Plugin($this->container))->initialize();
        (new SchemaHandler($this->container))->loadSchema('Quorum');
        $this->polls = $this->container['quorumPolls'];
        $this->polls->now = self::NOW;
        $this->api = new Procedure($this->container);
        $this->p = $this->container['projectModel']->create(['name' => 'Garden club']);
        $this->lead = $this->user('lead', Role::PROJECT_MANAGER);
    }

    /** Creates an active user with an optional project role and signs them in. */
    private function user(string $name, string $role = '', string $zone = 'Europe/Berlin', ?int $project = null): int
    {
        $users = $this->container['userModel'];
        $id = $users->create(['username' => $name, 'name' => ucfirst($name).' Example', 'role' => Role::APP_USER,
            'timezone' => $zone, 'email' => $name.'@example.test']);
        if ($role !== '') {
            $this->container['projectUserRoleModel']->addUser($project ?? $this->p, $id, $role);
        }
        $this->as($id);
        return $id;
    }

    private function as(int $id): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($id));
        $this->container['memoryCache']->flush();
    }

    /** A poll with three Berlin evening times on 4, 5 and 6 March 2031. */
    private function poll(array $overrides = [], ?int $project = null): int
    {
        $errors = [];
        $id = $this->polls->create($project ?? $this->p, $overrides + [
            'title' => 'Seed swap planning', 'note' => 'Bring a list', 'length' => '90',
            'key' => bin2hex(random_bytes(16)),
            'times' => [['date' => '2031-03-04', 'time' => '18:00'], ['date' => '2031-03-05', 'time' => '18:30'],
                ['date' => '2031-03-06', 'time' => '19:00']],
        ], $errors);
        self::assertGreaterThan(0, $id, json_encode($errors));
        return $id;
    }

    /** Option ids of a poll, earliest first. */
    private function options(int $poll): array
    {
        return array_map('intval', $this->container['db']->table('quorum_options')->eq('poll_id', $poll)
            ->asc('starts_at')->findAllByColumn('id'));
    }

    private function revision(int $poll): int
    {
        return (int)$this->container['db']->table('quorum_polls')->eq('id', $poll)->findOneColumn('revision');
    }

    private function row(int $poll): array
    {
        return $this->container['db']->table('quorum_polls')->eq('id', $poll)->findOne() ?: [];
    }

    private function tasks(): array
    {
        return $this->container['db']->table('tasks')->asc('id')->findAll();
    }

    private function act(int $poll, string $action, array $input = [], ?int $revision = null, ?array &$errors = null,
        ?string &$notice = null): bool
    {
        $errors = [];
        return $this->polls->change($this->p, $poll, $action, $revision ?? $this->revision($poll), $input, $errors,
            $notice);
    }
}
