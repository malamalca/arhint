<?php
use Projects\Lib\CdeRole;

$this->assign('title', __('Manage access'));
$this->Html->css('users', ['block' => 'css']);
$project = $kind === 'project';
$options = [
    'class' => 'browser-default no-autoinit',
    'type' => 'select',
    'templates' => ['formGroup' => '{{label}}{{input}}'],
];
?>
<div class="assignment-editor">
    <strong><?= h(trim(($target->no ?? '') . ' ' . $target->title)) ?></strong>
    <p><?= h($user->name) ?></p>
    <?php if (!empty($failed)) : ?>
        <p role="alert"><?= h(__('Could not save access. Check the selected values.')) ?></p>
    <?php endif; ?>
    <?php if ($project || !$target->link_id) : ?>
        <?= $this->Form->create($member, ['type' => 'post', 'url' => [
            'action' => 'assignment', $user->id, $kind, $target->id,
        ]]) ?>
        <?php if ($project) : ?>
            <?= $this->Form->control('cde_role', $options + [
                'empty' => __d('projects', 'No CDE access'),
                'label' => __d('projects', 'CDE role'),
                'options' => CdeRole::labels(),
            ]) ?>
            <div class="cde-options">
                <?= $this->Form->control('cde_discipline', $options + [
                    'empty' => '—',
                    'label' => __d('projects', 'CDE discipline (required for contributors)'),
                    'options' => array_combine($disciplines, $disciplines),
                ]) ?>
                <p><?= h(__d('projects', 'CDE stages')) ?></p>
                <div class="stage-options">
                    <?php $codes = array_keys(CdeRole::stages()); ?>
                    <?= $this->Form->multiCheckbox('cde_stages', array_combine($codes, $codes)) ?>
                </div>
                <?= $this->Form->error('cde_stages') ?>
            </div>
        <?php endif; ?>
        <p><?= h($project ? __('Saving enables the Projects module.') : __('Saving enables the Documents module.')) ?></p>
        <?= $this->Form->button(__('Save')) ?>
        <?= $this->Form->end() ?>
    <?php endif; ?>
    <?php if ($target->link_id) : ?>
        <?= $this->Form->create(null, [
            'url' => ['action' => 'revoke', $user->id, $kind, $target->id],
            'data-confirm' => $project ? __('Remove this membership including its CDE role?') : __('Remove this assignment?'),
        ]) ?>
        <?= $this->Form->button(__('Remove assignment')) ?>
        <?= $this->Form->end() ?>
    <?php endif; ?>
</div>
