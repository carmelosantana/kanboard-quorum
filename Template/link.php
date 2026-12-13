<?php if ($this->user->hasAccess('QuorumController', 'index')): ?>
<li><?= $this->url->icon('calendar-check-o', t('Quorum'), 'QuorumController', 'index', ['plugin' => 'Quorum']) ?></li>
<?php endif ?>
