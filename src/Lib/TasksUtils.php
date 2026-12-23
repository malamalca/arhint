<?php
declare(strict_types=1);

namespace App\Lib;

use App\Controller\AppController;
use App\Model\Entity\Task;
use Cake\Datasource\ResultSetInterface;
use Cake\I18n\Date;
use Cake\ORM\TableRegistry;

/**
 * Helpers for the tasks card on the dashboard and the tasks list.
 */
class TasksUtils
{
    /**
     * Session key of the dashboard card filter.
     */
    public const SESSION_FILTER = 'Tasks.dashboardFilter';

    /**
     * Due filters available on the dashboard card.
     *
     * @var array<string>
     */
    public const DUE_FILTERS = ['overdue', 'today', 'tomorrow', 'morethan2days', 'empty'];

    /**
     * Titles of the due filters.
     *
     * @return array<string, string>
     */
    public static function dueFilterTitles(): array
    {
        return [
            'overdue' => __d('tasks', 'Overdue'),
            'today' => __d('tasks', 'Today'),
            'tomorrow' => __d('tasks', 'Tomorrow'),
            'morethan2days' => __d('tasks', 'Later'),
            'empty' => __d('tasks', 'No Due Date'),
        ];
    }

    /**
     * Returns a valid card filter from request data.
     *
     * @param array<string, mixed> $data Request data or stored filter.
     * @param array<string, mixed> $folders Folders of the company (id => entity).
     * @return array{due: string, folder: string, completed: bool}
     */
    public static function cardFilter(array $data, array $folders): array
    {
        $due = (string)($data['due'] ?? '');
        $folder = (string)($data['folder'] ?? '');

        return [
            'due' => in_array($due, self::DUE_FILTERS, true) ? $due : '',
            'folder' => isset($folders[$folder]) ? $folder : '',
            'completed' => !empty($data['completed']),
        ];
    }

    /**
     * Checks if any filter of the card is turned on.
     *
     * @param array{due: string, folder: string, completed: bool} $filter Card filter.
     * @return bool
     */
    public static function isFilterActive(array $filter): bool
    {
        return $filter['due'] !== '' || $filter['folder'] !== '' || $filter['completed'];
    }

    /**
     * Data of the dashboard card: filter, tasks, folders and users.
     *
     * @param \App\Controller\AppController $controller Controller.
     * @param array<string, mixed>|null $requestFilter New filter or null for the stored one.
     * @return array<string, mixed>
     */
    public static function cardData(AppController $controller, ?array $requestFilter = null): array
    {
        $user = $controller->getCurrentUser();
        $session = $controller->getRequest()->getSession();

        /** @var \App\Model\Table\TasksFoldersTable $TasksFolders */
        $TasksFolders = TableRegistry::getTableLocator()->get('TasksFolders');
        $folders = $TasksFolders->listForOwner((string)$user->get('company_id'));

        if ($requestFilter === null) {
            $filter = self::cardFilter((array)$session->read(self::SESSION_FILTER), $folders);
        } else {
            $filter = self::cardFilter($requestFilter, $folders);
            $session->write(self::SESSION_FILTER, $filter);
        }

        /** @var \App\Model\Table\UsersTable $UsersTable */
        $UsersTable = TableRegistry::getTableLocator()->get('Users');
        $users = $UsersTable->fetchForCompany((string)$user->get('company_id'));

        return [
            'filter' => $filter,
            'tasks' => self::fetchTasks($controller, $filter),
            'folders' => $folders,
            'users' => $users,
        ];
    }

