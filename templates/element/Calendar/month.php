<?php
/**
 * Mini month grid in the filter of the calendar card: days with events are marked, a click on a day
 * shows only its events in the card (calendar.js).
 *
 * @var \App\View\AppView $this
 * @var array{range: string, date: string, kind: string} $filter
 * @var \Cake\I18n\Date $month First day of the month.
 * @var \Cake\I18n\Date $gridFrom First day of the grid.
 * @var \Cake\I18n\Date $gridTo Last day of the grid.
 * @var array<string, int> $eventDays Number of events by day (Y-m-d).
 */

use Cake\I18n\Date;

$todayKey = Date::today()->format('Y-m-d');
$monthQuery = fn(Date $date): string => http_build_query(array_filter([
    'month' => $date->format('Y-m'),
    'kind' => $filter['kind'],
    'date' => $filter['date'],
]));
?>
<div class="calendar-mini" data-month="<?= h($month->format('Y-m')) ?>">
    <div class="calendar-mini-head">
        <button type="button" class="calendar-tool calendar-mini-nav"
            data-query="<?= h($monthQuery($month->subMonths(1))) ?>" title="<?= h(__d('calendar', 'Previous month')) ?>">
            <i class="material-icons">chevron_left</i>
        </button>
        <span class="calendar-mini-title"><?= h((string)$month->i18nFormat('LLLL yyyy')) ?></span>
        <button type="button" class="calendar-tool calendar-mini-nav"
            data-query="<?= h($monthQuery($month->addMonths(1))) ?>" title="<?= h(__d('calendar', 'Next month')) ?>">
            <i class="material-icons">chevron_right</i>
        </button>
    </div>

    <div class="calendar-mini-grid">
        <?php for ($i = 0; $i < 7; $i++) : ?>
            <span class="calendar-mini-weekday"><?= h((string)$gridFrom->addDays($i)->i18nFormat('EEEEEE')) ?></span>
        <?php endfor; ?>
        <?php for ($day = $gridFrom; $day <= $gridTo; $day = $day->addDays(1)) : ?>
            <?php
            $key = $day->format('Y-m-d');
            $count = $eventDays[$key] ?? 0;
            $classes = ['calendar-mini-day'];
            if ($day->month !== $month->month) {
                $classes[] = 'is-other-month';
            }
            if ($key === $todayKey) {
                $classes[] = 'is-today';
            }
            if ($key === $filter['date']) {
                $classes[] = 'is-selected';
            }
            if ($count) {
                $classes[] = 'has-events';
            }
            $title = (string)$day->i18nFormat('d. M. yyyy');
            if ($count) {
                $title .= ' · ' . __dn('calendar', '{0} event', '{0} events', $count, $count);
            }
            ?>
            <button type="button" class="<?= implode(' ', $classes) ?>" data-date="<?= h($key) ?>"
                title="<?= h($title) ?>"<?= $key === $filter['date'] ? ' aria-pressed="true"' : '' ?>>
                <?= $day->day ?>
            </button>
        <?php endfor; ?>
    </div>
</div>
