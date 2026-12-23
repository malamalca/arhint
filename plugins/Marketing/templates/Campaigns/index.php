<?php
/**
 * Campaigns with the progress of sending, laid out like the travel orders list.
 *
 * @var \App\View\AppView $this
 * @var iterable<\Marketing\Model\Entity\MarketingCampaign> $campaigns
 * @var bool $archive
 * @var array<string, array<string, int>> $counts
 * @var \Marketing\Filter\CampaignsFilter $docFilter
 * @var int $activeCount
 * @var int $finishedCount
 */

use Marketing\Model\Entity\MarketingCampaign;
use Marketing\Model\Entity\MarketingMessage;

$query = $this->getRequest()->getQuery();
$filterUrl = fn(string $field, ?string $value): array => ['?' => array_merge($query, [
    'q' => $docFilter->buildQuery($field, $value),
])];
$toggleUrl = fn(string $field, string $value): array => $filterUrl(
    $field,
    $docFilter->check($field, $value) ? null : $value,
);

// STATUS FILTER DROPDOWN
$statuses = MarketingCampaign::statuses();
$currentStatus = $docFilter->get('status');
$statusItems = [[
    'title' => __d('marketing', 'All Statuses'),
    'active' => $currentStatus === null || in_array($currentStatus, ['active', 'finished'], true),
    'url' => $filterUrl('status', null),
    'params' => ['class' => 'nowrap'],
]];
foreach ($statuses as $key => $label) {
    $statusItems[] = [
        'title' => h($label),
        'active' => $docFilter->check('status', $key),
        'url' => $toggleUrl('status', $key),
        'params' => ['class' => 'nowrap'],
    ];
}
$popupStatuses = $this->Lil->popup('statuses', ['items' => $statusItems], true);
$statusLabel = is_string($currentStatus) && isset($statuses[$currentStatus])
    ? $statuses[$currentStatus]
    : __d('marketing', 'Status');

// SORT DROPDOWN
$sorts = [
    'newest' => __d('marketing', 'Newest'),
    'oldest' => __d('marketing', 'Oldest'),
    'name' => __d('marketing', 'By Name'),
];
$currentSort = $docFilter->get('sort');
$sortItems = [];
foreach ($sorts as $key => $label) {
    $sortItems[] = [
        'title' => $label,
        'active' => $key === 'newest' ? ($currentSort === null || $currentSort === 'newest') : $currentSort === $key,
        'url' => $filterUrl('sort', $key === 'newest' ? null : $key),
        'params' => ['class' => 'nowrap'],
    ];
}
$popupSort = $this->Lil->popup('sort', ['items' => $sortItems], true);
$sortLabel = $sorts[is_string($currentSort) && isset($sorts[$currentSort]) ? $currentSort : 'newest'];

$counter = fn(string $label, int $count, string $value): string => $this->Html->link(
    h($label) . sprintf('<span class="badge">%d</span>', $count),
    $toggleUrl('status', $value),
    ['class' => 'btn text' . ($docFilter->check('status', $value) ? ' active' : ''), 'escape' => false],
);

$addUrl = ['plugin' => 'Marketing', 'controller' => 'Campaigns', 'action' => 'edit'];

$tableIndex = [
    'title_for_layout' => $archive ? __d('marketing', 'Archive') : __d('marketing', 'Campaigns'),
    'menu' => [
        'archive' => [
            'title' => $archive ? __d('marketing', 'Campaigns') : __d('marketing', 'Archive'),
            'visible' => true,
            'url' => ['action' => 'index', '?' => ['archive' => $archive ? '0' : '1']],
        ],
        'add' => [
            'title' => __d('marketing', 'Add'),
            'visible' => true,
            'url' => $addUrl,
        ],
    ],
    'pre' => '<div id="panel-index">',
    'post' => '</div>',
    'panels' => [
        'search' => $this->element('Marketing.index_search', [
            'addUrl' => $addUrl,
            'hidden' => $archive ? ['archive' => '1'] : [],
        ]),
        'filter' => '<div id="panel-filter">' .
            '<div id="panel-counters">' .
                $counter(__d('marketing', 'Active'), $activeCount, 'active') .
                $counter(__d('marketing', 'Finished'), $finishedCount, 'finished') .
            '</div>' .
            '<ul id="panel-filters">' .
            sprintf(
                '<li><a href="#" class="btn text dropdown-trigger-costum%s"'
                . ' data-target="dropdown-statuses">%s &#128899;</a></li>',
                is_string($currentStatus) && isset($statuses[$currentStatus]) ? ' active' : '',
                h($statusLabel),
            ) .
            sprintf(
                '<li><a href="#" class="btn text dropdown-trigger-costum" data-target="dropdown-sort">'
                . '<i class="material-icons">sort</i>%s &#128899;</a></li>',
                h($sortLabel),
            ) .
            '</ul>' .
            $popupStatuses .
            $popupSort .
            '</div>',
        'rows' => [
            'params' => ['id' => 'panel-list'],
            'lines' => [],
        ],
        'footer' => [
            'params' => ['id' => 'panel-footer'],
            'lines' => [
                '<ul class="paginator">' .
                $this->Paginator->numbers(['first' => 1, 'last' => 1, 'modulus' => 3]) .
                '</ul>',
            ],
        ],
    ],
];

