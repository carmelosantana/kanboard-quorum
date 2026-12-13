<?php
namespace Kanboard\Plugin\Quorum\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;
use Kanboard\Plugin\Quorum\Model\Polls;
use Kanboard\Plugin\Quorum\Model\Slots;

final class QuorumController extends BaseController
{
    /** The project's polls, one status tab at a time, with the New poll panel. */
    public function index(array $draft = []): void
    {
        $model = $this->quorumPolls;
        $projects = $model->projects();
        $projectId = $this->request->getIntegerParam('project_id', (int)array_key_first($projects));
        if ($projectId && (!isset($projects[$projectId]) || !$model->allowed($projectId, 'view'))) {
            throw new AccessForbiddenException();
        }
        $status = $this->request->getStringParam('status', 'open');
        $status = in_array($status, Polls::STATUSES, true) ? $status : 'open';
        $offset = max(0, min(1000000, $this->request->getIntegerParam('offset')));
        $more = false;
        $rows = $projectId ? $model->page($projectId, $status, $offset, $more) : [];
        $canCreate = $projectId && $model->allowed($projectId, 'create');
        $empty = $projectId && !$rows && $status === 'open' && !$offset
            && !$this->db->table('quorum_polls')->eq('project_id', $projectId)->exists();
        $zone = $model->zoneName();
        $key = $draft['values']['key'] ?? '';
        $key = is_string($key) && preg_match('/^[0-9a-f]{32}$/D', $key) ? $key : bin2hex(random_bytes(16));
        $title = t('Quorum');
        $this->response->html($this->helper->layout->app('Quorum:index', compact(
            'title', 'projects', 'projectId', 'status', 'offset', 'more', 'rows', 'canCreate', 'empty', 'zone', 'key', 'draft'
        )));
    }

    /** One poll. */
    public function show(array $edit = [], ?string $message = null): void
    {
        $model = $this->quorumPolls;
        $projectId = $this->request->getIntegerParam('project_id');
        if (!$model->allowed($projectId, 'view')) {
            throw new AccessForbiddenException();
        }
        $poll = $model->poll($projectId, $this->request->getIntegerParam('poll_id'));
        if (!$poll) {
            throw new PageNotFoundException();
        }
        $undo = $this->request->getIntegerParam('undo');
        $undo = $poll['can']['manage'] && $poll['status'] === 'open' && !empty($poll['options'][$undo]['withdrawn']) ? $undo : 0;
        $zone = $model->zoneName();
        $timeFormat = $this->dateParser->getUserTimeFormat() ?: 'H:i';
        $projectName = $this->quorumPolls->projects()[$projectId] ?? '';
        $title = $poll['title'].' · '.t('Quorum');
        $this->response->html($this->helper->layout->app('Quorum:poll', compact(
            'title', 'poll', 'projectId', 'projectName', 'zone', 'timeFormat', 'edit', 'message', 'undo'
        )));
    }

    private function post(): int
    {
        $project = $this->request->getIntegerParam('project_id');
        if (!$this->request->isPost() || !$this->quorumPolls->allowed($project, 'view')) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
        return $project;
    }

    private function field(string $key): mixed
    {
        $value = $this->request->getRawValue($key);
        return is_array($value) ? $value : (is_scalar($value) ? (string)$value : '');
    }

    private function showUrl(int $project, int $poll, array $extra = [], string $anchor = 'quorum-poll'): string
    {
        return $this->helper->url->to('QuorumController', 'show',
            ['plugin' => 'Quorum', 'project_id' => $project, 'poll_id' => $poll] + $extra, $anchor);
    }

