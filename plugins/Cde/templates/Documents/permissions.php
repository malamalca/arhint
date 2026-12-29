<?php
declare(strict_types=1);

use Projects\Lib\CdeRole;

/** @var \App\View\AppView $this */
$id = $project->id;
$roles = CdeRole::labels();
$modes = [
    'preview' => __d('cde', 'Dry run only. No NAS changes.'),
    'disabled' => __d('cde', 'Managed access is off.'),
    'applied' => __d('cde', 'Managed groups and folder permissions synchronized.'),
    'error' => __d('cde', 'Synchronization failed. Check the NAS task log.'),
];
$checks = [
    'verified' => __d('cde', 'Verified by DSM'),
    'missing' => __d('cde', 'Username not found in DSM'),
    'blocked' => __d('cde', 'Disabled or restricted DSM account'),
    'changed' => __d('cde', 'DSM identity changed. Check and relink.'),
    'error' => __d('cde', 'DSM verification failed'),
];
?>
<section class="permissions">
    <div class="tools">
        <h1><?= h(__d('cde', 'Team and permissions')) ?></h1>
        <?= $this->Html->link(__d('cde', 'Back to documents'), [
            'action' => 'index', $id, '?' => ['stage' => $stage],
        ]) ?>
    </div>
    <div class="tools">
        <?= $this->Html->link(__d('cde', 'Manage project members'), [
            'plugin' => 'Projects', 'controller' => 'Projects', 'action' => 'view', $id, '?' => ['tab' => 'users'],
        ]) ?>
    </div>
    <div class="message">
        <strong><?= h(__d('cde', 'SMB permission preview')) ?></strong> · <code><?= h($path) ?></code>
        <p><?= h($space->smb_sync
            ? __d('cde', 'Automatic SMB updates enabled. Saved changes go to the NAS on its next scheduled run.')
            : __d('cde', 'Automatic SMB updates are off.')) ?></p>
        <p>
            <?= h(__d(
                'cde',
                'Only listed WIP folders get read/write access. Parent folders allow navigation only. No ' .
                'Shared, Published or Archive access is planned.',
            )) ?>
        </p>
        <p role="status"><?= h(!$configured ? __d('cde', 'Configure the DSM task to verify accounts.')
            : ($fresh ? $modes[$report['mode']] : __d('cde', 'Waiting for a current DSM report.'))) ?>
            <?php if ($report) : ?>
                · <?= h(date('d.m.Y H:i', $report['time'])) ?>
            <?php endif; ?>
        </p>
        <?php if ($project->active && ($ready || $space->smb_sync)) : ?>
            <?= $this->Form->create(null, ['url' => ['action' => 'permissions', $id]]) ?>
            <?= $this->Form->hidden('version', ['value' => $plan['version']]) ?>
            <?= $this->Form->hidden('sync', ['value' => $space->smb_sync ? '0' : '1']) ?>
            <?= $this->Form->button($space->smb_sync
                ? __d('cde', 'Disable sync and withdraw managed access')
                : __d('cde', 'Enable automatic SMB updates')) ?>
            <?= $this->Form->end() ?>
        <?php endif; ?>
    </div>
    <p>
        <?= h(__d(
            'cde',
            'Link an existing personal DSM username once for all projects. Check it in DSM before saving. ' .
            'Include it in each project separately.',
        )) ?>
    </p>
    <details class="directory">
        <summary><?= h(__d('cde', 'Choose usernames from a DSM export')) ?></summary>
        <p>
            <?= h(__d(
                'cde',
                'Select a UTF-8 CSV with usernames in the first column and a header row. The file stays in ' .
                'your browser.',
            )) ?>
        </p>
        <input type="file" id="dsm-export" accept=".csv,text/csv" aria-label="DSM CSV">
        <span role="status" data-loaded="<?= h(__d('cde', 'Usernames available')) ?>"
            data-invalid="<?= h(__d('cde', 'Check the CSV format and file size (maximum 5 MB).')) ?>"></span>
        <datalist id="dsm-users"></datalist>
    </details>
    <?php foreach ($rows as $userId => $row) :
        $user = $row['user'];
        $account = $row['account'];
        $url = ['action' => 'permissions', $id, $userId];
        $role = $row['role'];
        ?>
        <section class="participant" id="user-<?= h($userId) ?>">
            <div class="identity">
                <strong><?= h($user->name) ?></strong>
                <span><?= h($user->username) ?></span>
                <span>
                    <?= h($role ? trim($roles[$role->value] . ' ' . $row['discipline']) : __d('cde', 'No CDE role.')) ?>
                </span>
                <?php if ($account) : ?>
                    <span>
                        <?= h($fresh
                            ? $checks[$report['accounts'][$account->id]] : __d('cde', 'Verification pending')) ?>
                    </span>
                <?php endif; ?>
            </div>
            <?php if (!$project->active) : ?>
                <p><?= h($account->username ?? '—') ?></p>
            <?php else : ?>
                <?= $this->Form->create(null, ['url' => $url, 'class' => 'account-link', 'autocomplete' => 'off']) ?>
                <?= $this->Form->hidden('account_id', ['value' => $account->id ?? '']) ?>
                <label>
                    <?= h(__d('cde', 'Synology username')) ?>
                    <?php if ($account) : ?>
                        <strong><?= h($account->username) ?></strong>
                    <?php else : ?>
                        <?= $this->Form->text('username', [
                            'required' => true, 'maxlength' => 64, 'list' => 'dsm-users', 'id' => 'nas-' . $userId,
                        ]) ?>
                    <?php endif; ?>
                </label>
                <?php if (!$row['reason'] || $row['enabled']) : ?>
                    <label><?= $this->Form->checkbox('enabled', [
                        'checked' => $row['enabled'], 'id' => 'plan-' . $userId,
                    ]) ?><?= h(__d('cde', 'Include in this SMB plan')) ?></label>
                <?php endif; ?>
                <?= $this->Form->button($account ? __d('cde', 'Save changes') : __d('cde', 'Link account')) ?>
                <?= $this->Form->end() ?>
                <?php if ($row['grants']) : ?>
                    <div class="grants">
                        <?php foreach ($row['grants'] as $grant) : ?>
                            <div>
                                <code><?= h($grant['group']) ?></code>
                                <span><?= h(__d('cde', 'Read/write')) ?></span>
                                <div><?= h($grant['path']) ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else : ?>
                    <p class="state"><?= h(__d('cde', 'No SMB access planned.')) ?>
                        <?= h($row['reason'] ?? ($account
                            ? __d('cde', 'Portal only') : __d('cde', 'No linked account.'))) ?>
                    </p>
                <?php endif; ?>
                <?php if ($account) : ?>
                    <details class="unlink">
                        <summary><?= h(__d('cde', 'Unlink account')) ?></summary>
                        <p>
                            <?= h(__d(
                                'cde',
                                'This removes the link and all SMB plans for this account across projects. The ' .
                                'DSM account stays unchanged.',
                            )) ?>
                        </p>
                        <?= $this->Form->create(null, ['url' => $url]) ?>
                        <?= $this->Form->hidden('account_id', ['value' => $account->id]) ?>
                        <?= $this->Form->hidden('unlink', ['value' => '1']) ?>
                        <?= $this->Form->button(__d('cde', 'Unlink from all projects')) ?>
                        <?= $this->Form->end() ?>
                    </details>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
</section>