$icons = [
    MarketingCampaign::DRAFT => ['edit', 'grey-text'],
    MarketingCampaign::SCHEDULED => ['schedule', 'orange-text'],
    MarketingCampaign::SENDING => ['send', 'blue-text'],
    MarketingCampaign::PAUSED => ['pause_circle', 'orange-text'],
    MarketingCampaign::REVIEW => ['report', 'orange-text'],
    MarketingCampaign::FAILED => ['error', 'red-text'],
    MarketingCampaign::SENT => ['done_all', 'green-text'],
    MarketingCampaign::CANCELLED => ['cancel', 'red-text'],
];

$empty = true;
foreach ($campaigns as $campaign) {
    $empty = false;
    $c = $counts[$campaign->id] ?? [];
    $total = array_sum($c);
    $sent = ($c[MarketingMessage::SENT] ?? 0) + ($c[MarketingMessage::BOUNCED] ?? 0)
        + ($c[MarketingMessage::COMPLAINED] ?? 0);
    $failed = $c[MarketingMessage::FAILED] ?? 0;
    [$icon, $iconClass] = $icons[$campaign->status] ?? ['help_outline', 'grey-text'];

    $details = '<i class="material-icons tiny">mail</i>' . h($campaign->subject);
    if ($campaign->status === MarketingCampaign::SCHEDULED && $campaign->scheduled) {
        $details .= ' · <i class="material-icons tiny">schedule</i>'
            . h($campaign->scheduled->i18nFormat('d. M. yyyy HH:mm'));
    } elseif ($campaign->finished) {
        $details .= ' · <i class="material-icons tiny">done</i>'
            . h($campaign->finished->i18nFormat('d. M. yyyy HH:mm'));
    } elseif ($campaign->created) {
        $details .= ' · ' . h($campaign->created->i18nFormat('d. M. yyyy'));
    }

    $tableIndex['panels']['rows']['lines'][] = sprintf(
        '<div class="panel-row %1$s">'
        . '<div class="status %2$s"><i class="material-icons" title="%3$s">%4$s</i></div>'
        . '<div class="title">%5$s<div class="details marketing-details">%6$s</div></div>'
        . '<div class="failed">%7$s</div>'
        . '<div class="total">%8$s</div>'
        . '</div>',
        h($campaign->status),
        $iconClass,
        h($statuses[$campaign->status] ?? $campaign->status),
        $icon,
        $this->Html->link($campaign->name, ['action' => 'view', $campaign->id]),
        $details,
        $failed ? '<span class="red-text">' . h(__d('marketing', '{0} failed', $failed)) . '</span>' : '',
        $total ? sprintf('%d / %d', $sent, $total) : '–',
    );
}

if ($empty) {
    $tableIndex['panels']['rows']['lines'][] =
        '<div id="no-rows-found">' .
        '<h4>' . __d('marketing', 'No campaigns found.') . '</h4>' .
        '<p>' . __d('marketing', 'Try adjusting your search filters.') . '</p>' .
        '</div>';
}

echo $this->Lil->panels($tableIndex, 'Marketing.Campaigns.index');
?>
<script type="text/javascript">
    document.addEventListener("DOMContentLoaded", function() {
        document.querySelectorAll(".dropdown-trigger-costum").forEach((dropdown) => {
            M.Dropdown.init(dropdown, {constrainWidth: false, coverTrigger: false});
        });
    });
</script>
