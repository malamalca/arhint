<?php
declare(strict_types=1);

/**
 * Users with access to the project, for administrators.
 *
 * @var \App\View\AppView $this
 * @var \Projects\Model\Entity\Project $project Project with users.
 */
$rows = [];
foreach ($project->users as $user) {
    $role = \Projects\Lib\CdeRole::labels()[$user->_joinData->cde_role ?? ''] ?? '';
    $rows[] = '<li>' . $this->ProjectDashboard->avatar($user->name) . '<div class="grow">' . h($user->name) .
        ($role ? ' · ' . h(trim($role . ' ' . $user->_joinData->cde_discipline)) : '') .
        '<div class="pd-links">' . $this->Html->link(
            __d('projects', 'Edit'),
            ['action' => 'user', $project->id, $user->id],
        ) . $this->ProjectDashboard->post(
            __d('projects', 'Resend login instructions'),
            ['action' => 'resendInstructions', $project->id, $user->id],
            [],
            ['confirm' => __d('projects', 'A new password link will be sent to {0}. Continue?', $user->name)],
        ) . $this->ProjectDashboard->post(
            __d('projects', 'Delete'),
            ['action' => 'deleteUser', $project->id, $user->id],
            [],
            ['confirm' => __('Are you sure you want to delete this item?')],
        ) . '</div></div></li>';
}
echo $this->ProjectDashboard->rows($rows, 6, __d('projects', 'All users ({0})', count($rows)));
