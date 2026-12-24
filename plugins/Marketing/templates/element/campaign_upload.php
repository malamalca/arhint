<?php
use Marketing\Lib\CampaignUpload;

$images = array_keys(array_filter(CampaignUpload::TYPES, fn($type) => str_starts_with($type, 'image/')));
$documents = array_diff(array_keys(CampaignUpload::TYPES), $images);
?>
<div class="input-field campaign-source" data-for="image">
    <select name="imageSource" id="campaign-source" class="browser-default no-autoinit">
        <option value="url">URL</option>
        <option value="upload"><?= __d('marketing', 'Upload an image') ?></option>
    </select>
    <label for="campaign-source"><?= __d('marketing', 'Image source') ?></label>
</div>
<div class="campaign-picker" data-for="image attachment"
    data-count="<?= CampaignUpload::MAX_FILES ?>" data-total="<?= CampaignUpload::MAX_TOTAL ?>"
    data-size="<?= CampaignUpload::MAX_SIZE ?>"
    data-images=".<?= implode(',.', $images) ?>" data-documents=".<?= implode(',.', $documents) ?>"
    data-limit="<?= h(__d('marketing', 'Upload failed. Use up to 10 non-empty files, 2 MB each and 6 MB in total.')) ?>"
    data-duplicate="<?= h(__d('marketing', 'Attachment names must be unique.')) ?>"
    data-invalid="<?= h(__d('marketing', 'Unsupported file type or invalid filename.')) ?>"
    data-failed="<?= h(__d('marketing', 'Upload failed. Please try again.')) ?>"
    data-add="<?= h(__d('marketing', 'Add')) ?>" data-busy="<?= h(__d('marketing', 'Uploading…')) ?>"
    data-help="<?= h(__d('marketing', 'Up to 10 files, 2 MB each and 6 MB in total.')) ?>">
    <label class="btn tonal">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor"
            stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M12 16V3m-6 6 6-6 6 6M4 15v5h16v-5"/>
        </svg>
        <span data-for="image"><?= __d('marketing', 'Choose an image') ?></span>
        <span data-for="attachment"><?= __d('marketing', 'Choose files') ?></span>
        <input type="file" id="campaign-picker" name="uploads[]" multiple required
            aria-describedby="campaign-file-types campaign-upload-status">
    </label>
    <span id="campaign-filenames"></span>
    <small id="campaign-file-types"></small>
</div>
<div id="campaign-upload-status" class="error-message" role="alert" data-for="image attachment"></div>
<style>
    .richtext-tools :is(.campaign-source, .campaign-picker, #campaign-upload-status) { grid-column: 1 / -1; }
    .richtext-tools #campaign-upload-status:empty { display: none; }
    .campaign-picker { overflow-wrap: anywhere; }
    .campaign-picker label.btn {
        position: relative; overflow: hidden; display: flex; justify-content: center; gap: .5rem; width: 100%;
    }
    #campaign-filenames:not(:empty) { display: block; margin-top: .5rem; }
    .campaign-picker label:focus-within { outline: 2px solid var(--md-sys-color-primary); }
    #campaign-picker { position: absolute; inset: 0; width: 100%; height: 100%; opacity: 0; cursor: pointer; }
    #campaign-file-types { display: block; margin-top: .5rem; font-size: .875rem; }
</style>
