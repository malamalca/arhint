<?php
/**
 * @var \App\View\AppView $this
 * @var \Marketing\Model\Entity\MarketingCampaign $campaign
 * @var array $attachments
 */

?>
<div id="campaign-upload-error" role="alert" class="error-message"><?= h(implode(' ', $campaign->getError('uploads'))) ?></div>
<fieldset id="campaign-files" <?= !$attachments ? 'hidden' : '' ?>
    data-remove="<?= h(__d('marketing', 'Remove')) ?>" data-insert="<?= h(__d('marketing', 'Insert image')) ?>">
    <legend><?= __d('marketing', 'Attachments') ?></legend>
    <div id="campaign-file-list">
        <?php foreach ($attachments as $file) : ?>
            <?php
                $staged = !empty($file['staged']);
                $url = $this->Url->build($staged
                    ? ['action' => 'stagedAttachment', $file['id']]
                    : ['action' => 'attachment', $campaign->id, $file['id']]);
            ?>
            <div class="campaign-file" data-name="<?= h($file['filename']) ?>" data-size="<?= $file['size'] ?>">
                <?php if (str_starts_with($file['mimetype'], 'image/')) : ?>
                    <button type="button" class="btn tonal" title="<?= h(__d('marketing', 'Insert image')) ?>">
                        <img src="<?= h($url) ?>" alt="<?= h($file['filename']) ?>">
                    </button>
                <?php endif; ?>
                <a href="<?= h($url) ?>?download=1"><?= h($file['filename']) ?></a>
                <small><?= ceil($file['size'] / 1024) ?> KB</small>
                <?php if ($staged) : ?>
                    <input type="hidden" name="staged_files[]" value="<?= h($file['id']) ?>">
                    <button type="button" class="btn tonal" data-remove><?= __d('marketing', 'Remove') ?></button>
                <?php else : ?>
                    <label><input type="checkbox" name="remove_files[]" value="<?= h($file['id']) ?>">
                        <span><?= __d('marketing', 'Remove') ?></span></label>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
</fieldset>
<style>
    #campaign-files { min-width: 0; overflow-wrap: anywhere; }
    #campaign-files .campaign-file {
        display: flex; align-items: center; flex-wrap: wrap; gap: .75rem; margin: .5rem 0;
    }
    #campaign-files .campaign-file img { width: 56px; height: 40px; object-fit: contain; }
    #campaign-files .campaign-file button { height: auto; padding: 4px 10px; }
    #campaign-files .campaign-file:has(:checked) a { text-decoration: line-through; }
</style>