    /** The text of a rejected edit, to copy back. Not translated: it is the user's own words. */
    private static function typed(array $input): string
    {
        $text = static fn (string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        $times = [];
        foreach (is_array($input['times'] ?? null) ? $input['times'] : [] as $row) {
            $at = is_array($row) ? trim(implode(' ', array_filter([$row['date'] ?? '', $row['time'] ?? ''], 'is_string'))) : '';
            if ($at !== '') {
                $times[] = $at;
            }
        }
        $parts = array_filter([
            $text('title') !== '' ? 'Title: '.$text('title') : '',
            $text('note') !== '' ? 'Note: '.$text('note') : '',
            $times ? 'Times: '.implode(', ', $times) : '',
        ]);
        return $parts ? 'Not saved, copy what you need. '.implode(' · ', $parts) : '';
    }

    public function save(): void
    {
        $project = $this->post();
        if (!$this->quorumPolls->allowed($project, 'create')) {
            throw new AccessForbiddenException();
        }
        $input = [];
        foreach (['title', 'note', 'length', 'key', 'times'] as $key) {
            $input[$key] = $this->field($key);
        }
        $errors = [];
        $duplicate = false;
        $id = $this->quorumPolls->create($project, $input, $errors, $duplicate);
        if (!$id) {
            $this->index(['values' => $input, 'errors' => $errors]);
            return;
        }
        $this->flash->success($duplicate ? t('This poll was already created. Here it is.') : t('Poll created. Share it with the project.'));
        $this->response->redirect($this->showUrl($project, $id));
    }

    public function answer(): void
    {
        $project = $this->post();
        $poll = $this->request->getIntegerParam('poll_id');
        $option = (int)$this->field('option');
        $answer = $this->field('answer');
        $error = null;
        $ok = $this->quorumPolls->answer($project, $poll, $option, is_string($answer) ? $answer : '', $error);
        if ($this->request->isAjax()) {
            $this->show([], $ok ? null : $error);
            return;
        }
        if (!$ok) {
            $this->flash->failure(t($error ?? 'Your answer was not saved.'));
        }
        $this->response->redirect($this->showUrl($project, $poll, [], $ok ? 'time-'.$option : 'quorum-poll'));
    }

    public function update(): void
    {
        $model = $this->quorumPolls;
        $project = $this->post();
        $id = $this->request->getIntegerParam('poll_id');
        $operation = $this->field('operation');
        if (!is_string($operation) || !in_array($operation, Polls::ACTIONS, true)) {
            throw new AccessForbiddenException();
        }
        $poll = $this->db->table('quorum_polls')->eq('id', $id)->eq('project_id', $project)->findOne();
        $need = in_array($operation, ['schedule', 'task'], true) ? 'schedule' : 'manage';
        if ($poll && !$model->allowed($project, $need, $poll)) {
            throw new AccessForbiddenException();
        }
        $input = [];
        foreach (['title', 'note', 'length', 'times', 'option'] as $key) {
            $input[$key] = $this->field($key);
        }
        $errors = [];
        $notice = null;
        $ok = $model->change($project, $id, $operation, (int)$this->field('revision'), $input, $errors, $notice);
        if (!$ok && $operation === 'edit' && $poll && !isset($errors['missing'])) {
            $current = $this->db->table('quorum_polls')->columns('revision', 'status')->eq('id', $id)->findOne();
            if (($current['status'] ?? '') === 'open') {
                $this->show(['values' => $input, 'errors' => $errors, 'revision' => (int)$current['revision']]);
                return;
            }
            // The poll was scheduled or cancelled meanwhile, so there is no Edit form to keep the text in: say why and
            // repeat what was typed, after a redirect so a reload cannot post it again.
            $this->flash->failure(t(reset($errors) ?: 'Only open polls can be edited.').' '.self::typed($input));
            $this->response->redirect($this->showUrl($project, $id));
            return;
        }
        if (!$ok) {
            $this->flash->failure(t(reset($errors) ?: 'Nothing changed. Reload the page and try again.'));
        } elseif ($notice !== null) {
            $this->flash->failure(t($notice));
        } else {
            $done = [
                'edit' => 'Poll saved.', 'withdraw' => 'Time withdrawn.', 'restore' => 'Time restored.',
                'schedule' => 'Scheduled. The task is on the board.', 'task' => 'The task is on the board.',
                'reopen' => 'Poll reopened. Answers are unlocked.', 'cancel' => 'Poll cancelled. Reopen it to undo.',
                'delete' => 'Poll deleted.',
            ];
            if ($operation !== 'withdraw') {
                $this->flash->success(t($done[$operation]));
            }
        }
        if (($ok && $operation === 'delete') || isset($errors['missing'])) {
            $this->response->redirect($this->helper->url->to('QuorumController', 'index',
                ['plugin' => 'Quorum', 'project_id' => $project, 'status' => 'cancelled']));
            return;
        }
        $extra = $ok && $operation === 'withdraw' ? ['undo' => (int)$input['option']] : [];
        $this->response->redirect($this->showUrl($project, $id, $extra));
    }
}
