<?php
declare(strict_types=1);

use Cde\Lib\DocumentMetadata;

/** @var \App\View\AppView $this */
$meta = DocumentMetadata::submitted($printed);
$valid = $current && $current->id === $printed->id;
?>
<section class="document-card site-check" data-online>
    <p><?= h(__d('cde', 'Drawing verification')) ?> · PZI</p>
    <h1><?= h($meta['document_no'] . ' · ' . $meta['title']) ?></h1>
    <p><?= h(__d('cde', 'Printed revision')) ?> · <?= sprintf('R%02d', $printed->number) ?></p>
    <?= $this->element('Cde.online') ?>
    <div data-result>
        <p class="message <?= $valid ? 'authorized' : 'error' ?>" role="status"><?= h($valid
            ? __d('cde', 'Authorized for construction')
            : __d('cde', 'Superseded revision. Do not use for current work.')) ?></p>
        <?php if ($current) : ?>
            <?= $this->Html->link(__d('cde', 'Open current revision') . sprintf(' · R%02d', $current->number),
                ['action' => 'review', $id, $current->id], ['class' => 'btn', 'role' => 'button']) ?>
        <?php else : ?>
            <p><?= h(__d('cde', 'No current revision is authorized for construction.')) ?></p>
        <?php endif; ?>
    </div>
    <p><?= $this->Html->link(__d('cde', 'Construction site'), [
        'action' => 'index', $id, '?' => ['stage' => 'PZI', 'tab' => 'site'],
    ]) ?></p>
</section>
