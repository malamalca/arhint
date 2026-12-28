<?php
declare(strict_types=1);

use Cde\Lib\DocumentCatalog;
use Cde\Lib\DocumentMetadata;
use Cde\Lib\Issue;

/** @var \App\View\AppView $this */
$site = in_array($tab, ['published', 'site'], true);
$states = DocumentCatalog::labels();
if ($tab !== 'catalog') {
    unset($states['wip']);
}
?>
<div class="tools">
    <h2><?= h($heading) ?> <small><?= $count ?></small></h2>
    <?php if (array_diff($filters, [''])) : ?>
        <?= $this->Html->link(__d('cde', 'Clear filters'), $url([])) ?>
    <?php endif; ?>
</div>
<form method="get" class="catalog-filter<?= $site ? ' site-filter' : '' ?>" action="<?= $this->Url->build(['action' => 'index', $id]) ?>">
    <input type="hidden" name="tab" value="<?= h($tab) ?>">
    <input type="hidden" name="stage" value="<?= h($stage) ?>">
    <input type="search" name="q" value="<?= h($filters['q']) ?>"
        aria-label="<?= h(__d('cde', 'Search')) ?>" placeholder="<?= h(__d('cde', 'Number, title or location')) ?>">
    <?= $this->Form->select('discipline', array_combine($activeDisciplines, $activeDisciplines), [
        'empty' => __d('cde', 'All disciplines'), 'value' => $filters['discipline'],
        'aria-label' => __d('cde', 'Discipline'),
    ]) ?>
    <?= $this->Form->select('type', DocumentMetadata::types(), [
        'empty' => __d('cde', 'All types'), 'value' => $filters['type'],
        'aria-label' => __d('cde', 'Document type'),
    ]) ?>
    <?php if (!$site) : ?>
        <?= $this->Form->select('state', $states, [
            'empty' => __d('cde', 'All states'), 'value' => $filters['state'],
            'aria-label' => __d('cde', 'State'),
        ]) ?>
        <?= $this->Form->select('purpose', Issue::options($stage), [
            'empty' => __d('cde', 'All purposes'), 'value' => $filters['purpose'],
            'aria-label' => __d('cde', 'Purpose'),
        ]) ?>
    <?php endif; ?>
    <button type="submit"><?= h(__d('cde', 'Search')) ?></button>
</form>
