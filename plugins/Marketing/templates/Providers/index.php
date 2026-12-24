<?php
/**
 * Sending providers, laid out like the travel orders list.
 *
 * @var \App\View\AppView $this
 * @var \Cake\Datasource\Paging\PaginatedInterface $providers
 */

use Marketing\Model\Entity\MarketingProvider;

$kinds = MarketingProvider::kinds();
$limit = fn(?int $value): string => $value === null ? '∞' : $this->Number->format($value);

$icons = [MarketingProvider::CAKEPHP => 'dns', MarketingProvider::SMTP => 'dns'];

$lines = [];
foreach ($providers as $provider) {
    $details = h($kinds[$provider->kind] ?? $provider->kind);
    if ($provider->is_default) {
        $details .= ' · <b>' . h(__d('marketing', 'default')) . '</b>';
    }
    if (!$provider->active) {
        $details .= ' · <i>' . h(__d('marketing', 'inactive')) . '</i>';
    }
    $lines[] = sprintf(
        '<div class="panel-row%1$s">'
        . '<div class="status %2$s"><i class="material-icons" title="%3$s">%4$s</i></div>'
        . '<div class="title">%5$s<div class="details">%6$s</div></div>'
        . '<div class="limits" title="%7$s">%8$s / s · %9$s / h · %10$s / %11$s</div>'
        . '<div class="actions">%12$s &nbsp; %13$s</div>'
        . '</div>',
        $provider->active ? '' : ' inactive',
        $provider->active ? 'green-text' : 'grey-text',
        h($provider->active ? __d('marketing', 'Active') : __d('marketing', 'inactive')),
        $icons[$provider->kind] ?? 'cloud',
        $this->Html->link($provider->title, ['action' => 'edit', $provider->id]),
        $details,
        h(__d('marketing', 'Per second') . ' · ' . __d('marketing', 'Per hour') . ' · ' . __d('marketing', 'Per day')),
        $this->Number->format((float)$provider->per_second),
        $limit($provider->per_hour),
        $limit($provider->per_day),
        h(__d('marketing', 'day')),
        $this->Html->link(__d('marketing', 'Edit'), ['action' => 'edit', $provider->id]),
        $this->Form->postLink(
            __d('marketing', 'Delete'),
            ['action' => 'delete', $provider->id],
            ['confirm' => __d('marketing', 'Delete this record?')],
        ),
    );
}
if ($lines === []) {
    $lines[] = '<div id="no-rows-found"><h4>' . __d('marketing', 'No providers found.') . '</h4>'
        . '<p>' . __d('marketing', 'Campaigns are sent through the e-mail of the server (CakePHP).') . '</p></div>';
}

$addMenu = [];
foreach ($kinds as $kind => $title) {
    $addMenu[] = ['title' => $title, 'url' => ['action' => 'edit', '?' => ['kind' => $kind]]];
}
$addUrl = ['plugin' => 'Marketing', 'controller' => 'Providers', 'action' => 'edit'];

echo $this->Lil->panels([
    'title_for_layout' => __d('marketing', 'Providers'),
    'menu' => [
        'add' => [
            'title' => __d('marketing', 'Add'),
            'visible' => true,
            'submenu' => $addMenu,
        ],
    ],
    'pre' => '<div id="panel-index">',
    'post' => '</div>',
    'panels' => [
        'search' => $this->element('Marketing.index_search', ['addUrl' => $addUrl]),
        'filter' => '<div id="panel-filter"><div id="panel-counters">' .
            sprintf(
                '<a class="btn text active">%s<span class="badge">%d</span></a>',
                h(__d('marketing', 'Providers')),
                $providers->totalCount(),
            ) .
            '</div></div>',
        'rows' => ['params' => ['id' => 'panel-list'], 'lines' => $lines],
        'footer' => ['params' => ['id' => 'panel-footer'], 'lines' => [
            $this->element('Marketing.paginator', ['results' => $providers]),
        ]],
        'help' => sprintf(
            '<p><small>%s</small></p>',
            __d('marketing', 'Campaigns without a provider are sent through the default provider, or through '
                . 'the e-mail of the server (CakePHP) when there is none. Limits are counted per provider '
                . 'from the messages sent in the last hour and day.'),
        ),
    ],
], 'Marketing.Providers.index');
