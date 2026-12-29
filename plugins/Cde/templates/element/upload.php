<?php
declare(strict_types=1);

use Cake\Core\Configure;

/** @var \App\View\AppView $this */
$extensions = (array)Configure::read('Cde.extensions');
$limit = (int)Configure::read('Cde.maxUploadBytes');
?>
<?= $this->Form->create(null, [
    'url' => ['action' => 'upload', $id, $stage], 'type' => 'file', 'id' => 'upload', 'class' => 'upload-card',
    'hidden' => true,
]) ?>
<?php
// The browser supplies the file through the formdata event. Keep it in the signed field list.
$this->Form->getFormProtector()?->addField('file');
?>
<div class="upload-target">
    <?= $this->Form->hidden('folder', ['value' => $uploadFolder]) ?>
    <span>WIP / <?= h(str_replace('/', ' / ', $uploadFolder)) ?></span>
    <button type="button" class="close-upload" aria-label="<?= h(__d('cde', 'Close')) ?>">×</button>
</div>
<button type="button" class="dropzone" data-accept="<?= h('.' . implode(',.', $extensions)) ?>"
    data-limit="<?= $limit ?>" data-invalid="<?= h(__d('cde', 'Check the file name, type and upload size.')) ?>"
    data-single="<?= h(__d('cde', 'Upload one file at a time.')) ?>"
    data-busy="<?= h(__d('cde', 'Uploading…')) ?>">
    <svg aria-hidden="true" viewBox="0 0 24 24">
        <path d="M12 16V3m-5 5 5-5 5 5M3 15v4a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-4"/>
    </svg>
    <strong><?= h(__d('cde', 'Drop a file here or click to choose')) ?></strong>
    <span><?= h(__d('cde', 'Up to {0}', $this->Number->toReadableSize($limit))) ?></span>
</button>
<output role="status" aria-live="polite"></output>
<?= $this->Form->end() ?>
