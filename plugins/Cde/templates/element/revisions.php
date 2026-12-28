<?php
declare(strict_types=1);

use Cde\Lib\DocumentCatalog;
use Cde\Lib\DocumentMetadata;
use Cde\Lib\Issue;
use Cde\Lib\Workflow;

/** @var \App\View\AppView $this */
$labels = DocumentCatalog::labels();
$types = DocumentMetadata::types();
$history = $tab === 'history';
?>
<?php if (isset($filters)) : ?>
    <?= $this->element('Cde.filters', [
        'id' => $id, 'url' => $url, 'activeDisciplines' => $activeDisciplines,
        'heading' => $tabs[$tab], 'count' => count($rows),
    ]) ?>
<?php else : ?>
    <h2><?= h($tabs[$tab]) ?><?php if ($tab !== 'reviews') : ?> <small><?= count($rows) ?></small><?php endif; ?></h2>
<?php endif; ?>
<table class="revisions">
    <thead><tr>
        <th><?= h($history ? __d('cde', 'Rev.') : __d('cde', 'Document')) ?></th>
        <th><?= h($history ? __d('cde', 'Submitted') : __d('cde', 'Rev.')) ?></th>
        <th><?= h(__d('cde', 'State')) ?></th>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $revision) : ?>
        <?php
        $doc = $revision->document;
        $number = $revision->number;
        $states = array_map(fn($state) => $labels[$state], DocumentCatalog::states($revision));
        $meta = DocumentMetadata::submitted($revision);
        ?>
        <tr>
            <td>
                <?php if ($history) : ?>
                    <strong><?= $this->Html->link(
                        sprintf('R%02d · %s', $number, Issue::purpose($revision)),
                        ['action' => 'review', $id, $revision->id],
                    ) ?></strong>
                <?php else : ?>
                    <?= $this->element('Cde.document_label', [
                        'meta' => $meta, 'path' => Workflow::destination($doc),
                        'target' => ['action' => 'review', $id, $revision->id],
                        'attributes' => [Issue::purpose($revision)],
                        'documentUrl' => ['action' => 'document', $id, $doc->id],
                    ]) ?>
                <?php endif; ?>
                <small><?= h(Issue::usage($revision)) ?></small>
                <details>
                    <summary><?= h(__d('cde', 'Revision details')) ?></summary>
                    <?php if ($history) : ?>
                        <?= h(DocumentMetadata::label($meta)) ?><br>
                    <?php else : ?>
                        <?= h(__d('cde', 'Document ID')) ?> · <?= h($doc->id) ?><br>
                    <?php endif; ?>
                    <?= h(implode(' · ', array_filter([
                        $types[$meta['document_type']], $meta['location'],
                        $names[$meta['responsible_id'] ?? ''] ?? $meta['responsible_id'],
                    ]))) ?><br>
                    SHA-256 · <?= h($revision->checksum) ?><br>
                    <?= h(__d('cde', 'Submitted')) ?> · <?= h($revision->created) ?> · <?= h($names[$revision->author_id] ?? $revision->author_id) ?>
                    <?php if ($revision->shared_at) : ?>
                        <br><?= h(__d('cde', 'Shared')) ?> · <?= h($revision->shared_at) ?> · <?= h($names[$revision->shared_by] ?? $revision->shared_by) ?>
                    <?php endif; ?>
                    <?php if ($revision->published_at) : ?>
                        <br><?= h(__d('cde', 'Published')) ?> · <?= h($revision->published_at) ?> · <?= h($names[$revision->published_by] ?? $revision->published_by) ?>
                    <?php endif; ?>
                </details>
            </td>
            <td><?= $history ? h($revision->created) : sprintf('R%02d', $number) ?></td>
            <td class="state">
                <?= h(implode(' · ', $states)) ?>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$rows) : ?>
        <tr><td class="empty" colspan="3"><?= h(__d('cde', 'No revisions to display.')) ?></td></tr>
    <?php endif; ?>
    </tbody>
</table>
