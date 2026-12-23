<?php
/**
 * One event in the lists of the calendar card.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\Event $event
 * @var string $redirect Url to return to after editing.
 */

use App\Lib\CalendarUtils;
?>
<li class="calendar-item<?= $event->all_day ? ' is-all-day' : '' ?>">
    <span class="calendar-item-time"><?= h(CalendarUtils::timeLabel($event)) ?></span>
    <span class="calendar-item-body">
        <?= $this->Html->link(
            (string)($event->title ?? __d('calendar', 'N/A')),
            [
                'plugin' => false,
                'controller' => 'Events',
                'action' => $filter['kind'] === 'public' ? 'view' : 'edit',
                $event->id,
                '?' => ['redirect' => $redirect],
            ],
            ['class' => 'calendar-item-title'],
        ) ?>
        <?php if (!empty($event->location)) : ?>
            <span class="calendar-item-location">
                <i class="material-icons">place</i><?= h($event->location) ?>
            </span>
        <?php endif; ?>
    </span>
</li>
