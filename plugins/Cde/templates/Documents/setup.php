<?php
declare(strict_types=1);

use Cde\Lib\StageLayout;
use Projects\Lib\CdeRole;

/** @var \App\View\AppView $this */
$saved = $stages + ($space->disabled_stages ?? []);
$templates = array_replace(CdeRole::stages(), array_map(fn($stage) => $stage['folder'], $saved));
$disciplines = CdeRole::disciplines($saved);
$folderOptions = [];
foreach ($folders as $path) {
    if (str_contains($path, '/')) {
        $folderOptions[explode('/', $path, 2)[0]][$path] = $path;
    } else {
        $folderOptions[$path] = $path;
    }
}
?>
<h1>
    <?= h($space
        ? __d('cde', 'Stages and disciplines') : __d('cde', 'Link a project folder in Synology File Station')) ?>
</h1>
<?php if ($setupError !== null) : ?>
    <p class="message error" role="alert"><?= h($setupError) ?></p>
    <code><?= h('Cde.roots.' . $project->owner_id) ?><?= $root ? ' → ' . h($root) : '' ?></code>
<?php elseif ($space || $folders) : ?>
    <?= $this->Form->create(null, ['class' => 'setup']) ?>
    <?php if ($space) : ?>
        <?= $this->Form->hidden('version', ['value' => $version]) ?>
        <strong><?= h($space->folder) ?></strong>
    <?php else : ?>
        <label for="folder"><?= h(__d('cde', 'Project folder')) ?></label>
        <?= $this->Form->select('folder', $folderOptions, [
            'empty' => true, 'required' => true, 'id' => 'folder',
        ]) ?>
    <?php endif; ?>
    <p>
        <?= h(__d(
            'cde',
            'Select the disciplines for each stage. Deselecting a stage or discipline removes only empty ' .
            'standard folders created by CDE. Existing folders and files are kept.',
        )) ?>
    </p>
    <p>
        <?= h(__d('cde', 'Disabled stages retain their settings. Complete a stage with current releases instead.')) ?>
    </p>
    <?= $this->Form->control('independent_review', [
        'type' => 'checkbox', 'checked' => (bool)($space->independent_review ?? false),
        'label' => __d('cde', 'Require someone other than the submitter to approve sharing and publication'),
    ]) ?>
    <div class="stage-list">
        <?php foreach ($templates as $code => $folder) : ?>
            <fieldset class="stage-row">
                <legend>
                    <label>
                        <?= $this->Form->checkbox('stages.' . $code, [
                            'value' => $code,
                            'checked' => $space ? isset($stages[$code]) : !in_array($code, ['IDZ', 'IDP', 'PZR'], true),
                        ]) ?>
                        <?= h($folder) ?>
                    </label>
                </legend>
                <?= $this->Form->control('status.' . $code, [
                    'options' => StageLayout::statuses(), 'default' => $saved[$code]['status'] ?? 'active',
                    'label' => __d('cde', 'Stage status'),
                ]) ?>
                <div class="discipline-list" data-stage="<?= h($code) ?>">
                    <?= $this->Form->multiCheckbox('disciplines.' . $code, array_combine($disciplines, $disciplines), [
                        'val' => $saved[$code]['disciplines'] ?? CdeRole::disciplines(),
                    ]) ?>
                    <details class="add-discipline">
                        <summary>+ <?= h(__d('cde', 'Add discipline')) ?></summary>
                        <?= $this->Form->control('additional.' . $code, [
                            'type' => 'text', 'label' => __d('cde', 'Discipline code'), 'maxlength' => 24,
                            'autocomplete' => 'off', 'placeholder' => 'GEO', 'id' => 'discipline-' . $code,
                            'data-invalid' => __d('cde', 'Enter a valid discipline code.'),
                        ]) ?>
                        <button type="button" hidden><?= h(__d('cde', 'Add discipline')) ?></button>
                        <p>
                            <?= h(__d(
                                'cde',
                                'Start with a letter. Use A–Z, digits, underscores or hyphens. Save the ' .
                                'project settings to create the folders.',
                            )) ?>
                        </p>
                    </details>
                </div>
            </fieldset>
        <?php endforeach; ?>
    </div>
    <p><?= h(__d('cde', 'Automatic project folders')) ?> · 00_PROJECT · 04_CONSTRUCTION · 06_HANDOVER</p>
    <?php if (!$space) : ?>
        <p>
            <?= h(__d(
                'cde',
                'CDE adds missing WIP, Shared and Published folders for each stage and a shared revision store.',
            )) ?>
        </p>
    <?php endif; ?>
    <?= $this->Form->button($space ? __d('cde', 'Save changes') : __d('cde', 'Link and create folders')) ?>
    <?= $this->Form->end() ?>
<?php else : ?>
    <p><?= h(__d('cde', 'No available project folders.')) ?></p>
    <code><?= h($root) ?></code>
<?php endif; ?>
<?= $this->Html->link(__d('cde', 'Back to documents'), [
    'action' => 'index', $project->id, '?' => ['stage' => $stage],
]) ?>