    /**
     * Tasks of the current user for the card filter.
     *
     * @param \App\Controller\AppController $controller Controller.
     * @param array{due: string, folder: string, completed: bool} $filter Card filter.
     * @return \Cake\Datasource\ResultSetInterface<\App\Model\Entity\Task>
     */
    public static function fetchTasks(AppController $controller, array $filter): ResultSetInterface
    {
        /** @var \App\Model\Table\TasksTable $TasksTable */
        $TasksTable = TableRegistry::getTableLocator()->get('Tasks');

        $tableFilter = ['user' => $controller->getCurrentUser()->id];
        if ($filter['due'] !== '') {
            $tableFilter['due'] = $filter['due'];
        }
        if ($filter['folder'] !== '') {
            $tableFilter['folder'] = $filter['folder'];
        }
        // without "completed" the table returns open tasks and the ones completed in the last days
        if (!$filter['completed']) {
            $tableFilter['completed'] = 'notyet';
        }

        $params = $TasksTable->filter($tableFilter);

        $query = $controller->Authorization->applyScope($TasksTable->find(), 'index')
            ->where($params['conditions'] ?? [])
            ->contain(['TasksFolders']);

        /** @var \App\Model\Table\TasksFoldersTable $TasksFolders */
        $TasksFolders = TableRegistry::getTableLocator()->get('TasksFolders');
        $defaultFolderId = $TasksFolders->defaultFor((string)$controller->getCurrentUser()->get('company_id'))->id;

        // tasks of the default folder first, open tasks first, then by due date (no due date last)
        return $query
            ->orderByAsc($query->expr()->case()->when(['TasksFolders.id' => $defaultFolderId])->then(0)->else(1))
            ->orderByAsc('TasksFolders.sort')
            ->orderByAsc('TasksFolders.title')
            ->orderByAsc($query->expr('Tasks.completed IS NOT NULL'))
            ->orderByAsc($query->expr('Tasks.deadline IS NULL'))
            ->orderByAsc('Tasks.deadline')
            ->orderByDesc('Tasks.priority')
            ->orderByAsc('Tasks.created')
            ->all();
    }

    /**
     * Label and state of the task's due date.
     *
     * @param \App\Model\Entity\Task $task Task entity.
     * @return array{label: string, state: string}|null
     */
    public static function dueInfo(Task $task): ?array
    {
        if (empty($task->deadline)) {
            return null;
        }

        $deadline = $task->deadline->format('Y-m-d');
        $today = Date::today();

        if ($deadline === $today->format('Y-m-d')) {
            return ['label' => __d('tasks', 'Today'), 'state' => 'today'];
        }
        if ($deadline === $today->addDays(1)->format('Y-m-d')) {
            return ['label' => __d('tasks', 'Tomorrow'), 'state' => 'soon'];
        }
        if ($deadline === $today->subDays(1)->format('Y-m-d')) {
            return ['label' => __d('tasks', 'Yesterday'), 'state' => empty($task->completed) ? 'overdue' : 'past'];
        }

        $date = new Date($deadline);
        $format = $date->year === $today->year ? 'EEE, d. M.' : 'd. M. yyyy';
        $label = (string)$date->i18nFormat($format);

        if ($deadline < $today->format('Y-m-d')) {
            return ['label' => $label, 'state' => empty($task->completed) ? 'overdue' : 'past'];
        }

        return ['label' => $label, 'state' => $deadline <= $today->addDays(7)->format('Y-m-d') ? 'soon' : 'later'];
    }

    /**
     * Who created the task for whom, as seen by the current user; null for own tasks.
     *
     * @param \App\Model\Entity\Task $task Task entity.
     * @param array<string, mixed> $users Users of the company (id => entity).
     * @param string $currentUserId Current user id.
     * @return string|null
     */
    public static function assignment(Task $task, array $users, string $currentUserId): ?string
    {
        $name = fn(?string $id): string => $id && isset($users[$id])
            ? (string)$users[$id]->name
            : __d('tasks', 'Unknown');

        if (empty($task->tasker_id)) {
            // own tasks for anyone are the usual case and need no label
            return $task->user_id == $currentUserId
                ? null
                : __d('tasks', 'From {0}, for anyone', $name($task->user_id));
        }

        if ($task->tasker_id != $currentUserId) {
            return __d('tasks', 'For {0}', $name($task->tasker_id));
        }

        if ($task->user_id != $currentUserId) {
            return __d('tasks', 'From {0}', $name($task->user_id));
        }

        return null;
    }
}
