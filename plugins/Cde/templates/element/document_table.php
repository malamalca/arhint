<?php
declare(strict_types=1);

use Cde\Lib\DocumentCatalog;
use Cde\Lib\DocumentMetadata;
use Cde\Lib\Issue;
use Cde\Lib\Review;

/** @var \App\View\AppView $this */
$types = DocumentMetadata::types();
$states = DocumentCatalog::labels();
$selectedState = $filters['state'] ?? '';
?>
<table class="document-register">
    <thead><tr>
        <th><?= h(__d('cde', 'Document')) ?></th>
        <th><?= h(__d('cde', 'State and revision')) ?></th>
        <th><?= h(__d('cde', 'Purpose')) ?></th>
        <th><?= h(__d('cde', 'Responsible designer')) ?></th>
        <th aria-label="<?= h(__d('cde', 'File actions')) ?>"></th>
    </tr></thead>
    <tbody>
    <?php foreach ($items as $row) : ?>
        <?php
        $meta = $row['metadata'];
        $revision = $row['states'][$selectedState] ?? $row['revision'];
        $entry = $row['working'] ? ($exports[$row['filename']] ?? null) : null;
        $link = ['action' => 'document', $id, $row['doc']->id];
        $path = $row['filename'];
        $working = $row['working'] && !array_key_exists('missing', $row['states']);
        $name = DocumentMetadata::label($meta);
        $designer = $names[$meta['responsible_id'] ?? ''] ?? null;
        $format = strtoupper(pathinfo($path, PATHINFO_EXTENSION));
        $attributes = [$row['discipline'], $types[$meta['document_type']], $meta['location']];
        if (!in_array(pathinfo($path, PATHINFO_FILENAME), [$meta['document_no'], $meta['title']], true)) {
            $attributes[] = basename($path);
        }
        if ($working) {
            $target = ['action' => 'preview', $id, $stage, '?' => ['path' => $path, 'from' => 'catalog']];
            $open = __d('cde', 'Open working copy');
        } elseif ($revision) {
            $target = ['action' => 'review', $id, $revision->id];
            $open = __d('cde', 'Open revision') . sprintf(' R%02d', $revision->number);
        } else {
            $target = $link;
            $open = __d('cde', 'Document details');
        }
        ?>
        <tr>
            <td>
                <a class="file" href="<?= $this->Url->build($target) ?>" title="<?= h($open . ' · ' . $path) ?>"
                    aria-haspopup="dialog" aria-keyshortcuts="Shift+F10">
                    <span class="file-format"><?= h($format ?: '—') ?></span>
                    <span>
                        <strong><?= h($name) ?></strong>
                        <small><?= h(implode(' · ', array_filter([
                            $working ? 'WIP' : ($revision ? sprintf('R%02d', $revision->number) : ''),
                            ...$attributes,
                        ]))) ?></small>
                    </span>
                </a>
            </td>
            <td>
                <?= $this->element('Cde.states', ['id' => $id, 'versions' => $row['states']]) ?>
                <?php if ($tab !== 'catalog') : ?>
                    <small title="<?= h(__d('cde', 'Submitted')) ?>"><?= h($revision->created) ?></small>
                <?php endif; ?>
                <?php if ($working && isset($conflicts[$row['doc']->id])) : ?>
                    <small><?= h(__d('cde', 'Release name also used by {0}', $conflicts[$row['doc']->id])) ?></small>
                <?php endif; ?>
                <?php foreach ($suggestions[$row['doc']->id] ?? [] as $match) : ?>
                    <?php $hint = __d('cde', 'Possible move. Relink to {0}', $match); ?>
                    <small><?= $this->Html->link($hint, $link + ['?' => ['relink' => $match]]) ?></small>
                <?php endforeach; ?>
                <?php if ($entry && !$entry->ready && !$entry->read_failed) : ?>
                    <small><?= h(__d('cde', 'Waiting for stable scan')) ?></small>
                <?php endif; ?>
            </td>
            <td>
                <?php if ($revision) : ?>
                    <?= h(Issue::purpose($revision)) ?>
                    <small><?= h(Issue::usage($revision)) ?></small>
                <?php else : ?>
                    <span class="placeholder">—</span>
                <?php endif; ?>
            </td>
            <td><?= $designer ? h($designer) : '<span class="placeholder">—</span>' ?></td>
            <td>
                <div class="row-tools">
                    <?php if ($tab !== 'history') : ?>
                        <a href="<?= $this->Url->build($link) ?>" title="<?= h(__d('cde', 'Document details')) ?>"
                            aria-label="<?= h(__d('cde', 'Document details') . ' · ' . $name) ?>">
                            <svg aria-hidden="true" viewBox="0 0 24 24">
                                <circle cx="12" cy="12" r="9"/><path d="M12 11v5m0-9v.5"/>
                            </svg>
                        </a>
                    <?php endif; ?>
                    <button type="button" data-row-actions aria-haspopup="dialog" aria-expanded="false"
                        aria-controls="file-actions" title="<?= h(__d('cde', 'File actions')) ?>"
                        aria-label="<?= h(__d('cde', 'File actions') . ' · ' . $name) ?>">
                        <svg aria-hidden="true" viewBox="0 0 24 24">
                            <path d="M5 12h.1m6.9 0h.1m6.9 0h.1" stroke-width="3.5"/>
                        </svg>
                    </button>
                </div>
                <template>
                    <strong><?= h($name) ?></strong>
                    <?= $this->Html->link($open, $target) ?>
                    <?php if ($tab !== 'history' && ($working || $revision)) : ?>
                        <?= $this->Html->link(__d('cde', 'Document details'), $link) ?>
                    <?php endif; ?>
                    <?php
                    $versions = [];
                    foreach ($row['states'] as $state => $version) {
                        if ($version && ($working || $version->id !== $revision->id)) {
                            $versions[$version->id]['number'] = $version->number;
                            $versions[$version->id]['states'][] = $states[$state];
                        }
                    }
                    ?>
                    <?php foreach ($versions as $versionId => $version) : ?>
                        <?= $this->Html->link(__d('cde', 'Open revision') . sprintf(' R%02d', $version['number'])
                            . ' · ' . implode(', ', $version['states']), ['action' => 'review', $id, $versionId]) ?>
                    <?php endforeach; ?>
                    <?php if ($working) : ?>
                        <?= $this->Html->link(__d('cde', 'Download WIP'), [
                            'action' => 'download', $id, $stage, '?' => ['path' => $path],
                        ]) ?>
                    <?php elseif ($revision) : ?>
                        <?= $this->Html->link(__d('cde', 'Download file') . sprintf(' · R%02d', $revision->number), [
                            'action' => 'snapshot', $id, $revision->id,
                        ]) ?>
                    <?php endif; ?>
                    <?php if ($tab !== 'catalog') : ?>
                        <details>
                            <summary><?= h(__d('cde', 'Revision details')) ?></summary>
                            <div>
                                <?= h(__d('cde', 'Document ID')) ?> · <?= h($row['doc']->id) ?><br>
                                SHA-256 · <?= h($revision->checksum) ?><br>
                                <?php $events = [
                                    [__d('cde', 'Submitted'), $revision->created, $revision->author_id],
                                    [__d('cde', 'Shared'), $revision->shared_at, $revision->shared_by],
                                    [__d('cde', 'Published'), $revision->published_at, $revision->published_by],
                                ]; ?>
                                <?php foreach ($events as [$label, $date, $actor]) : ?>
                                    <?php if ($date) : ?>
                                        <?= h($label . ' · ' . $date . ' · ' . ($names[$actor] ?? $actor)) ?><br>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                        </details>
                    <?php endif; ?>
                    <?php if (in_array($tab, ['shared', 'published'], true)) : ?>
                        <?= $this->element('Cde.withdraw', ['id' => $id, 'revision' => $revision, 'state' => $tab]) ?>
                    <?php endif; ?>
                    <?php if ($tab === 'catalog' && $working && !$readOnly && !isset($conflicts[$row['doc']->id])) : ?>
                        <?php if ($entry?->ready && $entry->checksum && !$entry->read_failed) : ?>
                            <?= $this->element('Cde.submit_revision', [
                                'id' => $id, 'item' => $entry, 'last' => $row['revision'], 'direct' => false,
                            ]) ?>
                        <?php elseif (!$entry && (!$revision || Review::canResubmit($revision, $row['doc']))) : ?>
                            <?php $target['?']['submission'] = 1; ?>
                            <details data-submission="<?= $this->Url->build($target) ?>">
                                <summary><?= h(__d('cde', 'Submit revision')) ?></summary>
                                <?php $error = __d('cde', 'The working file changed. Refresh and try again.'); ?>
                                <div role="status" data-error="<?= h($error) ?>">…</div>
                            </details>
                        <?php endif; ?>
                    <?php endif; ?>
                </template>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<div id="file-actions" popover="auto" role="dialog" aria-label="<?= h(__d('cde', 'File actions')) ?>"></div>
