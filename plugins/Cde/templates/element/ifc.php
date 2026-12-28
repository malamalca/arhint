<?php
declare(strict_types=1);

use Cde\Lib\Workflow;

/** @var \App\View\AppView $this */
?>
<section class="ifc-reader"
    data-failed="<?= h(__d('cde', 'Cannot open model. Check WebGL, the file and your access.')) ?>"
    data-loading="<?= h(__d('cde', 'Loading geometry…')) ?>">
    <div class="ifc-tools">
        <button type="button" data-fit><?= h(__d('cde', 'Fit all')) ?></button>
        <select data-axis aria-label="<?= h(__d('cde', 'Section')) ?>">
            <option value=""><?= h(__d('cde', 'No section')) ?></option>
            <?php foreach (['X', 'Y', 'Z'] as $axis) : ?>
                <option value="<?= $axis ?>"><?= h(__d('cde', 'Section')) ?> <?= $axis ?></option>
            <?php endforeach; ?>
        </select>
        <input type="range" min="0" max="100" value="50" data-cut disabled aria-label="<?= h(__d('cde', 'Section position')) ?>">
    </div>
    <div class="ifc-view"><canvas tabindex="0"></canvas><p role="status"></p></div>
    <div class="ifc-info">
        <div>
            <strong><?= h(__d('cde', 'Models')) ?></strong>
            <label><input type="checkbox" checked data-src="<?= $this->Url->build($download) ?>"
                data-name="<?= h($primary) ?>" data-zip="<?= (int)str_ends_with(strtolower($filename), '.ifczip') ?>">
                <?= h($primary) ?></label>
            <?php foreach ($layers as $layer) : ?>
                <?php $name = Workflow::destination($layer->document) . sprintf(' · R%02d', $layer->number); ?>
                <label><input type="checkbox"
                    data-src="<?= $this->Url->build(['action' => 'snapshot', $id, $layer->id]) ?>"
                    data-name="<?= h($name) ?>" data-zip="<?= (int)str_ends_with(strtolower($layer->storage_path), '.ifczip') ?>">
                    <?= h($name) ?> · <?= h($layer->number === $layer->document->published
                        ? __d('cde', 'Published') : __d('cde', 'Shared')) ?></label>
            <?php endforeach; ?>
        </div>
        <div>
            <strong><?= h(__d('cde', 'Element properties')) ?></strong>
            <div data-properties><?= h(__d('cde', 'Select a model element to inspect it.')) ?></div>
        </div>
    </div>
</section>
<?= $this->Html->script('Cde.ifc/viewer', ['type' => 'module', 'timestamp' => 'force']) ?>
