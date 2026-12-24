<?php
/**
 * @var \App\View\AppView $this
 * @var \Cake\Datasource\Paging\PaginatedInterface $contacts
 * @var string $search
 */

$crm = ['plugin' => 'Crm', 'controller' => 'Contacts'];
$title = __d('marketing', 'CRM contacts (individuals)');
$lines = [];
foreach ($contacts as $contact) {
    $lines[] = sprintf(
        '<div class="panel-row"><div class="status"><i class="material-icons">person</i></div>'
        . '<div class="title">%s<div class="details">%s</div></div></div>',
        $this->Html->link($contact['name'] ?: $contact['email'], $crm + ['action' => 'view', $contact['contact_id']]),
        $contact['name'] ? h($contact['email']) : '',
    );
}
echo $this->Lil->panels([
    'title_for_layout' => $title,
    'pre' => '<div id="panel-index">',
    'post' => '</div>',
    'panels' => [
        'search' => '<div id="panel-search"><form method="get">'
            . '<input name="q" id="query" value="' . h($search) . '" />'
            . '<button class="btn-small tonal" aria-label="' . h(__d('marketing', 'Search')) . '">'
            . '<i class="material-icons">search</i></button></form></div>',
        'help' => '<p>' . __d('marketing', 'Only primary e-mail addresses are included. Inactive addresses are excluded.')
            . ' ' . $this->Html->link(__d('marketing', 'Manage these contacts in CRM.'), $crm + [
                'action' => 'index', '?' => ['kind' => 'T'],
            ]) . '</p>',
        'filter' => '<div id="panel-filter"><div id="panel-counters">'
            . $this->Html->link(__d('marketing', 'Subscribers'), ['action' => 'index'], ['class' => 'btn text'])
            . '<a class="btn text active">' . h($title) . '<span class="badge">' . $contacts->totalCount() . '</span></a>'
            . '</div></div>',
        'rows' => ['params' => ['id' => 'panel-list'], 'lines' => $lines ?: [
            '<div id="no-rows-found"><h4>' . __d('marketing', 'No subscribers found.') . '</h4></div>',
        ]],
        'footer' => ['params' => ['id' => 'panel-footer'], 'lines' => [
            $this->element('Marketing.paginator', ['results' => $contacts]),
        ]],
    ],
], 'Marketing.Subscribers.crm');
