<?php
/**
 * Search bar and "New" button above a list, as on the travel orders list.
 *
 * @var \App\View\AppView $this
 * @var array<string, mixed>|string $addUrl Url of the new record.
 * @var array<string, string> $hidden Query values kept by the search form.
 */

use Cake\Routing\Router;

$hidden ??= [];
?>
<div id="panel-search">
    <form method="get" action="<?= h(Router::url()) ?>">
        <?php foreach ($hidden as $name => $value) : ?>
            <input type="hidden" name="<?= h($name) ?>" value="<?= h($value) ?>" />
        <?php endforeach; ?>
        <input name="q" id="query" value="<?= h((string)$this->getRequest()->getQuery('q', '')) ?>" />
        <button type="submit" class="btn-small tonal" id="btn-search"><i class="material-icons">search</i></button>
    </form>
    <a href="<?= h($this->Url->build($addUrl)) ?>" class="btn-small filled" id="btn-add">
        <i class="material-icons">add</i><?= __d('marketing', 'New') ?>
    </a>
</div>
