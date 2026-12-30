<?php
use App\AppPluginsEnum;
use App\Service\UserAccess;
use Projects\Lib\CdeRole;

$groups = UserAccess::groups();
?>
<div id="user-access">
    <?php if ($user->hasRole('admin')) : ?>
        <p><?= h(__('Administrators inherit access to all projects and counters. Only explicit assignments are listed.')) ?></p>
    <?php endif; ?>
    <?php foreach ($assignments as $kind => $rows) :
        $project = $kind === 'project';
        $url = $this->Url->build(['action' => 'assignment', $user->id, $kind]);
        $search = $project ? __('Project number or title') : __('Counter title');
        $module = $project ? AppPluginsEnum::Projects : AppPluginsEnum::Documents;
    ?>
        <section id="<?= $kind ?>" data-url="<?= h($url) ?>" data-search="<?= h($search) ?>">
            <div class="access-heading">
                <h3><?= h($groups[$kind]) ?> <small><?= count($rows) ?></small></h3>
                <button type="button" class="btn filled" data-add>
                    <?= h($project ? __('Assign project') : __('Assign counter')) ?>
                </button>
            </div>
            <?php if ($rows && !$user->hasAccess($module)) : ?>
                <p><?= h(__('The module is disabled. Assignments are retained.')) ?></p>
            <?php endif; ?>
            <?php if (count($rows) > 8) : ?>
                <input type="search" class="browser-default" aria-label="<?= h($search) ?>" placeholder="<?= h($search) ?>">
            <?php endif; ?>
            <?php if (!$rows) : ?>
                <p><?= h(__('No assignments.')) ?></p>
            <?php else : ?>
                <div class="assigned-items">
                    <?php foreach ($rows as $item) : ?>
                        <div class="assigned-item">
                            <div>
                                <strong><?= h(trim(($item->no ?? '') . ' ' . $item->title)) ?></strong>
                                <?php if (!$item->active) : ?>
                                    (<?= h(__('Inactive')) ?>)
                                <?php endif; ?>
                                <?php if ($project) : ?>
                                    <div class="assignment-role">
                                        <?= h(implode(' · ', array_filter([
                                            CdeRole::labels()[$item->role ?? ''] ?? __d('projects', 'No CDE access'),
                                            $item->discipline,
                                            implode(', ', json_decode($item->stages ?? '[]', true) ?: []),
                                        ]))) ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <?= $this->Html->link(__('Manage access'), $url . '/' . $item->id, ['class' => 'manage-access']) ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    <dialog aria-labelledby="access-title" data-error="<?= h(__('Could not load data. Please try again.')) ?>"
        data-empty="<?= h(__('No matches.')) ?>" data-loading="<?= h(__('Loading…')) ?>">
        <div class="dialog-header">
            <button type="button" class="btn text" aria-label="<?= h(__('Close')) ?>">×</button>
            <h3 id="access-title"></h3>
        </div>
        <div class="access-content">
            <div class="access-picker">
                <input type="search" class="browser-default" autocomplete="off" aria-controls="access-results">
                <div id="access-results"></div>
            </div>
            <div role="status"></div>
            <div class="access-form"></div>
        </div>
    </dialog>
</div>
