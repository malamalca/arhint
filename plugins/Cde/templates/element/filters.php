<?php
declare(strict_types=1);

use Cde\Lib\DocumentCatalog;
use Cde\Lib\DocumentMetadata;
use Cde\Lib\Issue;

/** @var \App\View\AppView $this */
$release = !$site && in_array($tab, ['shared', 'published'], true);
$states = DocumentCatalog::labels();
if ($tab !== 'catalog' || !$canWork) {
    unset($states['wip'], $states['changed'], $states['missing']);
}
?>
<?php if (!$site || array_diff($filters, [''])) : ?>
    <div class="tools">
        <?php if (!$site) : ?>
            <h2><?= h($heading) ?> <small><?= $count ?></small></h2>
        <?php endif; ?>
        <?php if (array_diff($filters, [''])) : ?>
            <?= $this->Html->link(__d('cde', 'Clear filters'), $url([])) ?>
        <?php endif; ?>
    </div>
<?php endif; ?>
<form method="get" class="catalog-filter<?= $site ? ' site-filter' : ($release ? ' release-filter' : '') ?>"
    action="<?= $this->Url->build(['action' => 'index', $id]) ?>">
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
    <?php if (!$site && !$release) : ?>
        <?= $this->Form->select('state', $states, [
            'empty' => __d('cde', 'All states'), 'value' => $filters['state'],
            'aria-label' => __d('cde', 'State'),
        ]) ?>
    <?php endif; ?>
    <?php if (!$site) : ?>
        <?= $this->Form->select('purpose', Issue::options($stage), [
            'empty' => __d('cde', 'All purposes'), 'value' => $filters['purpose'],
            'aria-label' => __d('cde', 'Purpose'),
        ]) ?>
    <?php endif; ?>
    <button type="submit"><?= h(__d('cde', 'Search')) ?></button>
</form>
