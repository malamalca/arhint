<?php
declare(strict_types=1);

use Cde\Lib\DocumentCatalog;
use Cde\Lib\DocumentMetadata;
use Cde\Lib\Issue;

/** @var \App\View\AppView $this */
$types = DocumentMetadata::types();
$labels = DocumentCatalog::labels();
?>
<section class="catalog">
    <?= $this->element('Cde.filters', [
        'id' => $id, 'url' => $url, 'activeDisciplines' => $activeDisciplines,
        'heading' => __d('cde', 'Document register'), 'count' => count($catalog),
    ]) ?>
    <?php if (!$catalog) : ?>
        <div class="empty">
            <?= h(__d('cde', 'No matching documents.')) ?>
            <?php if ($canWork && !array_filter($filters)) : ?>
                <p><?= h(__d('cde', 'Submit a revision from the WIP file menu or Exports. Saving alone creates no revision.')) ?></p>
                <?= $this->Html->link(__d('cde', 'Browse WIP'), $url(['tab' => 'documents'])) ?>
            <?php endif; ?>
        </div>
    <?php else : ?>
        <table>
            <thead><tr>
                <th><?= h(__d('cde', 'Document')) ?></th>
                <th><?= h(__d('cde', 'Responsible designer')) ?></th>
                <th><?= h(__d('cde', 'State')) ?></th>
                <th><?= h(__d('cde', 'Purpose')) ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($catalog as $row) : ?>
                <?php
                $meta = $row['metadata'];
                $revision = $filters['state'] === '' ? $row['revision'] : $row['states'][$filters['state']];
                $link = ['action' => 'document', $id, $row['doc']->id];
                $preview = $row['working']
                    ? ['action' => 'preview', $id, $stage, '?' => ['path' => $row['filename'], 'from' => 'catalog']]
                    : ['action' => 'review', $id, $revision->id];
                ?>
                <tr>
                    <td>
                        <a href="<?= $this->Url->build($link) ?>">
                            <strong><?= h($meta['document_no']) ?></strong>
                            <?= $meta['title'] === $meta['document_no'] ? '' : h(' · ' . $meta['title']) ?>
                        </a>
                        <small><?= h(implode(' · ', array_filter([
                            $row['discipline'], $types[$meta['document_type']], $meta['location'],
                        ]))) ?></small>
                        <small><?= $this->Html->link($row['filename'], $preview) ?></small>
                    </td>
                    <td><?= h($names[$meta['responsible_id'] ?? ''] ?? '—') ?></td>
                    <td>
                        <?= $this->element('Cde.states', ['id' => $id, 'versions' => $row['states']]) ?>
                    </td>
                    <td>
                        <?php if ($revision) : ?>
                            <?= h(Issue::purpose($revision)) ?>
                            <small><?= h(Issue::usage($revision)) ?></small>
                            <small><?= $this->Html->link(sprintf('R%02d', $revision->number) . ' · ' .
                                __d('cde', 'Open revision'), [
                                'action' => 'review', $id, $revision->id,
                            ], ['title' => h(basename($revision->storage_path))]) ?></small>
                        <?php else : ?>
                            —
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
