<?php
/**
 * Subscribers with a filter by status, tag and text, laid out like the travel orders list.
 *
 * @var \App\View\AppView $this
 * @var \Cake\Datasource\Paging\PaginatedInterface $subscribers
 * @var \Marketing\Filter\SubscribersFilter $docFilter
 * @var array<string, int> $tagCounts
 * @var int $subscribedCount
 * @var int $inactiveCount
 */

use Marketing\Model\Entity\MarketingSubscriber;

$query = $this->getRequest()->getQuery();
unset($query['page']);
$filterUrl = fn(string $field, ?string $value): array => ['?' => array_merge($query, [
    'q' => $docFilter->buildQuery($field, $value),
])];
$toggleUrl = fn(string $field, string $value): array => $filterUrl(
    $field,
    $docFilter->check($field, $value) ? null : $value,
);

// STATUS FILTER DROPDOWN
$statuses = MarketingSubscriber::statuses();
$currentStatus = $docFilter->get('status');
$statusItems = [[
    'title' => __d('marketing', 'All Statuses'),
    'active' => $currentStatus === null || $currentStatus === 'inactive',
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

// TAG FILTER DROPDOWN
$currentTag = $docFilter->get('tag');
$tagItems = [[
    'title' => __d('marketing', 'All Tags'),
    'active' => $currentTag === null,
    'url' => $filterUrl('tag', null),
    'params' => ['class' => 'nowrap'],
]];
foreach ($tagCounts as $tag => $count) {
    $tagItems[] = [
        'title' => sprintf('%s <span class="grey-text">(%d)</span>', h((string)$tag), $count),
        'active' => $docFilter->check('tag', (string)$tag),
        'url' => $toggleUrl('tag', (string)$tag),
        'params' => ['class' => 'nowrap'],
    ];
}
$popupTags = $this->Lil->popup('tags', ['items' => $tagItems], true);
$tagLabel = is_string($currentTag) && $currentTag !== '' ? $currentTag : __d('marketing', 'Tag');

// SORT DROPDOWN
$sorts = [
    'email' => __d('marketing', 'By E-mail'),
    'name' => __d('marketing', 'By Name'),
    'newest' => __d('marketing', 'Newest'),
    'oldest' => __d('marketing', 'Oldest'),
];
$currentSort = $docFilter->get('sort');
$sortItems = [];
foreach ($sorts as $key => $label) {
    $sortItems[] = [
        'title' => $label,
        'active' => $key === 'email' ? ($currentSort === null || $currentSort === 'email') : $currentSort === $key,
        'url' => $filterUrl('sort', $key === 'email' ? null : $key),
        'params' => ['class' => 'nowrap'],
    ];
}
$popupSort = $this->Lil->popup('sort', ['items' => $sortItems], true);
$sortLabel = $sorts[is_string($currentSort) && isset($sorts[$currentSort]) ? $currentSort : 'email'];

$counter = fn(string $label, int $count, string $value): string => $this->Html->link(
    h($label) . sprintf('<span class="badge">%d</span>', $count),
    $toggleUrl('status', $value),
    ['class' => 'btn text' . ($docFilter->check('status', $value) ? ' active' : ''), 'escape' => false],
);

// BULK ACTIONS
$bulkForm = $this->Form->create(null, ['url' => ['action' => 'bulk', '?' => $query]]);
$this->Form->unlockField('ids');
$this->Form->unlockField('action');
$bulkButtons = '';
foreach (
    [
        'unsubscribe' => [
            __d('marketing', 'Unsubscribe'),
            __d('marketing', 'Unsubscribe the selected subscribers?'),
        ],
        'delete' => [
            __d('marketing', 'Delete'),
            __d('marketing', 'Delete the selected subscribers? This action cannot be undone.'),
        ],
    ] as $action => [$label, $confirm]
) {
    $bulkButtons .= $this->Form->button($label, ['name' => 'action', 'value' => $action, 'confirm' => $confirm]);
}

$addUrl = ['plugin' => 'Marketing', 'controller' => 'Subscribers', 'action' => 'edit'];

$tableIndex = [
    'title_for_layout' => __d('marketing', 'Subscribers'),
    'menu' => [
        'add' => [
            'title' => __d('marketing', 'Add'),
            'visible' => true,
            'url' => $addUrl,
        ],
        'import' => [
            'title' => __d('marketing', 'Import'),
            'visible' => true,
            'url' => ['plugin' => 'Marketing', 'controller' => 'Subscribers', 'action' => 'import'],
        ],
    ],
    'pre' => '<div id="panel-index">',
    'post' => '</div>',
    'panels' => [
        'search' => $this->element('Marketing.index_search', ['addUrl' => $addUrl, 'hidden' => []]),
        'form_start' => $bulkForm,
        'filter' => '<div id="panel-filter">' .
            '<div class="checkbox"><input type="checkbox" id="select-all" aria-label="' .
                h(__d('marketing', 'Select all subscribers on this page')) . '" /></div>' .
            '<div id="panel-counters">' .
                $counter(__d('marketing', 'Subscribed'), $subscribedCount, MarketingSubscriber::SUBSCRIBED) .
                $counter(__d('marketing', 'Inactive'), $inactiveCount, 'inactive') .
                $this->Html->link(__d('marketing', 'CRM contacts (individuals)'), ['action' => 'crm'], ['class' => 'btn text']) .
            '</div>' .
            '<ul id="panel-filters">' .
            sprintf(
                '<li><a href="#" class="btn text dropdown-trigger-costum%s"'
                . ' data-target="dropdown-tags"><i class="material-icons">label</i>%s &#128899;</a></li>',
                $currentTag !== null ? ' active' : '',
                h($tagLabel),
            ) .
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
            '<div id="panel-actions" style="display:none;">' . $bulkButtons . '</div>' .
            $popupTags .
            $popupStatuses .
            $popupSort .
            '</div>',
        'rows' => [
            'params' => ['id' => 'panel-list'],
            'lines' => [],
        ],
        'form_end' => $this->Form->end(),
        'footer' => [
            'params' => ['id' => 'panel-footer'],
            'lines' => [$this->element('Marketing.paginator', ['results' => $subscribers])],
        ],
    ],
];

$icons = [
    MarketingSubscriber::SUBSCRIBED => ['check_circle', 'green-text'],
    MarketingSubscriber::UNSUBSCRIBED => ['unsubscribe', 'grey-text'],
    MarketingSubscriber::BOUNCED => ['error', 'red-text'],
    MarketingSubscriber::COMPLAINED => ['report', 'red-text'],
];

$empty = true;
foreach ($subscribers as $subscriber) {
    $empty = false;
    [$icon, $iconClass] = $icons[$subscriber->status] ?? ['help_outline', 'grey-text'];
    $actions = $subscriber->status === MarketingSubscriber::SUBSCRIBED ? 'unsubscribe delete' : 'delete';

    $details = [];
    if ($subscriber->name) {
        $details[] = h($subscriber->email);
    }
    if ($subscriber->status !== MarketingSubscriber::SUBSCRIBED) {
        $details[] = h($statuses[$subscriber->status] ?? $subscriber->status)
            . ($subscriber->status_reason ? ': ' . h($subscriber->status_reason) : '');
    }
    $tags = [];
    foreach ($subscriber->marketing_tags as $label) {
        $tag = $label->name;
        $tags[] = $this->Html->link(
            $tag,
            $toggleUrl('tag', $tag),
            [
                'class' => $docFilter->check('tag', $tag) ? 'active' : '',
                'style' => 'border-bottom: 3px solid ' . $label->color,
            ],
        );
    }

    $tableIndex['panels']['rows']['lines'][] = sprintf(
        '<div class="panel-row %1$s">'
        . '<div class="checkbox"><input type="checkbox" name="ids[]" value="%2$s" data-actions="%3$s"'
        . ' aria-label="%4$s" /></div>'
        . '<div class="status %5$s"><i class="material-icons" title="%6$s">%7$s</i></div>'
        . '<div class="title">%8$s<div class="details">%9$s</div></div>'
        . '<div class="tags">%10$s</div>'
        . '%11$s'
        . '</div>',
        h($subscriber->status),
        h($subscriber->id),
        $actions,
        h($subscriber->email),
        $iconClass,
        h($statuses[$subscriber->status] ?? $subscriber->status),
        $icon,
        $this->Html->link($subscriber->name ?: $subscriber->email, ['action' => 'view', $subscriber->id]),
        implode(' · ', $details),
        implode(', ', $tags),
        $this->element('Marketing.row_actions', ['recordId' => $subscriber->id, 'deleteBlock' => 'subscriberDeletes']),
    );
}

if ($empty) {
    $tableIndex['panels']['rows']['lines'][] =
        '<div id="no-rows-found">' .
        '<h4>' . __d('marketing', 'No subscribers found.') . '</h4>' .
        '<p>' . __d('marketing', 'Try adjusting your search filters.') . '</p>' .
        '</div>';
}

echo $this->Lil->panels($tableIndex, 'Marketing.Subscribers.index');
echo $this->fetch('subscriberDeletes');
?>
<script type="text/javascript">
    document.addEventListener("DOMContentLoaded", function() {
        document.querySelectorAll(".dropdown-trigger-costum").forEach((dropdown) => {
            M.Dropdown.init(dropdown, {constrainWidth: false, coverTrigger: false});
        });

        const selectAll = document.getElementById("select-all");
        const rows = Array.from(document.querySelectorAll('#panel-list input[name="ids[]"]'));
        const buttons = document.querySelectorAll("#panel-actions button");

        function updateSelection() {
            const selected = rows.filter(row => row.checked);
            const any = selected.length > 0;
            selectAll.checked = any && selected.length === rows.length;
            selectAll.indeterminate = any && !selectAll.checked;
            $("#panel-counters, #panel-filters").toggle(!any);
            $("#panel-actions").toggle(any);
            buttons.forEach(button => {
                const allowed = selected.every(row => row.dataset.actions.split(" ").includes(button.value));
                button.disabled = !any || !allowed;
                $(button).toggle(allowed);
            });
        }

        selectAll.disabled = !rows.length;
        selectAll.addEventListener("change", function() {
            rows.forEach(row => row.checked = selectAll.checked);
            updateSelection();
        });
        rows.forEach(row => row.addEventListener("change", updateSelection));
        window.addEventListener("pageshow", updateSelection);
        updateSelection();
    });
</script>
