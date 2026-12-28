<?php
declare(strict_types=1);

use Cde\Lib\StageLayout;

/** @var \App\View\AppView $this */
$report = $space->integrity_report;
$areas = ['_CDE_STORAGE'];
foreach (StageLayout::read($space->stages) as $layout) {
    $areas[] = $layout['folder'] . '/02_SHARED';
    $areas[] = $layout['folder'] . '/03_PUBLISHED';
}
$errors = [
    'record' => __d('cde', 'Inconsistent revision record'),
    'unreadable' => __d('cde', 'Missing, unreadable or wrong size'),
    'unregistered' => __d('cde', 'Unexpected file'),
    'incomplete' => __d('cde', 'Check incomplete'),
    'checksum' => __d('cde', 'Checksum mismatch'),
    'inactive' => __d('cde', 'Stage unavailable'),
];
?>
<section class="integrity">
    <h2><?= h(__d('cde', 'File integrity')) ?></h2>
    <p><?= h(__d('cde', 'Reads all protected versions and current releases. No files are modified.')) ?></p>
    <?= $this->Form->postButton(__d('cde', 'Verify files'), ['action' => 'verify', $id]) ?>
    <?php if ($report) : ?>
        <p class="message <?= $report['count'] ? 'error' : 'authorized' ?>">
            <?= h(date('d.m.Y H:i', $report['time'])) ?> ·
            <?= h(__d('cde', '{0} verified · {1} issues', $report['checked'], $report['count'])) ?>
        </p>
        <?php foreach ($report['issues'] as [$type, $path]) : ?>
            <p><?= h($errors[$type]) ?> · <code><?= h($path) ?></code></p>
        <?php endforeach; ?>
    <?php endif; ?>
    <h2><?= h(__d('cde', 'Protected folder permissions')) ?></h2>
    <p><?= h(__d('cde', 'DSM checks folder rules. Verify effective SMB access and child overrides separately.')) ?></p>
    <?php if (isset($space->smb_report['time'])) : ?>
        <small><?= h(date('d.m.Y H:i', $space->smb_report['time'])) ?></small>
    <?php endif; ?>
    <?php foreach ($areas as $area) : ?>
        <?php $status = $space->smb_report['protected'][$area] ?? 'unknown'; ?>
        <p class="acl-status <?= h($status) ?>"><code><?= h($area) ?></code>
            <?= h(match ($status) {
                'risk' => __d('cde', 'Review permissions'),
                'clear' => __d('cde', 'No conflicting rule detected'),
                default => __d('cde', 'Unverified'),
            }) ?>
        </p>
    <?php endforeach; ?>
</section>
