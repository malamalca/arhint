<?php
use App\Lib\CalendarUtils;
?>
<section class="calendar-event">
    <h4><?= h($event->title) ?></h4>
    <p><?= h($event->dat_start?->i18nFormat('d. M. yyyy')) ?> · <?= h(CalendarUtils::timeLabel($event)) ?></p>
    <?php if ($event->location) : ?>
        <p><?= h($event->location) ?></p>
    <?php endif; ?>
    <p><?= nl2br(h($event->body)) ?></p>
</section>
