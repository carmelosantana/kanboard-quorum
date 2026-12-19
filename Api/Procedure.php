<?php
namespace Kanboard\Plugin\Quorum\Api;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Plugin\Quorum\Model\Polls;
use Kanboard\Plugin\Quorum\Model\Slots;
use Pimple\Container;

/** Read-only JSON-RPC methods with the same visibility as Quorum's pages. */
final class Procedure
{
    /** The only methods Plugin registers with the JSON-RPC handler. */
    public const METHODS = ['getProjectPolls', 'getAvailabilitySummary'];

    public function __construct(private Container $container) {}

    private function polls(): Polls
    {
        if ($this->container['api']->getUsername() === 'jsonrpc') {
            throw new AccessDeniedException();
        }
        return $this->container['quorumPolls'];
    }

    private static function id(mixed $value): int
    {
        if (!(is_int($value) || is_string($value)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$value)
            || (int)$value > 2147483647) {
            throw new AccessDeniedException();
        }
        return (int)$value;
    }

    public function getProjectPolls(mixed $project_id, mixed $status = 'open', mixed $offset = 0): array
    {
        $polls = $this->polls();
        $project = self::id($project_id);
        if (!in_array($status, Polls::STATUSES, true) || !is_int($offset) || $offset < 0 || $offset > 1000000
            || !$polls->allowed($project, 'view')) {
            throw new AccessDeniedException();
        }
        $rows = $polls->page($project, $status, $offset, $more);
        return [
            'polls' => array_map(self::row(...), $rows),
            'next_offset' => $more ? $offset + Polls::PAGE_SIZE : null,
        ];
    }

    public function getAvailabilitySummary(mixed $poll_id): array
    {
        $polls = $this->polls();
        $id = self::id($poll_id);
        $project = $polls->locate($id);
        $poll = $project ? $polls->poll($project, $id) : null;
        if (!$poll) {
            throw new AccessDeniedException();
        }
        return self::summary($poll);
    }

    /** One row of Polls::page(), as JSON-RPC and MCP show it. Not a method of either. */
    public static function row(array $r): array
    {
        return [
            'id' => $r['id'], 'title' => $r['title'], 'status' => $r['status'], 'organizer' => $r['organizer'],
            'length_minutes' => $r['length'], 'times' => $r['times'], 'answered' => $r['answered'],
            'starts_at' => $r['starts_at'] === null ? null : Slots::iso($r['starts_at']),
            'ends_at' => $r['ends_at'] === null ? null : Slots::iso($r['ends_at']),
            'task_id' => $r['task_id'],
        ];
    }

    /** Polls::poll(), as JSON-RPC and MCP show it. Not a method of either. */
    public static function summary(array $poll): array
    {
        $options = [];
        foreach ($poll['options'] as $o) {
            if ($o['withdrawn']) {
                continue;
            }
            $answers = [];
            foreach ($poll['people'] as $user => $name) {
                if (isset($o['answers'][$user])) {
                    $answers[] = ['user_id' => $user, 'name' => $name, 'answer' => $o['answers'][$user]];
                }
            }
            $options[] = [
                'id' => $o['id'], 'start' => Slots::iso($o['starts_at']), 'end' => Slots::iso($o['ends_at']),
                'past' => $o['past'], 'yes' => $o['yes'], 'maybe' => $o['maybe'], 'no' => $o['no'], 'answers' => $answers,
            ];
        }
        $pending = [];
        foreach ($poll['pending'] as $user => $name) {
            $pending[] = ['user_id' => $user, 'name' => $name];
        }
        return [
            'id' => $poll['id'], 'project_id' => $poll['project_id'], 'title' => $poll['title'], 'note' => $poll['note'],
            'status' => $poll['status'], 'organizer' => $poll['organizer'], 'length_minutes' => $poll['length'],
            'organizer_zone' => $poll['zone'], 'options' => $options, 'best_option_id' => $poll['best'],
            'scheduled_option_id' => $poll['final_option_id'], 'task_id' => $poll['task']['id'] ?? null,
            'pending' => $pending, 'pending_total' => $poll['pending_total'],
        ];
    }
}
