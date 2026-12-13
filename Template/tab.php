<?php if (!empty($project['id']) && $this->app->quorumPolls->allowed((int)$project['id'], 'view')): ?>
<li <?= $this->app->checkMenuSelection('QuorumController') ?>>
    <?= $this->url->icon('calendar-check-o', t('Quorum'), 'QuorumController', 'index', ['plugin' => 'Quorum', 'project_id' => $project['id']], false, 'view-quorum', t('Find a time with the project')) ?>
</li>
<?php endif ?>
