<?php
/**
 * @var \App\View\AppView $this
 * @var array<string, array> $campaigns
 * @var array $totals
 * @var array $selected
 * @var int $available
 * @var int $days
 * @var string $sort
 */
$this->assign('title', __d('marketing', 'Dashboard'));
echo $this->Html->css('Marketing.analytics', ['timestamp' => 'force']);
$periods = [
    30 => __d('marketing', '30 days'), 90 => __d('marketing', '90 days'),
    365 => __d('marketing', '365 days'), 0 => __d('marketing', 'All time'),
];
$metrics = [
    'sent' => __d('marketing', 'Sent'),
    'clicked' => __d('marketing', 'With a click'),
    'unsubscribed' => __d('marketing', 'Unsubscribes'),
    'bounced' => __d('marketing', 'Bounced'),
    'failed' => __d('marketing', 'Failed'),
];
$percentage = fn($rate) => $rate === null ? '–' : $this->Number->format($rate, ['places' => 1]) . ' %';
$filters = ['days' => $days, 'sort' => $sort];
$sortLink = fn($key, $label) => $this->Html->link(
    $label . ($sort === $key ? ' ↓' : ''),
    ['?' => ['sort' => $key, 'days' => $days, 'campaigns' => $selected ? array_keys($campaigns) : []]],
);
?>
<section class="marketing-dashboard">
    <header>
        <h3><?= __d('marketing', 'Campaign comparison') ?> <span><?= count($campaigns) ?></span></h3>
        <div class="marketing-period" role="group" aria-label="<?= __d('marketing', 'Campaign start') ?>">
            <?php foreach ($periods as $value => $label) : ?>
                <?= $this->Html->link($label, ['?' => ['days' => $value, 'sort' => $sort]], [
                    'class' => 'btn-small ' . ($days === $value ? 'filled' : 'text'),
                    'aria-current' => $days === $value ? 'true' : null,
                ]) ?>
            <?php endforeach; ?>
        </div>
    </header>
    <?php if ($campaigns) : ?>
        <dl class="marketing-totals">
            <?php foreach ($metrics as $key => $label) : ?>
                <div class="metric-<?= $key ?>">
                    <dt><?= $label ?></dt>
                    <dd>
                        <?= $key === 'clicked' && !$totals['tracked'] ? '–' : $this->Number->format($totals[$key]) ?>
                        <?php if (isset($totals['rates'][$key])) : ?>
                            <small><?= $percentage($totals['rates'][$key]) ?></small>
                        <?php endif; ?>
                    </dd>
                </div>
            <?php endforeach; ?>
        </dl>
        <p><?= __d('marketing', 'Each sent message counts once. Click rates include only campaigns with tracking enabled.') ?></p>
        <form method="get">
            <input type="hidden" name="days" value="<?= $days ?>">
            <input type="hidden" name="sort" value="<?= $sort ?>">
            <div class="marketing-selection">
                <button class="btn-small tonal" type="submit"><?= __d('marketing', 'Compare selected') ?></button>
                <?php if ($selected) : ?>
                    <?= $this->Html->link(__d('marketing', 'Show all ({0})', $available), ['?' => $filters], ['class' => 'btn-small text']) ?>
                <?php endif; ?>
            </div>
            <div class="marketing-scroll">
                <table class="ledger-table">
                    <thead>
                        <tr>
                            <?php foreach (['started' => __d('marketing', 'Campaign')] + $metrics as $key => $label) : ?>
                                <th scope="col"<?= $sort === $key ? ' aria-sort="descending"' : '' ?>>
                                    <?= $sortLink($key, $label) ?>
                                </th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($campaigns as $id => $row) : ?>
                            <tr>
                                <td>
                                    <div class="marketing-campaign">
                                        <label>
                                            <input type="checkbox" name="campaigns[]" value="<?= h($id) ?>"
                                                aria-label="<?= h($row['name']) ?>"<?= $selected ? ' checked' : '' ?>>
                                            <span></span>
                                        </label>
                                        <div>
                                            <?= $this->Html->link($row['name'], ['controller' => 'Campaigns', 'action' => 'view', $id]) ?>
                                            <small><?= h($row['started']->i18nFormat('d. M. yyyy HH:mm')) ?></small>
                                        </div>
                                    </div>
                                </td>
                                <?php foreach ($metrics as $key => $label) : ?>
                                    <td class="metric-<?= $key ?>" data-label="<?= h($label) ?>">
                                        <?php if ($key === 'clicked' && !$row['tracking']) : ?>
                                            <span title="<?= __d('marketing', 'Tracking disabled') ?>">–</span>
                                        <?php else : ?>
                                            <?= $this->Number->format($row[$key]) ?>
                                            <?php if (isset($row['rates'][$key])) : ?>
                                                <small><?= $percentage($row['rates'][$key]) ?></small>
                                                <div class="metric-track" aria-hidden="true">
                                                    <div style="width:<?= min(100, round($row['rates'][$key], 2)) ?>%"></div>
                                                </div>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </form>
    <?php else : ?>
        <p><?= __d('marketing', 'No campaigns found.') ?></p>
        <?= $this->Html->link(__d('marketing', 'Campaigns'), ['controller' => 'Campaigns', 'action' => 'index'], ['class' => 'btn tonal']) ?>
    <?php endif; ?>
</section>
