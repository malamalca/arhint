<?php
declare(strict_types=1);

use Projects\Lib\AuthorityWorkflow;
use Projects\Lib\KnowledgeBase\KbRenderer;

/**
 * Open deadlines of the overview and of the procedures.
 *
 * @var \App\View\AppView $this
 * @var \Projects\Model\Entity\Project $project
 * @var array<int, array<string, mixed>> $deadlines
 * @var array<string, true>|null $kbLinked Deadlines in the calendar of the user, null without a calendar.
 */
$renderer = new KbRenderer();
$canEdit = $this->getCurrentUser()->hasRole('editor');
$rows = [];
foreach ($deadlines as $deadline) {
    $links = '';
    if (isset($deadline['item'])) {
        $item = $deadline['item'];
        $text = (string)preg_replace('#^<p>(.*)</p>$#s', '$1', trim($renderer->markdown($item->text)));
        $links = $this->ProjectDashboard->post(
            __d('projects', 'Done'),
            ['controller' => 'ProjectsKnowledge', 'action' => 'resolve', $project->id],
            ['item_id' => $item->id],
        );
        if ($kbLinked !== null && $item->date !== null) {
            $links .= sprintf(
                '<a href="#" class="kb-calendar" data-item="%s" data-linked="%d"></a>',
                h($item->id),
                isset($kbLinked[$item->id]) ? 1 : 0,
            );
        }
    } else {
        $case = $deadline['case'];
        $text = $this->Html->link($case->title, [
            'controller' => 'ProjectsAuthorities', 'action' => 'view', $case->id,
        ]) . ' · ' . h(AuthorityWorkflow::kinds()[$deadline['event']->kind]);
        if ($canEdit) {
            $links = $this->ProjectDashboard->popupLink(
                __d('projects', 'Record procedure event'),
                ['controller' => 'ProjectsAuthorities', 'action' => 'event', $case->id],
                [
                    'title' => $case->title . ' · ' . __d('projects', 'Record procedure event'),
                    'focus' => '#authority-event-kind',
                    'reload' => true,
                ],
            );
        }
    }
    $rows[] = '<li><div class="grow"><b>' .
        h($deadline['date'] ? $this->ProjectDashboard->day($deadline['date']) : __d('projects', 'No date')) . '</b> ' .
        $this->ProjectDashboard->due($deadline['days']) . '<div>' . $text . '</div>' .
        '<div class="pd-links">' . $links . '</div></div></li>';
}
echo $this->ProjectDashboard->rows($rows, 6, __d('projects', 'All deadlines ({0})', count($rows)));
