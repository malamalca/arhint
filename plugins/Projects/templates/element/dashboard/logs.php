<?php
declare(strict_types=1);

use App\Lib\HtmlSanitizer;
use Projects\Lib\ProjectLogGroups;

/**
 * Log of the project: notes one by one, automatic entries joined per day.
 *
 * @var \App\View\AppView $this
 * @var array{entries: array<int, \App\Model\Entity\Log>, total: int} $logs
 * @var array<string, string> $names Names of users.
 */
$maxAutomatic = 3;
$user = $this->getCurrentUser();
$rows = [];
foreach (ProjectLogGroups::group($logs['entries']) as $group) {
    $first = $group['logs'][0];
    if ($group['automatic']) {
        $lines = array_map(
            fn($log): string => '<div>' . HtmlSanitizer::clean((string)$log->descript) . '</div>',
            $group['logs'],
        );
        $more = count($lines) - $maxAutomatic;
        $rows[] = '<li class="top"><span class="pd-avatar auto"><i class="material-icons">sync</i></span>' .
            '<div class="grow"><div class="pd-small muted">' . h(__d('projects', 'Automatic')) . ' · ' .
            h($this->ProjectDashboard->day($first->created)) . '</div>' .
            implode('', array_slice($lines, 0, $maxAutomatic)) . ($more <= 0 ? '' :
                '<details class="pd-more"><summary>' . h(__d('projects', 'and {0} more', $more)) . '</summary>' .
                implode('', array_slice($lines, $maxAutomatic)) . '</details>') . '</div></li>';
        continue;
    }

    $name = $names[$first->user_id] ?? null;
    $links = '';
    if ($user->hasRole('admin') || $user->id == $first->user_id) {
        $links = '<div class="pd-links">' . $this->ProjectDashboard->popupLink(
            __d('projects', 'edit'),
            ['controller' => 'ProjectsLogs', 'action' => 'edit', $first->id],
            [
                'title' => __d('projects', 'Edit Log'),
                'focus' => '.ProseMirror, #projects-logs-descript:visible',
            ],
        ) . $this->ProjectDashboard->post(
            __d('projects', 'delete'),
            ['controller' => 'ProjectsLogs', 'action' => 'delete', $first->id],
            [],
            ['confirm' => __d('projects', 'Are you sure you want to delete this log?')],
        ) . '</div>';
    }
    $rows[] = '<li class="top">' . $this->ProjectDashboard->avatar($name) . '<div class="grow">' .
        '<div class="pd-small muted">' . h((string)$name) . ' · ' .
        h((string)$first->created?->i18nFormat('d. M. yyyy HH:mm')) . '</div>' .
        '<div class="pd-text">' . HtmlSanitizer::clean((string)$first->descript) . '</div>' . $links . '</div></li>';
}
echo $this->ProjectDashboard->rows($rows, 5, __d('projects', 'Older logs'));
if ($logs['total'] > count($logs['entries'])) {
    echo '<p class="pd-small muted">' . h(__d(
        'projects',
        'Showing the last {0} of {1} logs.',
        count($logs['entries']),
        $logs['total'],
    )) . '</p>';
}
