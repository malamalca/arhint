<?php
/**
 * E-mail templates, laid out like the travel orders list.
 *
 * @var \App\View\AppView $this
 * @var \Cake\Datasource\Paging\PaginatedInterface $templates
 */

$addUrl = ['plugin' => 'Marketing', 'controller' => 'Templates', 'action' => 'edit'];

$lines = [];
foreach ($templates as $template) {
    $lines[] = sprintf(
        '<div class="panel-row">'
        . '<div class="status grey-text"><i class="material-icons">description</i></div>'
        . '<div class="title">%1$s<div class="details marketing-details">%2$s</div></div>'
        . '%3$s'
        . '</div>',
        $this->Html->link($template->title, ['action' => 'edit', $template->id]),
        $template->modified
            ? '<i class="material-icons tiny">update</i>' . h($template->modified->i18nFormat('d. M. yyyy HH:mm'))
            : '',
        $this->element('Marketing.row_actions', ['recordId' => $template->id, 'showPreview' => true]),
    );
}
if ($lines === []) {
    $lines[] = '<div id="no-rows-found"><h4>' . __d('marketing', 'No templates found.') . '</h4></div>';
}

echo $this->Lil->panels([
    'title_for_layout' => __d('marketing', 'Templates'),
    'menu' => [
        'add' => [
            'title' => __d('marketing', 'Add'),
            'visible' => true,
            'url' => $addUrl,
        ],
    ],
    'pre' => '<div id="panel-index">',
    'post' => '</div>',
    'panels' => [
        'search' => $this->element('Marketing.index_search', ['addUrl' => $addUrl]),
        'filter' => '<div id="panel-filter"><div id="panel-counters">' .
            sprintf(
                '<a class="btn text active">%s<span class="badge">%d</span></a>',
                h(__d('marketing', 'Templates')),
                $templates->totalCount(),
            ) .
            '</div></div>',
        'rows' => ['params' => ['id' => 'panel-list'], 'lines' => $lines],
        'footer' => ['params' => ['id' => 'panel-footer'], 'lines' => [
            $this->element('Marketing.paginator', ['results' => $templates]),
        ]],
    ],
], 'Marketing.Templates.index');
