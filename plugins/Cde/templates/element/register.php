<?php
declare(strict_types=1);

use Cde\Lib\DocumentMetadata;
use Cde\Lib\StageLayout;

/** @var \App\View\AppView $this */
$request = $this->getRequest();
$q = $request->getQuery('q', '');
$q = is_string($q) ? trim($q) : '';
$exportView = $tab === 'exports';
$trash = $tab === 'trash';
$flat = $trash || $request->getQuery('all') === '1' || $q !== '' || $tab === 'models';
$from = $tab === 'documents' && $flat ? 'all' : $tab;
$rows = $exportView ? $exports : $visible;
$isModel = static fn($path) => in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['ifc', 'ifczip'], true);
foreach ($rows as $path => $item) {
    $document = $documents[$path] ?? null;
    $searchable = $path;
    if ($document && $q !== '') {
        $meta = DocumentMetadata::current($document);
        $searchable .= ' ' . $meta['document_no'] . ' ' . $meta['title'] . ' ' . $meta['location'];
    }
    if (
        ($flat && $item->is_folder) || ($tab === 'models' && !$isModel($path)) ||
        ($q !== '' && mb_stripos($searchable, $q) === false)
    ) {
        unset($rows[$path]);
    }
}
$home = $role->managesFiles() ? '' : $discipline;
$exportFolders = StageLayout::exportFolders($stages[$stage]);
$manageExports = $role->managesFiles() && !$readOnly;
?>
<div class="tools file-tools">
    <?php if ($exportView) : ?>
        <h2><?= h($tabs['exports']) ?> <small><?= count($rows) ?></small></h2>
    <?php else : ?>
        <nav class="views" aria-label="WIP">
            <?= $this->Html->link(__d('cde', 'Folders'), $url(['tab' => 'documents']), [
                'aria-current' => !$flat ? 'page' : null,
            ]) ?>
            <?= $this->Html->link(__d('cde', 'All files'), $url(['tab' => 'documents', 'all' => 1]), [
                'aria-current' => $from === 'all' ? 'page' : null,
            ]) ?>
            <?= $this->Html->link(__d('cde', 'Models'), $url(['tab' => 'models']), [
                'aria-current' => $tab === 'models' ? 'page' : null,
            ]) ?>
            <?= $this->Html->link(__d('cde', 'Trash'), $url(['tab' => 'trash']), [
                'aria-current' => $trash ? 'page' : null,
            ]) ?>
        </nav>
    <?php endif; ?>
    <div class="file-controls">
        <form id="file-search" role="search" action="<?= $this->Url->build(['action' => 'index', $id]) ?>" method="get" hidden>
            <input type="hidden" name="stage" value="<?= h($stage) ?>">
            <input type="hidden" name="tab" value="<?= h($tab) ?>">
            <?php if ($tab === 'documents' && $flat) : ?>
                <input type="hidden" name="all" value="1">
            <?php endif; ?>
            <input type="search" name="q" value="<?= h($q) ?>" aria-label="<?= h(__d('cde', 'Search')) ?>"
                placeholder="<?= h(__d('cde', 'Search')) ?>">
            <button type="submit"><?= h(__d('cde', 'Search')) ?></button>
        </form>
        <button type="button" class="icon lens" aria-controls="file-search" aria-expanded="false"
            aria-label="<?= h(__d('cde', 'Search')) ?>"><svg aria-hidden="true"><use href="#lens"/></svg></button>
        <?php if (!$exportView && !$trash && !$readOnly) : ?>
            <button type="button" class="btn" aria-expanded="false" aria-controls="upload">+ <?= h(__d('cde', 'Upload')) ?></button>
        <?php endif; ?>
    </div>
</div>
<?php if ($uploadFolder !== null && !$readOnly) : ?>
    <?= $this->element('Cde.upload', compact('id', 'uploadFolder')) ?>
<?php elseif (!$exportView && !$trash && !$readOnly) : ?>
    <div id="upload" class="message upload-notice" role="status" hidden tabindex="-1">
        <?= h($folder === '' && !$flat
            ? __d('cde', 'You cannot upload directly to WIP. Open a subfolder first.')
            : __d('cde', 'To upload a file, first open a writable folder in WIP.')) ?>
        <?php if ($flat) : ?>
            <?= $this->Html->link(__d('cde', 'Folders'), $url(['tab' => 'documents'])) ?>
        <?php endif; ?>
        <button type="button" class="close-upload" aria-label="<?= h(__d('cde', 'Close')) ?>">×</button>
    </div>
<?php endif; ?>
<?php if ($exportView) : ?>
    <p><?= h(__d('cde', 'Exports include files in selected WIP folders and their subfolders.')) ?>
        <?php if ($manageExports) : ?>
            <?= h(__d('cde', 'Use the folder menu in WIP to select export folders.')) ?>
        <?php endif; ?>
    </p>
    <?php if ($manageExports && isset($stages[$stage]['exports']) && $exportFolders) : ?>
        <details class="export-folders">
            <summary><?= h(__d('cde', 'Export folders')) ?> (<?= count($exportFolders) ?>)</summary>
            <?php foreach ($exportFolders as $exportFolder) : ?>
                <div>
                    <?= $this->Html->link($exportFolder, $url(['tab' => 'documents', 'folder' => $exportFolder])) ?>
                    <?= $this->Form->postButton(__d('cde', 'Remove from exports'), [
                        'action' => 'exportFolder', $id, $stage, '?' => ['from' => 'exports'],
                    ], ['data' => ['path' => $exportFolder, 'enabled' => '0']]) ?>
                </div>
            <?php endforeach; ?>
        </details>
    <?php endif; ?>
