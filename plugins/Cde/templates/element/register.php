<?php
declare(strict_types=1);

use Cde\Lib\DocumentMetadata;
use Cde\Lib\FileSort;
use Cde\Lib\StageLayout;

/** @var \App\View\AppView $this */
$request = $this->getRequest();
$q = $request->getQuery('q', '');
$q = is_string($q) ? trim($q) : '';
$trash = $tab === 'trash';
$flat = $trash || $request->getQuery('all') === '1' || $q !== '' || $tab === 'models';
$from = $tab === 'documents' && $flat ? 'all' : $tab;
$rows = $visible;
$isModel = static fn($path) => in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['ifc', 'ifczip'], true);
foreach ($rows as $path => $item) {
    $path = $item->path;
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
$sort = new FileSort($request->getQueryParams());
$sort->apply($rows);
$sortParams = $sort->params();
$wipUrl = static fn(array $query) => $url($query + $sortParams);
$context = array_filter([
    'folder' => $folder,
    'all' => $request->getQuery('all') === '1' ? '1' : '',
    'q' => $q,
], 'strlen');
$columns = ['name' => __d('cde', 'Name'), 'date' => __d('cde', 'Date'), 'size' => __d('cde', 'Size')];
$home = $role->managesFiles() ? '' : $discipline;
$exportFolders = StageLayout::exportFolders($stages[$stage]);
$manageExports = $role->managesFiles() && !$readOnly;
?>
<div class="tools file-tools">
    <nav class="views" aria-label="WIP">
        <?= $this->Html->link(__d('cde', 'Folders'), $wipUrl(['tab' => 'documents']), [
            'aria-current' => !$flat ? 'page' : null,
        ]) ?>
        <?= $this->Html->link(__d('cde', 'All files'), $wipUrl(['tab' => 'documents', 'all' => 1]), [
            'aria-current' => $from === 'all' ? 'page' : null,
        ]) ?>
        <?= $this->Html->link(__d('cde', 'Models'), $wipUrl(['tab' => 'models']), [
            'aria-current' => $tab === 'models' ? 'page' : null,
        ]) ?>
        <?= $this->Html->link(__d('cde', 'Trash'), $wipUrl(['tab' => 'trash']), [
            'aria-current' => $trash ? 'page' : null,
        ]) ?>
    </nav>
    <div class="file-controls">
        <form id="file-search" role="search"
            action="<?= $this->Url->build(['action' => 'index', $id]) ?>" method="get" hidden>
            <input type="hidden" name="stage" value="<?= h($stage) ?>">
            <input type="hidden" name="tab" value="<?= h($tab) ?>">
            <?php if ($tab === 'documents' && $flat) : ?>
                <input type="hidden" name="all" value="1">
            <?php endif; ?>
            <?php foreach ($sortParams as $key => $value) : ?>
                <input type="hidden" name="<?= h($key) ?>" value="<?= h($value) ?>">
            <?php endforeach; ?>
            <input type="search" name="q" value="<?= h($q) ?>" aria-label="<?= h(__d('cde', 'Search')) ?>"
                placeholder="<?= h(__d('cde', 'Search')) ?>">
            <button type="submit"><?= h(__d('cde', 'Search')) ?></button>
        </form>
        <button type="button" class="icon lens" aria-controls="file-search" aria-expanded="false"
            aria-label="<?= h(__d('cde', 'Search')) ?>"><svg aria-hidden="true"><use href="#lens"/></svg></button>
        <?php if (!$trash && !$readOnly) : ?>
            <button type="button" class="btn" aria-expanded="false" aria-controls="upload">+
                <?= h(__d('cde', 'Upload')) ?>
            </button>
        <?php endif; ?>
    </div>
</div>
<?php if ($uploadFolder !== null && !$readOnly) : ?>
    <?= $this->element('Cde.upload', compact('id', 'uploadFolder')) ?>
<?php elseif (!$trash && !$readOnly) : ?>
    <div id="upload" class="message upload-notice" role="status" hidden tabindex="-1">
        <?= h($folder === '' && !$flat
            ? __d('cde', 'You cannot upload directly to WIP. Open a subfolder first.')
            : __d('cde', 'To upload a file, first open a writable folder in WIP.')) ?>
        <?php if ($flat) : ?>
            <?= $this->Html->link(__d('cde', 'Folders'), $wipUrl(['tab' => 'documents'])) ?>
        <?php endif; ?>
        <button type="button" class="close-upload" aria-label="<?= h(__d('cde', 'Close')) ?>">×</button>
    </div>
<?php endif; ?>
<?php if (!$flat) : ?>
    <p>
        <?= $this->Html->link('WIP' . ($home ? ' / ' . $home : ''), $wipUrl([])) ?>
        <?php $part = $home; ?>
        <?php foreach (array_filter(explode('/', substr($folder, strlen($home))), 'strlen') as $name) : ?>
            <?php $part = ltrim($part . '/' . $name, '/'); ?>
            / <?= $this->Html->link($name, $wipUrl(['folder' => $part])) ?>
        <?php endforeach; ?>
        <?php if (in_array($folder, $exportFolders, true)) : ?>
            <span class="export-folder">
                <svg aria-hidden="true"><use href="#folder-export"/></svg>
                <?= h(__d('cde', 'Export folder')) ?>
            </span>
        <?php endif; ?>
    </p>
<?php endif; ?>
<?php if ($q !== '') : ?>
    <p><?= h($q) ?>
        · <?= $this->Html->link(__d('cde', 'Clear filters'), $wipUrl($tab === 'documents' ? ['all' => 1] : [])) ?></p>
<?php endif; ?>
<table class="working">
    <thead><tr>
        <?php foreach ($columns as $key => $label) : ?>
            <?php
            $active = $sort->key === $key;
            $direction = $sort->descending ? 'descending' : 'ascending';
            $arrow = $active ? ($sort->descending ? '↓' : '↑') : '↕';
            $next = $sort->next($key);
            $field = $key === 'date' ? __d('cde', 'Modified') : $label;
            $title = $next['direction'] === 'asc'
                ? __d('cde', '{0} – sort ascending', $field)
                : __d('cde', '{0} – sort descending', $field);
            ?>
            <th scope="col"<?= $active ? ' aria-sort="' . $direction . '"' : '' ?>>
                <a href="<?= $this->Url->build($url($next + $context)) ?>" title="<?= h($title) ?>">
                    <?= h($label) ?><span aria-hidden="true"><?= $arrow ?></span>
                </a>
            </th>
        <?php endforeach; ?>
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
        $versions = $doc && !$trash ? ($currentStates[$doc->id] ?? []) : [];
        $open = $item->is_folder ? __d('cde', 'Open') : ($trash ? __d('cde', 'Preview') : __d('cde', 'WIP preview'));
        $target = $item->is_folder ? $wipUrl(['folder' => $path]) : [
            'action' => 'preview', $id, $stage,
            '?' => [
                'path' => $path, 'size' => $item->size, 'mtime' => $item->mtime,
                'from' => $from, 'q' => $q !== '' ? $q : null,
            ] + $sortParams,
        ];
        $symbol = $item->is_folder
            ? ($marked ? 'folder-export' : 'folder')
            : ($isModel($path) ? 'cube' : 'file');
        ?>
        <tr>
            <td>
                <a class="file" href="<?= $this->Url->build($target) ?>" title="<?= h($path) ?>"
                    aria-haspopup="dialog" aria-keyshortcuts="Shift+F10">
                    <svg aria-hidden="true"><use href="#<?= $symbol ?>"/></svg>
                    <span><?= h(basename($path)) ?>
                        <?php if ($marked) : ?>
                            <small class="export-folder"><?= h(__d('cde', 'Export folder')) ?></small>
                        <?php elseif ($flat && dirname($path) !== '.') : ?>
                            <small><?= h(dirname($path)) ?></small>
                        <?php endif; ?>
                    </span>
                </a>
                <template>
                    <strong><?= h(basename($path)) ?></strong>
                    <?= $this->Html->link($open, $target) ?>
                    <?php if ($versions) : ?>
                        <?= $this->element('Cde.states', compact('id', 'versions') + ['menu' => true]) ?>
                    <?php endif; ?>
                    <?php if ($item->is_folder && $manageExports && $tab === 'documents') : ?>
                        <?= $this->Form->postButton(
                            $marked ? __d('cde', 'Remove from exports') : __d('cde', 'Set as export folder'),
                            ['action' => 'exportFolder', $id, $stage],
                            ['data' => ['path' => $path, 'enabled' => $marked ? '0' : '1']],
                        ) ?>
                    <?php elseif (!$item->is_folder) : ?>
                        <?= $this->element('Cde.file_actions', compact(
                            'id',
                            'path',
                            'item',
                            'doc',
                            'from',
                            'trash',
                        )) ?>
                    <?php endif; ?>
                </template>
            </td>
            <td><?= $item->is_folder ? '' : h(date('d.m.Y H:i', $item->mtime)) ?></td>
            <td><?= $item->is_folder ? '' : h($this->Number->toReadableSize($item->size)) ?></td>
            <?php if (!$trash) : ?>
                <td class="state">
                    <?php if ($doc && !$versions) : ?>
                        <div class="revision-states">
                            <?= $this->Html->link(__d('cde', 'Registered'), [
                                'action' => 'document', $id, $doc->id,
                            ]) ?>
                        </div>
                    <?php elseif ($versions) : ?>
                        <?= $this->element('Cde.states', compact('id', 'versions')) ?>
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
