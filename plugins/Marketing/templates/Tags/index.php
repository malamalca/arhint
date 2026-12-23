<?php
/**
 * @var \App\View\AppView $this
 * @var array<array{id: string, name: string, color: string, subscribers: int, campaigns: int}> $tags
 */

$addUrl = ['plugin' => 'Marketing', 'controller' => 'Tags', 'action' => 'edit'];
$lines = [];
foreach ($tags as $tag) {
    $edit = ['action' => 'edit', $tag['id']];
    $unused = !$tag['subscribers'] && !$tag['campaigns'];
    $lines[] = sprintf(
        '<div class="panel-row">'
        . '<div class="status"><i class="material-icons" style="color:%s">label</i></div>'
        . '<div class="title">%s<div class="details">%s · %s</div></div>'
        . '<div class="actions">%s &nbsp; %s</div></div>',
        h($tag['color']),
        $this->Html->link($tag['name'], $edit),
        h(__d('marketing', 'Subscribers')) . ' ' . $tag['subscribers'],
        h(__d('marketing', 'Campaigns')) . ' ' . $tag['campaigns'],
        $this->Html->link(__d('marketing', 'Edit'), $edit),
        $unused ? $this->Form->postLink(
            __d('marketing', 'Delete'),
            ['action' => 'delete', $tag['id']],
            ['confirm' => __d('marketing', 'Delete this record?')],
        ) : '',
    );
}
if (!$lines) {
    $lines[] = '<div id="no-rows-found"><h4>' . __d('marketing', 'No tags found.') . '</h4></div>';
}
echo $this->Lil->panels([
    'title_for_layout' => __d('marketing', 'Tags'),
    'menu' => [
        'add' => ['title' => __d('marketing', 'Add'), 'visible' => true, 'url' => $addUrl],
    ],
    'pre' => '<div id="panel-index">',
    'post' => '</div>',
    'panels' => [
        'search' => $this->element('Marketing.index_search', ['addUrl' => $addUrl]),
        'filter' => '<div id="panel-filter"><div id="panel-counters">'
            . sprintf('<a class="btn text active">%s<span class="badge">%d</span></a>', h(__d('marketing', 'Tags')), count($tags))
            . '</div></div>',
        'rows' => ['params' => ['id' => 'panel-list'], 'lines' => $lines],
        'footer' => ['params' => ['id' => 'panel-footer'], 'lines' => ['&nbsp;']],
    ],
], 'Marketing.Tags.index');
