<?php
use Kanboard\Plugin\Quorum\Model\Slots;

$e = static fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$list = fn (array $extra = []) => $this->url->href('QuorumController', 'index', $extra + ['plugin' => 'Quorum', 'project_id' => $projectId]);
$tabs = ['open' => 'Open', 'scheduled' => 'Scheduled', 'cancelled' => 'Cancelled'];
$when = static function (?int $ts) use ($zone): string {
    if ($ts === null) {
        return '';
    }
    [$day, $time] = Slots::local($ts, $zone);
    return $day.', '.$time;
};
?>
<div class="quorum quorum-list">
    <div class="quorum-line quorum-head">
        <h1><i class="fa fa-calendar-check-o" aria-hidden="true"></i> Quorum</h1>
        <?php if (count($projects) > 1): ?>
            <details class="quorum-project">
                <summary><?= $e($projects[$projectId] ?? 'Choose a project') ?></summary>
                <div>
                <?php foreach ($projects as $pid => $name): ?>
                    <a href="<?= $this->url->href('QuorumController', 'index', ['plugin' => 'Quorum', 'project_id' => $pid]) ?>"<?= $pid === $projectId ? ' aria-current="page"' : '' ?>><?= $e($name) ?></a>
                <?php endforeach ?>
                </div>
            </details>
        <?php elseif ($projectId): ?>
            <strong class="quorum-project-name"><?= $e($projects[$projectId] ?? '') ?></strong>
        <?php endif ?>
    </div>

    <?php if (!$projectId): ?>
        <p class="quorum-empty">Join an active project to find a time with its people.</p>
    <?php else: ?>
        <?php if ($canCreate): ?>
            <details class="quorum-new"<?= $empty || $draft ? ' open' : '' ?>>
                <summary><i class="fa fa-plus" aria-hidden="true"></i> New poll</summary>
                <?php if ($draft): ?>
                    <p class="quorum-alert" role="alert"><?= $e($draft['errors']['form'] ?? $draft['errors']['key'] ?? 'Poll not created. Check the marked fields.') ?></p>
                <?php endif ?>
                <form method="post" class="quorum-form" action="<?= $this->url->href('QuorumController', 'save', ['plugin' => 'Quorum', 'project_id' => $projectId]) ?>">
                    <?= $this->form->csrf() ?>
                    <input type="hidden" name="key" value="<?= $e($key) ?>">
                    <?= $this->render('Quorum:form', [
                        'values' => $draft['values'] ?? [], 'errors' => $draft['errors'] ?? [], 'zone' => $zone, 'rows' => 3, 'new' => true,
                    ]) ?>
                    <div class="quorum-span"><button class="btn btn-blue" type="submit">Create poll</button></div>
                </form>
            </details>
        <?php endif ?>

        <nav class="quorum-tabs" aria-label="Poll status">
            <?php foreach ($tabs as $value => $label): ?>
                <a href="<?= $list($value === 'open' ? [] : ['status' => $value]) ?>"<?= $status === $value ? ' aria-current="page"' : '' ?>><?= $label ?></a>
            <?php endforeach ?>
        </nav>

        <?php if (!$rows): ?>
            <p class="quorum-empty"><?= $status === 'open'
                ? ($canCreate ? 'No open polls. Start one with New poll.' : 'No open polls in this project.')
                : ($status === 'scheduled' ? 'Nothing scheduled yet.' : 'No cancelled polls.') ?></p>
        <?php endif ?>

        <ul class="quorum-cards">
            <?php foreach ($rows as $row): ?>
                <li>
                    <a class="quorum-card" href="<?= $this->url->href('QuorumController', 'show', ['plugin' => 'Quorum', 'project_id' => $projectId, 'poll_id' => $row['id']]) ?>">
                        <span class="quorum-card-title"><?= $e($row['title']) ?></span>
                        <?php if ($row['needs_answer']): ?><span class="quorum-pill quorum-pill-accent">Needs your answer</span><?php endif ?>
                        <span class="quorum-card-meta">
                            <?php if ($row['status'] === 'scheduled' && $row['starts_at'] !== null): ?>
                                <i class="fa fa-check" aria-hidden="true"></i> <?= $e($when($row['starts_at'])) ?>
                            <?php elseif ($row['times']): ?>
                                <?= $row['times'] === 1 ? '1 time' : (int)$row['times'].' times' ?>
                                · <?= $e($when($row['first'])) ?><?= $row['times'] > 1 ? ' to '.$e($when($row['last'])) : '' ?>
                            <?php endif ?>
                            · <?= $row['answered'] === 1 ? '1 person answered' : (int)$row['answered'].' people answered' ?>
                            <?php if ($row['organizer'] !== null): ?>· by <?= $e($row['organizer']) ?><?php endif ?>
                        </span>
                    </a>
                </li>
            <?php endforeach ?>
        </ul>
        <?php if ($offset || $more): ?>
            <nav class="quorum-line quorum-pager" aria-label="More polls">
                <?php if ($offset): ?><a href="<?= $list(['status' => $status, 'offset' => max(0, $offset - Kanboard\Plugin\Quorum\Model\Polls::PAGE_SIZE)]) ?>">← Newer</a><?php endif ?>
                <?php if ($more): ?><a href="<?= $list(['status' => $status, 'offset' => $offset + Kanboard\Plugin\Quorum\Model\Polls::PAGE_SIZE]) ?>">Older →</a><?php endif ?>
            </nav>
        <?php endif ?>
    <?php endif ?>
</div>
