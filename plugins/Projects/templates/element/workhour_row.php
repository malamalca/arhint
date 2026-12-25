<?php
declare(strict_types=1);

use Cake\I18n\Date;
use Cake\Routing\Router;
use Projects\Lib\ProjectsFuncs;
?>

<div class="panel-row">
    <div class="checkbox"><?= !$canEdit ? '' : $this->Form->checkbox('ids[]', ['value' => $workhour->id, 'hiddenField' => false]); ?></div>
    <div class="status"><?= empty($workhour->dat_confirmed) ? '&nbsp;' : '<i class="material-icons red-text text-lighten-2">beenhere</i>' ?></div>
    <div class="title">
        <?php if ($workhour->is_running) : ?>
            <strong><?= h(__d('projects', 'Timer running')) ?></strong>
        <?php endif; ?>
        <?= $canEdit && !$workhour->is_running ? $this->Html->link(
            $workhour->descript ?: __d('projects', 'Edit'),
            ['action' => 'edit', $workhour->id, '?' => ['redirect' => Router::url(null, true)]],
        ) : h($workhour->descript) ?>
        <div class="details">
        <?php
            $descriptData = [];
            if (!empty($workhour->project)) {
                $descriptData[] = $this->Html->image('/projects/img/home-16.svg') . ' ' . h((string)$workhour->project);
            }
            if (!empty($workhour->user)) {
                $descriptData[] = $this->Html->image('/projects/img/person-16.svg') . ' ' . h((string)$workhour->user->name);
            }
            $descriptData[] = $this->Html->image('/projects/img/calendar-16.svg') . ' ' . h($workhour->started?->nice());
            $descriptData[] = $this->Html->image('/projects/img/clock-16.svg') . ' ' . $this->Arhint->durationNice($workhour->duration);

            echo implode(' · ', $descriptData);
        ?>
        </div>
    </div>
</div>
