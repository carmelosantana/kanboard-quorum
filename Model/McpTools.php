<?php
namespace Kanboard\Plugin\Quorum\Model;

use DateTimeImmutable;
use DateTimeZone;
use Kanboard\Plugin\Quorum\Api\Procedure;

/** The handlers behind mcp-tools.json. Every call checks the caller's rights in the project, as the poll page does. */
final class McpTools extends McpBase
{
    private const START = '/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})(?::00)?(Z|[+-](?:0\d|1[0-4]):[0-5]\d)$/D';

    public function handlers(): array
    {
        return [
            'listPolls' => $this->listPolls(...),
            'getPoll' => fn (array $args) => $this->result($this->poll($args)['id']),
            'createPoll' => $this->createPoll(...),
            'answerPoll' => $this->answerPoll(...),
            'updatePoll' => $this->updatePoll(...),
            'schedulePoll' => $this->schedulePoll(...),
            'cancelPoll' => fn (array $args) => $this->change($this->poll($args, 'manage'), $args, 'cancel'),
            'reopenPoll' => fn (array $args) => $this->change($this->poll($args, 'manage'), $args, 'reopen'),
        ];
    }

    private function listPolls(array $args): array
    {
        $project = $this->project($args, 'view');
        $this->page([], $args); // Refuses a bad limit or offset. The model reads the page itself.
        [$limit, $offset] = [$args['limit'] ?? 25, $args['offset'] ?? 0];
        $rows = $this->quorumPolls->page($project, $args['status'] ?? 'open', $offset, $more, $limit);
        return ['items' => array_map(Procedure::row(...), $rows), 'next_offset' => $more ? $offset + $limit : null];
    }

    private function createPoll(array $args): array
    {
        $project = $this->project($args, 'create');
        $id = $this->quorumPolls->create($project, ['times' => $this->times($args['times']), 'key' => $this->requestKey($args),
            'length' => $args['length_minutes'] ?? Slots::DEFAULT_LENGTH] + $args, $errors);
        $this->explain($errors);
        return $this->result($id);
    }

    private function answerPoll(array $args): array
    {
        $poll = $this->poll($args);
        $this->option($poll, $args);
        if (!in_array($args['answer'], Slots::ANSWERS, true)) {
            $this->check(['answer' => 'Use yes, maybe or no.']);
        }
        if (!$this->quorumPolls->answer($poll['project_id'], $poll['id'], $args['option_id'], $args['answer'], $error)) {
            $this->refuse($error);
        }
        return $this->result($poll['id']);
    }

    private function updatePoll(array $args): array
    {
        return $this->change($this->poll($args, 'manage'), $args, 'edit');
    }

    private function schedulePoll(array $args): array
    {
        $poll = $this->poll($args, 'schedule');
        $this->option($poll, $args);
        if ($poll['status'] !== 'open' && $poll['final_option_id'] !== $args['option_id']) {
            $this->refuse('Reopen the poll before scheduling another time.');
        }
        return $this->change($poll, $args, 'schedule');
    }

    private function change(array $poll, array $args, string $action): array
    {
        $input = ['option' => $args['option_id'] ?? 0, 'length' => $args['length_minutes'] ?? $poll['length'],
            'times' => $this->times($args['times'] ?? [])] + $args + $poll;
        if (!$this->quorumPolls->change($poll['project_id'], $poll['id'], $action, $args['revision'], $input, $errors, $notice)) {
            $this->explain($errors);
            $this->refuse('The poll was not changed. Read it again first.');
        }
        return $this->result($poll['id'])
            + ($notice === null ? [] : ['notice' => str_replace('Create the task', 'Create the task on the poll page', $notice)]);
    }

    /** Throws the model's messages under the argument names of the tool. */
    private function explain(array $errors): void
    {
        if (isset($errors['stale'])) {
            $this->refuse('The poll has changed since that revision, so nothing was saved. Read it again first.');
        }
        if (isset($errors['form'])) {
            $this->refuse($errors['form']);
        }
        $named = [];
        foreach ($errors as $field => $message) {
            $named[$field === 'length' ? 'length_minutes' : preg_replace('/^time\.(\d+)$/', 'times[$1]', $field)] = $message;
        }
        $this->check($named);
    }

    /**
     * The form's date and time rows for starts with an offset. The form reads them in the caller's timezone, where a
     * time without its offset would silently mean something else.
     */
    private function times(array $starts): array
    {
        $zone = $this->quorumPolls->zoneName();
        $rows = [];
        $errors = [];
        foreach (array_values($starts) as $i => $start) {
            $at = preg_match(self::START, $start, $part)
                ? DateTimeImmutable::createFromFormat('!Y-m-d H:i P', "$part[1] $part[2] $part[3]") : false;
            if (!$at || $at->format('Y-m-d H:i') !== "$part[1] $part[2]") {
                $errors["times[$i]"] = 'Use a start with its offset, such as 2031-01-14T14:00-05:00.';
                continue;
            }
            $local = $at->setTimezone(new DateTimeZone($zone));
            $rows[] = $row = ['date' => $local->format('Y-m-d'), 'time' => $local->format('H:i')];
            $ignored = [];
            $read = Slots::parse([$row], $zone, 0, $ignored);
            if ($read !== null && $read[0] !== $at->getTimestamp()) {
                $errors["times[$i]"] = "The clocks go back in $zone, and a poll can only hold the first of the two ".$row['time'].'. Pick another time.';
            }
        }
        $this->check($errors);
        return $rows;
    }

    /** The project's id, once the caller may do $action in it. */
    private function project(array $args, string $action): int
    {
        $this->caller();
        return $this->quorumPolls->allowed($args['project_id'], $action) ? $args['project_id'] : $this->deny();
    }

    /** The model's poll, once the caller may see it and, with $right, change it. */
    private function poll(array $args, string $right = ''): array
    {
        $this->caller();
        $poll = $this->quorumPolls->poll($this->quorumPolls->locate($args['poll_id']), $args['poll_id']) ?? $this->deny();
        // can.manage and can.schedule are about rights only, not about the poll's status.
        return $right === '' || $poll['can'][$right] ? $poll : $this->deny();
    }

    private function option(array $poll, array $args): void
    {
        if (!isset($poll['options'][$args['option_id']])) {
            $this->deny();
        }
    }

    private function result(int $id): array
    {
        $poll = $this->poll(['poll_id' => $id]);
        $item = Procedure::summary($poll);
        $mine = [];
        foreach ($item['options'] as &$option) {
            if (isset($poll['mine'][$option['id']])) {
                $mine[] = ['option_id' => $option['id'], 'answer' => $poll['mine'][$option['id']]];
            }
            if (count($option['answers']) > Polls::PENDING_LIMIT) {
                $option['answers'] = array_slice($option['answers'], 0, Polls::PENDING_LIMIT);
                $option['truncated'] = true;
            }
        }
        return ['item' => $item + ['my_answers' => $mine, 'can' => $poll['can'], 'revision' => $poll['revision']]];
    }
}
