<?php
declare(strict_types=1);

$sort = strtolower((string)($filter->get('sort') ?: 'created-desc'));
$column = explode('-', $sort)[0];
$descending = str_ends_with($sort, '-desc');
$labels = [
    'created' => __d('projects', 'Created on'),
    'updated' => __d('projects', 'Last Updated'),
];
if ($withComments) {
    $labels['comments'] = __d('projects', 'Total Comments');
}
if (!isset($labels[$column])) {
    $column = 'created';
    $descending = true;
}

$items = [];
foreach ($labels as $key => $label) {
    $items[] = [
        'title' => $label,
        'active' => $column === $key,
        'url' => $route + ['?' => ['q' => $filter->buildQuery('sort', $key . ($descending ? '-desc' : ''))]],
        'params' => ['class' => 'nowrap'],
    ];
}
$items[] = '-';
foreach ([false, true] as $desc) {
    $label = $column === 'comments'
        ? ($desc ? __d('projects', 'Descending') : __d('projects', 'Ascending'))
        : ($desc ? __d('projects', 'Newest') : __d('projects', 'Oldest'));
    $items[] = [
        'title' => '<i class="material-icons">' . ($desc ? 'arrow_downward' : 'arrow_upward') . '</i>' . h($label),
        'active' => $descending === $desc,
        'url' => $route + ['?' => ['q' => $filter->buildQuery('sort', $column . ($desc ? '-desc' : ''))]],
        'params' => ['class' => 'nowrap'],
    ];
}
echo $this->Lil->popup('sort', ['items' => $items], true);