<?php elseif (!$flat) : ?>
    <p>
        <?= $this->Html->link('WIP' . ($home ? ' / ' . $home : ''), $url([])) ?>
        <?php $part = $home; ?>
        <?php foreach (array_filter(explode('/', substr($folder, strlen($home))), 'strlen') as $name) : ?>
            <?php $part = ltrim($part . '/' . $name, '/'); ?>
            / <?= $this->Html->link($name, $url(['folder' => $part])) ?>
        <?php endforeach; ?>
        <?php if (in_array($folder, $exportFolders, true)) : ?>
            <span class="export-badge"><?= h(__d('cde', 'Export folder')) ?></span>
        <?php endif; ?>
    </p>
<?php endif; ?>
<?php if ($q !== '') : ?>
    <p><?= h($q) ?> · <?= $this->Html->link(__d('cde', 'Clear filters'), $url($tab === 'documents' ? ['all' => 1] : [])) ?></p>
<?php endif; ?>
<table class="working">
    <thead><tr>
        <th><?= h(__d('cde', 'Document')) ?></th>
        <th><?= h(__d('cde', 'Modified')) ?></th>
        <th><?= h(__d('cde', 'Size')) ?></th>
        <?php if (!$trash) : ?>
            <th><?= h(__d('cde', 'State')) ?></th>
        <?php endif; ?>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $path => $item) : ?>
        <?php
        $path = (string)$path;
        $marked = $item->is_folder && in_array($path, $exportFolders, true);
        $doc = $documents[$path] ?? null;
        $last = $exportView && $doc ? ($latest[$doc->id] ?? null) : null;
        $ready = $exportView && $item->ready && $item->checksum;
        $same = $ready && $last && $last->checksum === $item->checksum;
        $target = $item->is_folder ? $url(['folder' => $path]) : [
            'action' => 'preview', $id, $stage,
            '?' => [
                'path' => $path, 'size' => $item->size, 'mtime' => $item->mtime,
                'from' => $from, 'q' => $q !== '' ? $q : null,
            ],
        ];
        $symbol = $item->is_folder ? 'folder' : ($isModel($path) ? 'cube' : 'file');
        ?>
        <tr>
            <td>
                <a class="file" href="<?= $this->Url->build($target) ?>" title="<?= h($path) ?>"
                    aria-haspopup="dialog" aria-keyshortcuts="Shift+F10">
                    <svg aria-hidden="true"><use href="#<?= $symbol ?>"/></svg>
                    <span><?= h(basename($path)) ?>
                        <?php if (($flat || $exportView) && dirname($path) !== '.') : ?>
                            <small><?= h(dirname($path)) ?></small>
                        <?php endif; ?>
                    </span>
                </a>
                <template>
                    <strong><?= h(basename($path)) ?></strong>
                    <?= $this->Html->link(__d('cde', 'Open'), $target) ?>
                    <?php if ($item->is_folder && $manageExports && $tab === 'documents') : ?>
                        <?= $this->Form->postButton(
                            $marked ? __d('cde', 'Remove from exports') : __d('cde', 'Set as export folder'),
                            ['action' => 'exportFolder', $id, $stage],
                            ['data' => ['path' => $path, 'enabled' => $marked ? '0' : '1']],
                        ) ?>
                    <?php elseif (!$item->is_folder) : ?>
                        <?= $this->element('Cde.file_actions', compact(
                            'id', 'path', 'item', 'doc', 'from', 'trash', 'ready', 'same', 'last',
                        )) ?>
                    <?php endif; ?>
                </template>
            </td>
            <td><?= $item->is_folder ? '' : h(date('d.m.Y H:i', $item->mtime)) ?></td>
            <td><?= $item->is_folder ? '' : h($this->Number->toReadableSize($item->size)) ?></td>
            <?php if (!$trash) : ?>
                <td class="state">
                    <?php if ($marked) : ?>
                        <span class="export-badge"><?= h(__d('cde', 'Export folder')) ?></span>
                    <?php elseif ($exportView) : ?>
                        <?php if (!$ready) : ?>
                            <?= h(__d('cde', 'Waiting for stable scan')) ?>
                        <?php elseif (!$same) : ?>
                            <?= h($last ? __d('cde', 'Changed') : __d('cde', 'New export')) ?>
                        <?php endif; ?>
                    <?php elseif ($doc && empty($currentStates[$doc->id])) : ?>
                        <?= $this->Html->link(__d('cde', 'Registered'), [
                            'action' => 'document', $id, $doc->id,
                        ]) ?>
                    <?php endif; ?>
                    <?php if ($doc && !empty($currentStates[$doc->id])) : ?>
                        <?= $this->element('Cde.states', ['id' => $id, 'versions' => $currentStates[$doc->id]]) ?>
                    <?php endif; ?>
                </td>
            <?php endif; ?>
        </tr>
    <?php endforeach; ?>
    <?php if (!$rows) : ?>
        <tr><td class="empty" colspan="<?= $trash ? 3 : 4 ?>"><?= h(__d('cde', 'No files to display.')) ?></td></tr>
    <?php endif; ?>
    </tbody>
</table>
<div id="file-actions" popover="auto" role="dialog" aria-label="<?= h(__d('cde', 'File actions')) ?>"></div>
<?php if ($exportView) : ?>
    <?= $this->element('Cde.scan_status') ?>
<?php endif; ?>
