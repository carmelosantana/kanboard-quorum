<?php
namespace Kanboard\Plugin\Quorum\Test;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Quorum\Plugin;
use KanboardTests\units\Base;

/** Calls the MCP handlers as McpServer does. The same in every Life OS plugin apart from the namespace. */
abstract class McpTestCase extends Base
{
    protected Plugin $plugin;
    /** @var array<string, int> account name => user id */
    protected array $users = ['admin' => 1];

    protected function setUp(): void
    {
        parent::setUp();
        $this->plugin = new Plugin($this->container);
        $this->plugin->initialize();
        (new SchemaHandler($this->container))->loadSchema($this->plugin->getPluginName());
    }

    protected function tearDown(): void
    {
        date_default_timezone_set('UTC');
        parent::tearDown();
    }

    /** Signs in as $name, creating the account on first use. */
    protected function signIn(string $name, string $timezone = 'UTC'): int
    {
        $users = $this->container['userModel'];
        $id = $this->users[$name] ??= (int) $users->create(['username' => $name, 'role' => Role::APP_USER]);
        $users->update(['id' => $id, 'timezone' => $timezone]);
        $this->container['userSession']->initialize($users->getById($id));
        // Core caches project access for the request, which has one user.
        $this->container['memoryCache']->flush();
        return $id;
    }

    /** Signs in with $role in $project, or with no role there when it is empty. */
    protected function signInAs(string $name, int $project, string $role, string $timezone = 'UTC'): int
    {
        $new = !isset($this->users[$name]);
        $id = $this->signIn($name, $timezone);
        if ($new && $role !== '') {
            $this->container['projectUserRoleModel']->addUser($project, $id, $role);
            $this->container['memoryCache']->flush();
        }
        return $id;
    }

    protected function call(string $handler, array $args = []): array
    {
        return $this->plugin->getMcpHandlers()[$handler]($args);
    }

    protected static function assertDenied(callable $call, string $message = ''): void
    {
        try {
            $call();
        } catch (AccessDeniedException) {
            self::assertTrue(true);
            return;
        }
        self::fail('The call was allowed. '.$message);
    }

    protected static function assertInvalid(callable $call, string $contains): void
    {
        try {
            $call();
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString($contains, $error->getMessage());
            return;
        }
        self::fail('The call was accepted, expected: '.$contains);
    }

    /** $list must serve exactly 51 rows. Catches: a missing limit check, a lost page or a wrong next_offset. */
    protected static function assertPagesOf51(callable $list): void
    {
        foreach ([['limit' => 0], ['limit' => 51], ['offset' => -1]] as $args) {
            self::assertInvalid(fn () => $list($args), key($args));
        }
        $default = $list([]);
        self::assertSame([25, 25], [count($default['items']), $default['next_offset']]);
        $first = $list(['limit' => 50]);
        self::assertSame([50, 50], [count($first['items']), $first['next_offset']]);
        $last = $list(['limit' => 50, 'offset' => 50]);
        self::assertSame([1, null], [count($last['items']), $last['next_offset']]);
        self::assertNotContainsEquals($last['items'][0], $first['items']);
        self::assertNull($list(['limit' => 17, 'offset' => 34])['next_offset']);
        self::assertSame([[], null], array_values(array_intersect_key($list(['offset' => 99]), ['items' => 1, 'next_offset' => 1])));
    }

    protected function rows(string ...$tables): array
    {
        return array_map(fn (string $table): array => $this->container['db']->table($table)->findAll(), $tables);
    }

    /** Catches: a handler that forgets to ask who is calling. */
    public function testEveryHandlerNeedsASignedInActiveAccount(): void
    {
        $handlers = $this->plugin->getMcpHandlers();
        self::assertNotEmpty($handlers);
        $_SESSION = [];
        foreach ($handlers as $name => $handler) {
            self::assertDenied(fn () => $handler([]), $name.' signed out');
        }
        $this->container['userModel']->disable($this->signIn('disabled'));
        foreach ($handlers as $name => $handler) {
            self::assertDenied(fn () => $handler([]), $name.' disabled');
        }
    }
}
