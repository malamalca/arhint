<?php
declare(strict_types=1);

namespace App\Lib;

use App\Controller\AppController;
use App\Model\Entity\Event;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\TableRegistry;

class CalendarUtils
{
    /**
     * Session key of the filter of the dashboard card.
     */
    public const SESSION_FILTER = 'Calendar.dashboardFilter';

    /**
     * Default period of the dashboard card: from today until the Friday of the next week.
     */
    public const DEFAULT_RANGE = 'friday';

    /**
     * Maximum number of events in the dashboard card.
     */
    public const CARD_LIMIT = 50;

    /**
     * Periods of the dashboard card.
     *
     * @return array<string, string>
     */
    public static function rangeTitles(): array
    {
        return [
            'today' => __d('calendar', 'Today'),
            'friday' => __d('calendar', 'Until next Friday'),
            '30days' => __d('calendar', 'Next 30 days'),
        ];
    }

    /**
     * Normalized filter of the dashboard card.
     *
     * @param array<string, mixed> $data Query or session data.
     * @return array{range: string, date: string, kind: string}
     */
    public static function cardFilter(array $data): array
    {
        $range = (string)($data['range'] ?? '');
        if (!isset(self::rangeTitles()[$range])) {
            $range = self::DEFAULT_RANGE;
        }

        $date = (string)($data['date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !Date::parseDate($date, 'yyyy-MM-dd')) {
            $date = '';
        }

        $kind = ($data['kind'] ?? '') === 'public' ? 'public' : '';

        return ['range' => $range, 'date' => $date, 'kind' => $kind];
    }

    /**
     * Is the filter of the card different from the default one.
     *
     * @param array{range: string, date: string, kind: string} $filter Card filter.
     * @return bool
     */
    public static function isFilterActive(array $filter): bool
    {
        return $filter['range'] !== self::DEFAULT_RANGE || $filter['date'] !== '' || $filter['kind'] !== '';
    }

    /**
     * First and last day shown by the card.
     *
     * @param array{range: string, date: string, kind: string} $filter Card filter.
     * @return array{0: \Cake\I18n\Date, 1: \Cake\I18n\Date}
     */
    public static function period(array $filter): array
    {
        if ($filter['date'] !== '') {
            $day = new Date($filter['date']);

            return [$day, $day];
        }

        $today = Date::today();

        return match ($filter['range']) {
            'today' => [$today, $today],
            '30days' => [$today, $today->addDays(29)],
            // Friday of the next week
            default => [$today, $today->startOfWeek()->addDays(11)],
        };
    }

    /**
     * Calendar the card shows: the user's own or the company one.
     *
     * @param \App\Controller\AppController $controller Controller.
     * @param array{range: string, date: string, kind: string} $filter Card filter.
     * @return string
     */
    public static function calendarId(AppController $controller, array $filter): string
    {
        $user = $controller->getCurrentUser();

        return (string)($filter['kind'] === 'public' ? $user->get('company_id') : $user->get('id'));
    }

    /**
     * Data of the dashboard card. With $requestFilter the filter is changed and stored in the session.
     *
     * @param \App\Controller\AppController $controller Controller.
     * @param array<string, mixed>|null $requestFilter Filter from the request.
     * @param \Cake\I18n\Date|null $miniMonth Month of the mini grid; the month of the selected day by default.
     * @return array<string, mixed>
     */
    public static function cardData(
        AppController $controller,
        ?array $requestFilter = null,
        ?Date $miniMonth = null,
    ): array {
        $session = $controller->getRequest()->getSession();
        if ($requestFilter === null) {
            $filter = self::cardFilter((array)$session->read(self::SESSION_FILTER));
        } else {
            $filter = self::cardFilter($requestFilter);
            $session->write(self::SESSION_FILTER, $filter);
        }

        [$from, $to] = self::period($filter);
        $calendarId = self::calendarId($controller, $filter);

        /** @var \App\Model\Table\EventsTable $EventsTable */
        $EventsTable = TableRegistry::getTableLocator()->get('Events');
        $query = self::overlapping(
            $controller->Authorization->applyScope($EventsTable->find(), 'index'),
            $calendarId,
            $from,
            $to,
        )->limit(self::CARD_LIMIT);

        // from today on only the events that have not ended yet
        if ($filter['date'] === '') {
            $query->andWhere(['OR' => ['Events.dat_end >=' => DateTime::now(), 'Events.all_day' => true]]);
        }

        $month = $miniMonth ?? new Date($filter['date'] !== '' ? $filter['date'] : 'today');

        return [
            'filter' => $filter,
            'from' => $from,
            'to' => $to,
            'events' => $query->all(),
        ] + self::monthData($controller, $month, $calendarId);
    }

    /**
     * Data of the mini month grid: days with events are marked.
     *
     * @param \App\Controller\AppController $controller Controller.
     * @param \Cake\I18n\Date $month Any day of the month.
     * @param string $calendarId Calendar id.
     * @return array{month: \Cake\I18n\Date, gridFrom: \Cake\I18n\Date, gridTo: \Cake\I18n\Date, eventDays: array<string, int>}
     */
    public static function monthData(AppController $controller, Date $month, string $calendarId): array
    {
        $month = $month->startOfMonth();
        // the grid shows whole weeks
        $gridFrom = $month->startOfWeek();
        $gridTo = $month->endOfMonth()->endOfWeek();

        /** @var \App\Model\Table\EventsTable $EventsTable */
        $EventsTable = TableRegistry::getTableLocator()->get('Events');
        $events = self::overlapping(
            $controller->Authorization->applyScope($EventsTable->find(), 'index'),
            $calendarId,
            $gridFrom,
            $gridTo,
        )->all();

        $eventDays = [];
        /** @var \App\Model\Entity\Event $event */
        foreach ($events as $event) {
            foreach (self::eventDays($event, $gridFrom, $gridTo) as $day) {
                $eventDays[$day] = ($eventDays[$day] ?? 0) + 1;
            }
        }

        return ['month' => $month, 'gridFrom' => $gridFrom, 'gridTo' => $gridTo, 'eventDays' => $eventDays];
    }

    /**
     * Limits the query to events of the calendar that overlap the days from $from to $to (both included).
     *
     * An all day event ends at the midnight of its last day, other events end at their time.
     *
     * @param \Cake\ORM\Query\SelectQuery $query Events query.
     * @param string $calendarId Calendar id (user id).
     * @param \Cake\I18n\Date $from First day.
     * @param \Cake\I18n\Date $to Last day.
     * @return \Cake\ORM\Query\SelectQuery
     */
    public static function overlapping(SelectQuery $query, string $calendarId, Date $from, Date $to): SelectQuery
    {
        return $query
            ->where([
                'Events.calendar_id' => $calendarId,
                'Events.dat_start <' => $to->addDays(1),
                'OR' => [
                    'Events.dat_end >' => $from,
                    'AND' => ['Events.all_day' => true, 'Events.dat_end >=' => $from],
                ],
            ])
            ->orderBy(['Events.dat_start' => 'ASC', 'Events.all_day' => 'DESC', 'Events.title' => 'ASC']);
    }

    /**
     * Days (Y-m-d) on which the event takes place.
     *
     * @param \App\Model\Entity\Event $event Event entity.
     * @param \Cake\I18n\Date $from First day of interest.
     * @param \Cake\I18n\Date $to Last day of interest.
     * @return array<string>
     */
    public static function eventDays(Event $event, Date $from, Date $to): array
    {
        if (empty($event->dat_start)) {
            return [];
        }
        $start = new Date($event->dat_start->format('Y-m-d'));
        $endAt = $event->dat_end ?? $event->dat_start;
        $end = new Date($endAt->format('Y-m-d'));
        // an event that ends at midnight does not take place on that day
        if (!$event->all_day && $endAt->format('H:i:s') === '00:00:00' && $end > $start) {
            $end = $end->subDays(1);
        }

        if ($start < $from) {
            $start = $from;
        }
        if ($end > $to) {
            $end = $to;
        }

        $days = [];
        for ($day = $start; $day <= $end; $day = $day->addDays(1)) {
            $days[] = $day->format('Y-m-d');
        }

        return $days;
    }

    /**
     * Title of a day: today, tomorrow or the weekday with the date.
     *
     * @param string $day Day as Y-m-d.
     * @return string
     */
    public static function dayTitle(string $day): string
    {
        $today = Date::today();
        if ($day === $today->format('Y-m-d')) {
            return __d('calendar', 'Today');
        }
        if ($day === $today->addDays(1)->format('Y-m-d')) {
            return __d('calendar', 'Tomorrow');
        }

        $date = new Date($day);

        return (string)$date->i18nFormat($date->year === $today->year ? 'EEEE, d. M.' : 'EEEE, d. M. yyyy');
    }

    /**
     * Time of the event as shown in lists: "All day", "10:00 – 11:00" or with dates when it lasts more days.
     *
     * @param \App\Model\Entity\Event $event Event entity.
     * @return string
     */
    public static function timeLabel(Event $event): string
    {
        $start = $event->dat_start;
        if (empty($start)) {
            return '';
        }
        $end = $event->dat_end ?? $start;
        $sameDay = $start->format('Y-m-d') === $end->format('Y-m-d');

        if ($event->all_day) {
            return $sameDay
                ? __d('calendar', 'All day')
                : __d('calendar', 'All day') . ' · ' . __d('calendar', 'until {0}', $end->i18nFormat('d. M.'));
        }

        if ($sameDay) {
            return $start->format('H:i') . ' – ' . $end->format('H:i');
        }

        return $start->i18nFormat('d. M. HH:mm') . ' – ' . $end->i18nFormat('d. M. HH:mm');
    }
}
