<?php
namespace Kanboard\Plugin\Quorum;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Quorum\Api\Procedure;
use Kanboard\Plugin\Quorum\Model\McpTools;
use Kanboard\Plugin\Quorum\Model\Polls;

final class Plugin extends Base
{
    public function initialize()
    {
        $this->container['quorumPolls'] = static fn ($c) => new Polls($c);
        if (isset($this->container['api'])) {
            // Named callbacks, not withObject(): the handler would otherwise reach any method of the object by name.
            $procedure = new Procedure($this->container);
            $handler = $this->api->getProcedureHandler();
            foreach (Procedure::METHODS as $method) {
                $handler->withCallback($method, \Closure::fromCallable([$procedure, $method]));
            }
        }
        if (!isset($this->container['hook'])) {
            return;
        }
        $this->hook->on('template:header:dropdown', ['template' => 'Quorum:link']);
        $this->hook->on('template:project-header:view-switcher', ['template' => 'Quorum:tab']);
        $this->hook->on('kit:apps', fn () => [[
            'id' => 'quorum.polls', 'label' => t('Quorum'), 'icon' => 'calendar-check-o',
            'keywords' => ['schedule', 'meeting', 'availability', 'poll', 'vote', 'time'],
            'route' => ['QuorumController', 'index', 'plugin' => 'Quorum'],
            'can' => fn (array $user): bool => $this->helper->user->hasAccess('QuorumController', 'index'),
        ]]);
        $this->hook->on('switchboard:search', fn (array $ctx) => [[
            'id' => 'quorum.polls', 'title' => t('Quorum'), 'prefix' => '',
            'permission' => Role::APP_USER, 'order' => static fn (array $ctx) => 40,
            'external' => false,
            'search' => fn (array $user, string $term, ?string $cursor, int $limit) =>
                $this->quorumPolls->search($term, $cursor, $limit),
        ]]);
    }

    public function onStartup()
    {
        if (strcasecmp((string)$this->router->getPlugin(), 'Quorum') === 0) {
            foreach (['css', 'js'] as $type) {
                $this->hook->on('template:layout:'.$type, ['template' => 'plugins/Quorum/Assets/quorum.'.$type]);
            }
        }
    }

    /** Local handlers behind mcp-tools.json, called by McpServer when it is installed. */
    public function getMcpHandlers(): array
    {
        return (new McpTools($this->container))->handlers();
    }

    public function getPluginName() { return 'Quorum'; }
    public function getPluginAuthor() { return 'Carmelo Santana'; }
    public function getPluginVersion() { return json_decode(file_get_contents(__DIR__.'/plugin.json'), true)['version']; }
    public function getCompatibleVersion() { return '>=1.2.47'; }
    public function getPluginDescription() { return t('Ask project members which times work, see who can come and schedule the winner as a dated task.'); }
    public function getPluginHomepage() { return 'https://github.com/carmelosantana/kanboard-quorum'; }
    public function getPluginLicense() { return 'MIT'; }
}
