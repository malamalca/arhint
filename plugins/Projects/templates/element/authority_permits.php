<?php
use Cake\I18n\Date;
use Projects\Lib\AuthorityType;
use Projects\Lib\AuthorityWorkflow;

/**
 * Applications for one type of permit: when it was submitted, what is still open and the decision.
 *
 * @var \App\View\AppView $this
 * @var \Cake\Datasource\EntityInterface $project
 * @var string $type
 * @var array<\Cake\Datasource\EntityInterface> $cases Cases of this type.
 * @var array<string, mixed> $summary
 */
$controller = 'ProjectsAuthorities';
$today = Date::today()->format('Y-m-d');
$states = AuthorityWorkflow::states();
$kinds = AuthorityWorkflow::kinds();
$canEdit = $this->getCurrentUser()->hasRole('editor');
$canSort = $canEdit && count($cases) > 1;
$addEventLabel = __d('projects', 'Record procedure event');
// The caption links the first document of the event, when there is one.
$documentLink = function ($event, string $caption): string {
    $firstLink = ($event->event_documents ?? [])[0] ?? null;

    return $firstLink && $firstLink->document ? $this->Html->link($caption, [
        'plugin' => 'Documents', 'controller' => 'Documents', 'action' => 'view', $firstLink->document_id,
    ]) : h($caption);
};
$day = fn($date): string => (string)$this->Time->i18nFormat($date, 'dd.MM.yyyy');
$rows = [];
foreach ($cases as $case) {
    $row = $summary['rows'][$case->id];
    $permit = $row['permit'];

    $title = ($canSort ?
        '<span class="authority-handle" title="' . h(__d('projects', 'Drag to change the order')) . '">&#8942;</span>' :
        '') . $this->Html->link($case->title, ['controller' => $controller, 'action' => 'view', $case->id]);
    if ($case->reference) {
        $title .= '<div class="small">' . h($case->reference) . '</div>';
    }
    $last = $row['last'];
    if ($last && $last->date_due && !in_array($last->kind, ['request', 'demand'], true)) {
        $overdue = $last->date_due->format('Y-m-d') < $today;
        $title .= '<div class="authority-deadline' . ($overdue ? ' overdue' : '') . '">' .
            '<strong>' . h($kinds[$last->kind]) . '</strong><br>' .
            h(__d('projects', 'Due')) . ': <strong>' . h($day($last->date_due)) . '</strong></div>';
    }

    // Every open request or demand stays visible until it is answered.
    $openHtml = '';
    foreach ($row['requests'] + $row['demands'] as $open) {
        $overdue = $open->date_due && $open->date_due->format('Y-m-d') < $today;
        $openHtml .= '<div class="authority-deadline' . ($overdue ? ' overdue' : '') . '"' .
            ($overdue ? ' title="' . h(__d('projects', 'Overdue')) . '"' : '') . '>' .
            '<strong>' . $documentLink($open, $kinds[$open->kind]) . '</strong>' .
            ($open->descript ? '<br>' . h($this->Text->truncate($open->descript, 80)) : '') .
            '<br>' . h(__d('projects', 'Due') . ': ' . ($open->date_due ? $day($open->date_due) : '—')) . '</div>';
    }

    $decisionHtml = '';
    if ($permit['received']) {
        $received = $permit['received'];
        $decisionHtml = '<div class="authority-receipt"><strong>' .
            $documentLink($received, $day($received->event_date)) . '</strong>';
        if ($permit['final']) {
            $decisionHtml .= '<div class="authority-validity">' .
                h(__d('projects', 'Final since') . ': ' . $day($permit['final']->event_date)) . '</div>';
        }
        if ($received->date_valid) {
            $expired = AuthorityWorkflow::isExpired($received);
            $decisionHtml .= '<div class="authority-validity' . ($expired ? ' expired' : '') . '">' .
                h($expired ? __d('projects', 'Validity expired') : __d('projects', 'Valid until')) . ': ' .
                h($day($received->date_valid)) . '</div>';
        }
        $decisionHtml .= '</div>';
    } elseif ($permit['rejected']) {
        $decisionHtml = '<div class="authority-deadline overdue"><strong>' .
            $documentLink($permit['rejected'], $kinds['rejection']) . '</strong><br>' .
            h($day($permit['rejected']->event_date)) . '</div>';
    }

    $columns = [
        'authority' => $title,
        'status' => '<span class="authority-status authority-status-' . h($row['status']) . '">' .
            h($states[$row['status']]) . '</span>',
        'submitted' => [
            'html' => $permit['submitted'] ?
                $documentLink($permit['submitted'], $day($permit['submitted']->event_date)) : '',
            'params' => ['class' => 'center-align'],
        ],
        'open' => $openHtml,
        'permit' => ['html' => $decisionHtml, 'params' => ['class' => 'center-align']],
    ];
    if ($canEdit) {
        $columns['actions'] = ['html' => $this->Html->link('+ ' . __d('projects', 'Event'), [
            'controller' => $controller, 'action' => 'event', $case->id,
        ], [
            'class' => 'btn-small tonal btn-add-authority-event',
            'title' => $addEventLabel,
            'data-title' => $case->title . ' · ' . $addEventLabel,
        ]), 'params' => ['class' => 'right-align']];
    }
    $rows[] = ['columns' => $columns] +
        ($canSort ? ['params' => ['data-case-id' => $case->id, 'draggable' => 'true']] : []);
}
?>
<h5 class="authority-section"><?= h(AuthorityType::labels()[$type]) ?></h5>
<?= $this->Lil->table([
    'params' => [
        'class' => 'striped authority-table',
        'id' => 'projects-authorities-' . str_replace('_', '-', $type),
    ] + ($canSort ? [
        'data-sort-url' => $this->Url->build(['controller' => $controller, 'action' => 'sortCases', $project->id]),
    ] : []),
    'head' => ['rows' => [['columns' => [
        'authority' => __d('projects', 'Procedure'),
        'status' => __d('projects', 'Status'),
        'submitted' => ['html' => __d('projects', 'Application'), 'params' => ['class' => 'center-align']],
        'open' => __d('projects', 'Open requests'),
        'permit' => ['html' => __d('projects', 'Decision'), 'params' => ['class' => 'center-align']],
    ] + ($canEdit ? ['actions' => ''] : [])]]],
    'body' => ['rows' => $rows],
]) ?>
