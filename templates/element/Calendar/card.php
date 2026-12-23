<?php
/**
 * Calendar card on the dashboard (contents of the panel #dashboard-calendar), reloaded by calendar.js.
 *
 * By default the events from today until the Friday of the next week are shown; the filter popup
 * changes the period and the calendar, or picks one day in the mini month grid.
 *
 * @var \App\View\AppView $this
 * @var array{range: string, date: string, kind: string} $filter
 * @var \Cake\I18n\Date $from First day shown.
 * @var \Cake\I18n\Date $to Last day shown.
 * @var iterable<\App\Model\Entity\Event> $events
 * @var \Cake\I18n\Date $month First day of the month in the mini grid.
 * @var \Cake\I18n\Date $gridFrom
 * @var \Cake\I18n\Date $gridTo
 * @var array<string, int> $eventDays
 */

use App\Lib\CalendarUtils;
use Cake\I18n\Date;

$rangeTitles = CalendarUtils::rangeTitles();
$isFiltered = CalendarUtils::isFilterActive($filter);
$redirect = $this->Url->build('/', ['fullBase' => true]);
$todayKey = Date::today()->format('Y-m-d');

// group by the day the event is shown on: an event that started before the period is shown on its first day
$fromKey = $from->format('Y-m-d');
$groups = [];
$count = 0;
foreach ($events as $event) {
    if (empty($event->dat_start)) {
        continue;
    }
    $day = max($event->dat_start->format('Y-m-d'), $fromKey);
    $groups[$day][] = $event;
    $count++;
}
ksort($groups);

$summary = [];
if ($filter['date'] !== '') {
    $summary[] = CalendarUtils::dayTitle($filter['date']);
} elseif ($filter['range'] !== CalendarUtils::DEFAULT_RANGE) {
    $summary[] = $rangeTitles[$filter['range']];
}
if ($filter['kind'] === 'public') {
    $summary[] = __d('calendar', 'Company calendar');
}

$addUrl = $this->Url->build([
    'plugin' => false,
    'controller' => 'Events',
    'action' => 'edit',
    '?' => array_filter(['date' => $filter['date'], 'redirect' => $redirect]),
]);
?>
<div class="calendar-card"
    data-card-url="<?= h($this->Url->build(['plugin' => false, 'controller' => 'Events', 'action' => 'card'])) ?>"
    data-month-url="<?= h($this->Url->build(['plugin' => false, 'controller' => 'Events', 'action' => 'month'])) ?>">

    <div class="calendar-card-head">
        <h5>
            <?= h(__d('calendar', 'Calendar')) ?>
            <span class="calendar-count"<?= $count ? '' : ' hidden' ?>><?= $count ?></span>
        </h5>
        <div class="calendar-card-tools">
            <button type="button" class="calendar-tool calendar-filter-toggle<?= $isFiltered ? ' is-active' : '' ?>"
                aria-expanded="false" aria-pressed="<?= $isFiltered ? 'true' : 'false' ?>"
                title="<?= h(__d('calendar', 'Filter')) ?>">
                <i class="material-icons">filter_list</i>
            </button>
            <button type="button" class="calendar-tool calendar-info" aria-haspopup="dialog"
                aria-controls="calendar-links" aria-label="<?= h(__d('calendar', 'Calendar links')) ?>"
                title="<?= h(__d('calendar', 'Calendar links')) ?>">
                <i class="material-icons" aria-hidden="true">info_outline</i>
            </button>
            <?= $this->Html->link(
                '<i class="material-icons">open_in_new</i>',
                ['plugin' => false, 'controller' => 'Events', 'action' => 'index', '?' => array_filter(['kind' => $filter['kind']])],
                ['class' => 'calendar-tool', 'escape' => false, 'title' => __d('calendar', 'Calendar')],
            ) ?>
        </div>
        <?= $this->element('Calendar/links') ?>

        <form class="calendar-filter" hidden>
            <input type="hidden" name="date" value="<?= h($filter['date']) ?>">
            <fieldset class="calendar-filter-range">
                <legend><?= h(__d('calendar', 'Period')) ?></legend>
                <?php foreach ($rangeTitles as $value => $title) : ?>
                    <label class="calendar-chip">
                        <input type="radio" name="range" value="<?= h($value) ?>"<?= $filter['date'] === '' && $filter['range'] === $value ? ' checked' : '' ?>>
                        <span><?= h($title) ?></span>
                    </label>
                <?php endforeach; ?>
            </fieldset>

            <label class="calendar-filter-kind">
                <span class="calendar-filter-label"><?= h(__d('calendar', 'Calendar')) ?></span>
                <select name="kind" class="browser-default">
                    <option value=""><?= h(__d('calendar', 'My calendar')) ?></option>
                    <option value="public"<?= $filter['kind'] === 'public' ? ' selected' : '' ?>><?= h(__d('calendar', 'Company calendar')) ?></option>
                </select>
            </label>

            <span class="calendar-filter-label"><?= h(__d('calendar', 'Day')) ?></span>
            <div class="calendar-mini-holder">
                <?= $this->element('Calendar/month', compact('filter', 'month', 'gridFrom', 'gridTo', 'eventDays')) ?>
            </div>

            <div class="calendar-filter-actions">
                <button type="button" class="btn-flat calendar-filter-reset"><?= h(__d('calendar', 'Clear filter')) ?></button>
            </div>
        </form>
    </div>

    <?php if ($summary) : ?>
        <div class="calendar-card-summary">
            <span><?= h(implode(' · ', $summary)) ?></span>
            <button type="button" class="calendar-filter-reset" title="<?= h(__d('calendar', 'Clear filter')) ?>">
                <i class="material-icons">close</i>
            </button>
        </div>
    <?php endif; ?>

    <div class="calendar-card-list">
        <?php if (!$groups) : ?>
            <p class="calendar-card-empty">
                <?= h($filter['date'] !== '' ? __d('calendar', 'No events on this day.') : __d('calendar', 'No events in this period.')) ?>
            </p>
        <?php endif; ?>

        <?php foreach ($groups as $day => $dayEvents) : ?>
            <div class="calendar-day-group<?= $day === $todayKey ? ' is-today' : '' ?>">
                <div class="calendar-day-title"><?= h(CalendarUtils::dayTitle((string)$day)) ?></div>
                <ul class="calendar-items">
                    <?php foreach ($dayEvents as $event) : ?>
                        <?= $this->element('Calendar/item', ['event' => $event, 'redirect' => $redirect, 'filter' => $filter]) ?>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($filter['kind'] !== 'public') : ?>
    <div class="calendar-card-foot">
        <a href="<?= h($addUrl) ?>" class="btn-flat calendar-add">
            <i class="material-icons">add</i><?= h(__d('calendar', 'Add Event')) ?>
        </a>
    </div>
    <?php endif; ?>
</div>
