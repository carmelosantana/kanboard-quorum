<?php
use Kanboard\Plugin\Quorum\Model\Slots;

$e = static fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$base = ['plugin' => 'Quorum', 'project_id' => $projectId, 'poll_id' => $poll['id']];
$updateUrl = $this->url->href('QuorumController', 'update', $base);
$answerUrl = $this->url->href('QuorumController', 'answer', $base);
$otherZone = $poll['zone'] !== $zone;
$span = static function (array $o, string $in, string $format): array {
    [$day, $from] = Slots::local($o['starts_at'], $in, $format);
    [$endDay, $to] = Slots::local($o['ends_at'], $in, $format);
    return [$day, $from.'–'.$to.($endDay !== $day ? ' (+1 day)' : ''), $from];
};
$button = function (string $operation, string $label, array $hidden = [], string $class = 'btn') use ($e, $updateUrl, $poll): string {
    $html = '<form method="post" class="quorum-inline" action="'.$updateUrl.'">'.$this->form->csrf()
        .'<input type="hidden" name="operation" value="'.$e($operation).'">'
        .'<input type="hidden" name="revision" value="'.(int)$poll['revision'].'">';
    foreach ($hidden as $name => $value) {
        $html .= '<input type="hidden" name="'.$e($name).'" value="'.$e($value).'">';
    }
    return $html.'<button type="submit" class="'.$e($class).'">'.$label.'</button></form>';
};
$active = array_filter($poll['options'], static fn ($o) => !$o['withdrawn']);
$withdrawn = array_filter($poll['options'], static fn ($o) => $o['withdrawn']);
$eligible = array_filter($active, static fn ($o) => !$o['past']);
$preselect = $poll['best'] ?? (array_key_first($eligible) ?? 0);
$labels = ['yes' => 'Yes', 'maybe' => 'Maybe', 'no' => 'No'];
$icons = ['yes' => 'check', 'maybe' => 'question', 'no' => 'times'];
$final = $poll['final_option_id'] ? ($poll['options'][$poll['final_option_id']] ?? null) : null;
$respondents = count($poll['people']);
?>
<div class="quorum quorum-poll" id="quorum-poll" data-revision="<?= (int)$poll['revision'] ?>">
    <a class="quorum-back" href="<?= $this->url->href('QuorumController', 'index', ['plugin' => 'Quorum', 'project_id' => $projectId] + ($poll['status'] === 'open' ? [] : ['status' => $poll['status']])) ?>">← <?= $e($projectName ?: 'All polls') ?></a>
    <div class="quorum-poll-head">
        <h1><?= $e($poll['title']) ?></h1>
        <p class="quorum-meta">
            <span class="quorum-pill quorum-status-<?= $e($poll['status']) ?>"><?= ['open' => 'Open', 'scheduled' => 'Scheduled', 'cancelled' => 'Cancelled'][$poll['status']] ?? '' ?></span>
            <?= $e(Slots::lengthLabel($poll['length'])) ?> ·
            organized by <?= $poll['organizer'] !== null ? $e($poll['organizer']) : 'a former member' ?>
        </p>
        <?php if ($poll['note'] !== ''): ?><p class="quorum-note"><?= $e($poll['note']) ?></p><?php endif ?>
    </div>

    <?php if ($message !== null): ?>
        <p class="quorum-alert" role="alert" tabindex="-1"><?= $e($message) ?></p>
    <?php endif ?>
    <?php if ($undo && isset($poll['options'][$undo])): [$uDay, $uSpan] = $span($poll['options'][$undo], $zone, $timeFormat); ?>
        <div class="quorum-callout" role="status">
            <span>Withdrew <?= $e($uDay.', '.$uSpan) ?>. Answers are kept.</span>
            <?= $button('restore', 'Undo', ['option' => $undo], 'quorum-link') ?>
        </div>
    <?php endif ?>

    <?php if ($poll['status'] === 'scheduled'): ?>
        <section class="quorum-banner" aria-label="Scheduled time">
            <p><i class="fa fa-calendar-check-o" aria-hidden="true"></i>
                <?php if ($final): [$fDay, $fSpan] = $span($final, $zone, $timeFormat); ?>
                    <strong>Scheduled for <?= $e($fDay.', '.$fSpan) ?></strong>
                <?php else: ?><strong>Scheduled</strong><?php endif ?>
            </p>
            <div class="quorum-line">
                <?php if ($poll['task']): ?>
                    <a href="<?= $this->url->href('TaskViewController', 'show', ['task_id' => $poll['task']['id'], 'project_id' => $projectId]) ?>">
                        <i class="fa fa-tasks" aria-hidden="true"></i> Task #<?= (int)$poll['task']['id'] ?> <?= $e($poll['task']['title']) ?><?= $poll['task']['open'] ? '' : ' (closed)' ?></a>
                <?php elseif ($poll['can']['schedule']): ?>
                    <span>No task on the board for this time.</span> <?= $button('task', 'Create the task', [], 'btn btn-blue') ?>
                <?php else: ?>
                    <span>No task on the board for this time.</span>
                <?php endif ?>
                <?php if ($poll['can']['manage']): ?><?= $button('reopen', 'Reopen', [], 'btn') ?><?php endif ?>
            </div>
        </section>
    <?php elseif ($poll['status'] === 'cancelled'): ?>
        <section class="quorum-banner quorum-banner-muted" aria-label="Cancelled">
            <p><strong>This poll was cancelled.</strong> Answers are kept.</p>
            <?php if ($poll['can']['manage']): ?>
                <div class="quorum-line">
                    <?= $button('reopen', 'Reopen', [], 'btn') ?>
                    <details class="quorum-confirm">
                        <summary>Delete poll</summary>
                        <p>Deletes the poll, its times and every answer. A task it created stays on the board.</p>
                        <?= $button('delete', 'Delete permanently', [], 'btn btn-red') ?>
                    </details>
                </div>
            <?php endif ?>
        </section>
    <?php endif ?>

    <p class="quorum-zone"><i class="fa fa-globe" aria-hidden="true"></i> Times in <?= $e($zone) ?><?= $otherZone ? ', with the organizer’s '.$e($poll['zone']).' beside them' : '' ?>.
        <?= $respondents === 1 ? '1 person has' : $respondents.' people have' ?> answered.</p>

    <ol class="quorum-times">
        <?php foreach ($active as $o): [$day, $times, $from] = $span($o, $zone, $timeFormat); $mine = $poll['mine'][$o['id']] ?? null; ?>
            <li id="time-<?= $o['id'] ?>" class="quorum-time<?= $o['id'] === $poll['best'] && $poll['status'] === 'open' ? ' is-best' : '' ?><?= $o['past'] ? ' is-past' : '' ?><?= $o['id'] === $poll['final_option_id'] ? ' is-final' : '' ?>">
                <div class="quorum-when">
                    <strong><?= $e($day) ?></strong>
                    <span class="quorum-clock"><?= $e($times) ?></span>
                    <?php if ($otherZone): [, , $orgFrom] = $span($o, $poll['zone'], $timeFormat); ?>
                        <small><?= $e($orgFrom.' in '.$poll['zone']) ?></small>
                    <?php endif ?>
                    <?php if ($o['id'] === $poll['final_option_id']): ?><span class="quorum-pill quorum-status-scheduled">Scheduled</span>
                    <?php elseif ($o['id'] === $poll['best'] && $poll['status'] === 'open'): ?><span class="quorum-pill quorum-pill-accent">Best so far</span><?php endif ?>
                    <?php if ($o['past']): ?><span class="quorum-pill">Past</span><?php endif ?>
                </div>
                <div class="quorum-tally" aria-label="<?= $e($o['yes'].' yes, '.$o['maybe'].' maybe, '.$o['no'].' no') ?>">
                    <span class="quorum-bar" aria-hidden="true">
                        <?php if ($respondents): ?>
                            <span class="quorum-bar-yes" style="width: <?= round(100 * $o['yes'] / $respondents, 2) ?>%"></span><span class="quorum-bar-maybe" style="width: <?= round(100 * $o['maybe'] / $respondents, 2) ?>%"></span>
                        <?php endif ?>
                    </span>
                    <span><?= (int)$o['yes'] ?> yes · <?= (int)$o['maybe'] ?> maybe · <?= (int)$o['no'] ?> no</span>
                </div>
                <?php if ($poll['can']['answer'] && !$o['past']): ?>
                    <form method="post" class="quorum-answer" action="<?= $answerUrl ?>" role="group" aria-label="<?= $e('Your answer for '.$day.', '.$from) ?>">
                        <?= $this->form->csrf() ?>
                        <input type="hidden" name="option" value="<?= $o['id'] ?>">
                        <?php foreach ($labels as $value => $label): ?>
                            <button type="submit" name="answer" value="<?= $value ?>" class="quorum-choice quorum-choice-<?= $value ?>" aria-pressed="<?= $mine === $value ? 'true' : 'false' ?>"><i class="fa fa-<?= $icons[$value] ?>" aria-hidden="true"></i> <?= $label ?></button>
                        <?php endforeach ?>
                    </form>
                <?php elseif ($mine !== null): ?>
                    <p class="quorum-mine">You said <?= $e(strtolower($labels[$mine])) ?>.</p>
                <?php endif ?>
                <?php if ($o['answers'] || ($poll['can']['manage'] && $poll['status'] === 'open')): ?>
                    <div class="quorum-line quorum-time-foot">
                        <?php if ($o['answers']): ?>
                            <details class="quorum-who">
                                <summary>Who answered</summary>
                                <ul>
                                    <?php foreach ($poll['people'] as $user => $name): if (!isset($o['answers'][$user])) continue; $a = $o['answers'][$user]; ?>
                                        <li><span class="quorum-dot quorum-dot-<?= $a ?>" aria-hidden="true"></span><?= $e($name) ?> <small><?= $labels[$a] ?></small></li>
                                    <?php endforeach ?>
                                </ul>
                            </details>
                        <?php endif ?>
                        <?php if ($poll['can']['manage'] && $poll['status'] === 'open' && count($active) > 1): ?>
                            <?= $button('withdraw', 'Withdraw', ['option' => $o['id']], 'quorum-link quorum-quiet') ?>
                        <?php endif ?>
                    </div>
                <?php endif ?>
            </li>
        <?php endforeach ?>
    </ol>

    <?php if ($poll['pending_total']): ?>
        <p class="quorum-pending"><strong>Not answered yet:</strong>
            <?= $e(implode(', ', array_slice($poll['pending'], 0, 12))) ?><?= $poll['pending_total'] > 12 ? ' and '.($poll['pending_total'] - 12).' more' : '' ?>.</p>
    <?php endif ?>

    <?php if ($poll['status'] === 'open' && $poll['can']['schedule'] && $eligible): ?>
        <section class="quorum-panel" aria-labelledby="quorum-schedule-title">
            <h2 id="quorum-schedule-title">Schedule</h2>
            <form method="post" class="quorum-line quorum-schedule" action="<?= $updateUrl ?>">
                <?= $this->form->csrf() ?>
                <input type="hidden" name="operation" value="schedule">
                <input type="hidden" name="revision" value="<?= (int)$poll['revision'] ?>">
                <label for="quorum-schedule-option" class="quorum-sr">Time to schedule</label>
                <select id="quorum-schedule-option" name="option">
                    <?php foreach ($eligible as $o): [$day, $times] = $span($o, $zone, $timeFormat); ?>
                        <option value="<?= $o['id'] ?>"<?= $o['id'] === $preselect ? ' selected' : '' ?>><?= $e($day.', '.$times.' · '.$o['yes'].' yes, '.$o['maybe'].' maybe') ?></option>
                    <?php endforeach ?>
                </select>
                <button type="submit" class="btn btn-blue">Schedule</button>
            </form>
            <p class="quorum-hint">Adds one task to the board at that time and locks answers until the poll is reopened.</p>
        </section>
    <?php endif ?>

    <?php if ($respondents): ?>
        <details class="quorum-panel quorum-grid-panel">
            <summary>All answers</summary>
            <div class="quorum-scroll" tabindex="0" role="region" aria-label="All answers">
                <table class="quorum-grid">
                    <thead><tr><th scope="col">Person</th>
                        <?php foreach ($active as $o): [$day, , $from] = $span($o, $zone, $timeFormat); ?><th scope="col"><?= $e($day) ?><br><?= $e($from) ?></th><?php endforeach ?>
                    </tr></thead>
                    <tbody>
                        <?php foreach ($poll['people'] as $user => $name): ?>
                            <tr><th scope="row"><?= $e($name) ?></th>
                                <?php foreach ($active as $o): $a = $o['answers'][$user] ?? null; ?>
                                    <td class="<?= $a ? 'quorum-cell-'.$a : '' ?>"><?= $a ? $labels[$a] : '<span aria-label="No answer">–</span>' ?></td>
                                <?php endforeach ?>
                            </tr>
                        <?php endforeach ?>
                    </tbody>
                </table>
            </div>
        </details>
    <?php endif ?>

    <?php if ($poll['can']['manage'] && $poll['status'] === 'open'): ?>
        <details class="quorum-panel quorum-manage"<?= $edit ? ' open' : '' ?>>
            <summary>Edit poll</summary>
            <?php if ($edit): ?>
                <p class="quorum-alert" role="alert"><?= $e($edit['errors']['stale'] ?? $edit['errors']['form'] ?? 'Not saved. Check the marked fields.') ?></p>
            <?php endif ?>
            <form method="post" class="quorum-form" action="<?= $updateUrl ?>">
                <?= $this->form->csrf() ?>
                <input type="hidden" name="operation" value="edit">
                <input type="hidden" name="revision" value="<?= (int)($edit['revision'] ?? $poll['revision']) ?>">
                <?= $this->render('Quorum:form', [
                    'values' => $edit['values'] ?? ['title' => $poll['title'], 'note' => $poll['note'], 'length' => (string)$poll['length']],
                    'errors' => $edit['errors'] ?? [], 'zone' => $zone, 'rows' => 1, 'new' => false,
                ]) ?>
                <div class="quorum-span"><button type="submit" class="btn btn-blue">Save poll</button></div>
            </form>
            <?php if ($withdrawn): ?>
                <h3>Withdrawn times</h3>
                <ul class="quorum-withdrawn">
                    <?php foreach ($withdrawn as $o): [$day, $times] = $span($o, $zone, $timeFormat); ?>
                        <li><span><?= $e($day.', '.$times) ?></span> <?= $button('restore', 'Restore', ['option' => $o['id']], 'quorum-link') ?></li>
                    <?php endforeach ?>
                </ul>
            <?php endif ?>
            <div class="quorum-line quorum-danger">
                <?= $button('cancel', 'Cancel poll', [], 'btn') ?>
                <small>Cancelling keeps every answer. Reopen undoes it.</small>
            </div>
        </details>
    <?php endif ?>
</div>
