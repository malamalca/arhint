<?php
/**
 * E-mail templates, laid out like the travel orders list.
 *
 * @var \App\View\AppView $this
 * @var \Cake\Datasource\ResultSetInterface<\Marketing\Model\Entity\MarketingTemplate> $templates
 */

$addUrl = ['plugin' => 'Marketing', 'controller' => 'Templates', 'action' => 'edit'];

$lines = [];
foreach ($templates as $template) {
    $lines[] = sprintf(
        '<div class="panel-row">'
        . '<div class="status grey-text"><i class="material-icons">article</i></div>'
        . '<div class="title">%1$s<div class="details">%2$s</div></div>'
        . '<div class="actions">%3$s &nbsp; %4$s &nbsp; %5$s</div>'
        . '</div>',
        $this->Html->link($template->title, ['action' => 'edit', $template->id]),
        $template->modified
            ? '<i class="material-icons tiny">update</i>' . h($template->modified->i18nFormat('d. M. yyyy HH:mm'))
            : '',
        $this->Html->link(__d('marketing', 'Preview'), ['action' => 'preview', $template->id], ['target' => '_blank']),
        $this->Html->link(__d('marketing', 'Edit'), ['action' => 'edit', $template->id]),
        $this->Form->postLink(
            __d('marketing', 'Delete'),
            ['action' => 'delete', $template->id],
            ['confirm' => __d('marketing', 'Delete this record?')],
        ),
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
                $templates->count(),
            ) .
            '</div></div>',
        'rows' => ['params' => ['id' => 'panel-list'], 'lines' => $lines],
        'footer' => ['params' => ['id' => 'panel-footer'], 'lines' => ['&nbsp;']],
    ],
], 'Marketing.Templates.index');
