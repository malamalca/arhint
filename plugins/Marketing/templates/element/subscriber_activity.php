<?php
/**
 * @var \App\View\AppView $this
 * @var \Cake\Datasource\Paging\PaginatedInterface $activity
 */
use Marketing\Model\Entity\MarketingSubscriber;

$types = [
    'added' => ['person_add', __d('marketing', 'Subscriber added')],
    'consent' => ['verified_user', __d('marketing', 'Consent recorded')],
    'sent' => ['send', __d('marketing', 'Message sent')],
    'click' => ['touch_app', __d('marketing', 'Link clicked')],
    'failed' => ['error_outline', __d('marketing', 'Sending failed')],
];
foreach (MarketingSubscriber::statuses() as $key => $label) {
    $types[$key] = [match ($key) {
        'subscribed' => 'check_circle',
        'unsubscribed' => 'remove_circle_outline',
        default => 'report_problem',
    }, $label];
}
?>
<h3><?= __d('marketing', 'Activity timeline') ?></h3>
<?php if (count($activity)) : ?>
    <ol class="marketing-timeline">
        <?php foreach ($activity as $item) :
            [$icon, $label] = $types[$item['kind']] ?? ['info', __d('marketing', 'Status')];
            $date = $item['created'];
            ?>
            <li class="event-<?= h($item['kind']) ?>">
                <i class="material-icons" aria-hidden="true"><?= $icon ?></i>
                <div>
                    <div class="event-heading">
                        <strong><?= $label ?></strong>
                        <time datetime="<?= h($date->format(DATE_ATOM)) ?>"><?= h($date->i18nFormat('d. M. yyyy HH:mm:ss')) ?></time>
                    </div>
                    <?php if ($item['campaign_id']) : ?>
                        <?= $this->Html->link($item['title'], [
                            'controller' => 'Campaigns', 'action' => 'view', $item['campaign_id'],
                        ]) ?>
                    <?php endif; ?>
                    <?php if ($item['detail']) : ?>
                        <small><?= h($item['detail']) ?></small>
                    <?php endif; ?>
                </div>
            </li>
        <?php endforeach; ?>
    </ol>
    <?= $this->element('Marketing.paginator', ['results' => $activity, 'anchor' => 'subscriber-activity']) ?>
<?php else : ?>
    <p><?= __d('marketing', 'No activity recorded.') ?></p>
<?php endif; ?>
