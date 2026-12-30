<?php
declare(strict_types=1);

use Cde\Lib\Workflow;

/** @var \App\View\AppView $this */
?>
<section class="ifc-reader"
    data-failed="<?= h(__d('cde', 'Cannot open model. Check WebGL, the file and your access.')) ?>"
    data-loading="<?= h(__d('cde', 'Loading geometry…')) ?>">
    <div class="ifc-workspace">
        <div class="ifc-view">
            <canvas tabindex="0" aria-label="<?= h(__d('cde', 'IFC preview')) ?>"></canvas>
            <svg class="ifc-marks" aria-hidden="true"></svg>
            <div class="measure-help" hidden
                data-distance="<?= h(__d('cde', 'Pick two points. Esc exits.')) ?>"
                data-area="<?= h(__d('cde', 'Pick corners in order. Click the first point to finish. Esc exits.')) ?>"
                data-invalid="<?= h(__d('cde', 'Use points on one plane and avoid crossing edges.')) ?>"></div>
            <p role="status"></p>
            <div class="walk-pad" hidden>
                <?php
                $moves = [
                    'up' => ['+', __d('cde', 'Move up')], 'forward' => ['↑', __d('cde', 'Forward')],
                    'down' => ['−', __d('cde', 'Move down')], 'left' => ['←', __d('cde', 'Left')],
                    'back' => ['↓', __d('cde', 'Backward')], 'right' => ['→', __d('cde', 'Right')],
                ];
                ?>
                <?php foreach ($moves as $direction => [$icon, $label]) : ?>
                    <button type="button" data-move="<?= $direction ?>" title="<?= h($label) ?>"
                        aria-label="<?= h($label) ?>"><?= $icon ?></button>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="ifc-tools">
            <section>
                <div class="ifc-navigation">
                    <button type="button" data-orbit aria-pressed="true">
                        <svg aria-hidden="true" viewBox="0 0 24 24">
                            <circle cx="12" cy="12" r="3"/>
                            <ellipse cx="12" cy="12" rx="11" ry="5" transform="rotate(-35 12 12)"/>
                            <path d="m13 3 5 .5-2 4"/>
                        </svg>
                        <?= h(__d('cde', 'Orbit')) ?>
                    </button>
                    <button type="button" data-walk disabled aria-pressed="false" aria-keyshortcuts="R"
                        title="<?= h(__d('cde', 'R · Stand 1.65 m above the floor')) ?>">
                        <svg aria-hidden="true" viewBox="0 0 24 24">
                            <circle cx="14" cy="4" r="2"/>
                            <path d="M5 13l2-4 5-1 4 5h4m-8-5-2 7 5 3 1 4m-6-7-2 4-4 3"/>
                        </svg>
                        <?= h(__d('cde', 'Walk')) ?>
                    </button>
                </div>
                <h2><?= h(__d('cde', 'Display')) ?></h2>
                <label><?= h(__d('cde', 'Show edges')) ?>
                    <input type="checkbox" role="switch" data-edges checked></label>
                <label><?= h(__d('cde', 'Translucent')) ?><input type="checkbox" role="switch" data-transparent></label>
            </section>
            <section class="ifc-measure">
                <h2><?= h(__d('cde', 'Measure')) ?><output data-result aria-live="polite"></output></h2>
                <div class="ifc-navigation">
                    <button type="button" data-measure="distance" aria-pressed="false" disabled>
                        <svg aria-hidden="true" viewBox="0 0 24 24">
                            <path d="M4 6v12M20 6v12M4 12h16M8 9l-4 3 4 3m8-6 4 3-4 3"/>
                        </svg>
                        <?= h(__d('cde', 'Distance')) ?>
                    </button>
                    <button type="button" data-measure="area" aria-pressed="false" disabled>
                        <svg aria-hidden="true" viewBox="0 0 24 24">
                            <path d="M4 8l12-5 5 15-17 3zM4 15l10-10M6 20l12-12M13 19l7-7"/>
                        </svg>
                        <?= h(__d('cde', 'Area')) ?>
                    </button>
                </div>
                <div class="measure-actions">
                    <button type="button" data-undo disabled title="<?= h(__d('cde', 'Undo')) ?>"
                        aria-label="<?= h(__d('cde', 'Undo')) ?>">
                        <svg aria-hidden="true" viewBox="0 0 24 24">
                            <path d="m9 4-6 6 6 6M3 10h11a7 7 0 0 1 7 7v2"/>
                        </svg>
                    </button>
                    <button type="button" data-finish disabled title="<?= h(__d('cde', 'Finish')) ?>"
                        aria-label="<?= h(__d('cde', 'Finish')) ?>">
                        <svg aria-hidden="true" viewBox="0 0 24 24">
                            <path d="m4 12 5 5L20 6"/>
                        </svg>
                    </button>
                    <button type="button" data-clear-measures disabled title="<?= h(__d('cde', 'Clear')) ?>"
                        aria-label="<?= h(__d('cde', 'Clear')) ?>">
                        <svg aria-hidden="true" viewBox="0 0 24 24">
                            <path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7m4-7v7"/>
                        </svg>
                    </button>
                </div>
            </section>
            <section>
                <h2 id="ifc-section"><?= h(__d('cde', 'Section')) ?></h2>
                <div class="ifc-axes" role="radiogroup" aria-labelledby="ifc-section">
                    <label>
                        <input type="radio" name="ifc-axis" value="" checked>
                        <span><?= h(__d('cde', 'Off')) ?></span>
                    </label>
                    <?php foreach (['X', 'Y', 'Z'] as $axis) : ?>
                        <label>
                            <input type="radio" name="ifc-axis" value="<?= $axis ?>">
                            <span><?= $axis ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <label for="ifc-cut"><?= h(__d('cde', 'Section position')) ?><output for="ifc-cut">50%</output></label>
                <input type="range" id="ifc-cut" min="0" max="100" value="50" data-cut disabled>
                <label><?= h(__d('cde', 'Reverse direction')) ?>
                    <input type="checkbox" role="switch" data-flip disabled></label>
            </section>
            <button type="button" data-fit>
                <svg aria-hidden="true" viewBox="0 0 24 24">
                    <path d="M8 3H3v5m13-5h5v5M3 16v5h5m8 0h5v-5M8 8h8v8H8z"/>
                </svg>
                <?= h(__d('cde', 'Default view')) ?>
            </button>
        </div>
    </div>
    <div class="walk-help" hidden>
        <strong><?= h(__d('cde', 'R · Stand 1.65 m above the floor')) ?></strong>
        <?= h(__d(
            'cde',
            'Drag to look around. Walk with WASD or arrows. Q raises the view, E lowers it. Click a floor to ' .
            'relocate. Esc exits.',
        )) ?>
    </div>
    <div class="ifc-info">
        <div>
            <strong><?= h(__d('cde', 'Models')) ?></strong>
            <label><input type="checkbox" checked data-src="<?= $this->Url->build($download) ?>"
                data-name="<?= h($primary) ?>" data-zip="<?= (int)str_ends_with(strtolower($filename), '.ifczip') ?>">
                <?= h($primary) ?></label>
            <?php foreach ($layers as $layer) : ?>
                <?php
                $destination = Workflow::destination($layer->document);
                $number = sprintf('R%02d', $layer->number);
                $name = $destination . ' · ' . $number;
                $reference = in_array($filename, [$destination, $layer->document->path], true) ? $number : $name;
                $state = $layer->number === $layer->document->published
                    ? __d('cde', 'Published') : __d('cde', 'Shared');
                ?>
                <label><input type="checkbox"
                    data-src="<?= $this->Url->build(['action' => 'snapshot', $id, $layer->id]) ?>"
                    data-checksum="<?= h($layer->checksum) ?>"
                    data-name="<?= h($name) ?>"
                    data-zip="<?= (int)str_ends_with(strtolower($layer->storage_path), '.ifczip') ?>">
                    <?= h($name . ' · ' . $state) ?>
                    <?php $match = __d('cde', 'Content matches revision {0} ({1}).', $reference, $state); ?>
                    <span class="ifc-match" hidden><?= h($match) ?></span>
                </label>
            <?php endforeach; ?>
        </div>
        <div>
            <strong><?= h(__d('cde', 'Element properties')) ?></strong>
            <div data-properties><?= h(__d('cde', 'Select a model element to inspect it.')) ?></div>
        </div>
    </div>
    <?= $this->Form->create(null, [
        'url' => ['action' => 'capture', $project->id], 'type' => 'file', 'hidden' => true, 'data-capture' => '1',
    ]) ?>
    <?= $this->Form->text('ticket') ?>
    <?= $this->Form->file('image') ?>
    <?= $this->Form->end() ?>
</section>
<?= $this->Html->script('Cde.ifc/viewer', ['type' => 'module', 'timestamp' => 'force']) ?>
