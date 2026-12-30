<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
$statuses = ['open' => __d('cde', 'Open annotations'), 'resolved' => __d('cde', 'Resolved annotations')];
$phases = array_keys($stages);
?>
<section class="catalog discussion-list">
    <div class="tools">
        <h2><?= h(__d('cde', 'Annotations')) ?> <small><?= $total ?></small></h2>
        <?php if (array_filter($filters, 'strlen')) : ?>
            <?= $this->Html->link(__d('cde', 'Clear filters'), $url(['status' => ''])) ?>
        <?php endif; ?>
    </div>
    <form class="catalog-filter site-filter" method="get" action="<?= $this->Url->build(['action' => 'index', $id]) ?>">
        <input type="hidden" name="tab" value="annotations">
        <input type="hidden" name="stage" value="<?= h($stage) ?>">
        <input type="search" name="q" value="<?= h($filters['q']) ?>" aria-label="<?= h(__d('cde', 'Search')) ?>"
            placeholder="<?= h(__d('cde', 'File, annotation, reply or author')) ?>">
        <?= $this->Form->select('phase', array_combine($phases, $phases), [
            'empty' => __d('cde', 'All stages'), 'value' => $filters['phase'],
            'aria-label' => __d('cde', 'All stages'),
        ]) ?>
        <?= $this->Form->select('status', $statuses, [
            'empty' => __d('cde', 'All states'), 'value' => $filters['status'],
            'aria-label' => __d('cde', 'State'),
        ]) ?>
        <button type="submit"><?= h(__d('cde', 'Search')) ?></button>
    </form>
    <?php if (!$matches) : ?>
        <p class="empty"><?= h(__d('cde', 'No matching annotations.')) ?></p>
    <?php else : ?>
        <table class="document-register discussions">
            <thead><tr>
                <th><?= h(__d('cde', 'Document')) ?></th>
                <th><?= h(__d('cde', 'Annotation')) ?></th>
                <th><?= h(__d('cde', 'Author')) ?></th>
                <th><?= h(__d('cde', 'State')) ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($matches as $thread) : ?>
                <?php
                $revision = $revisions[$thread->revision_id];
                $filename = basename($revision->storage_path);
                $format = strtoupper(pathinfo($filename, PATHINFO_EXTENSION));
                $link = ['action' => 'review', $id, $revision->id, '?' => ['note' => $thread->id]];
                $location = $revision->document->stage . sprintf(' · R%02d', $revision->number);
                if ($thread->pin_number) {
                    $location .= ' · #' . $thread->pin_number;
                }
                ?>
                <tr>
                    <td>
                        <a class="file" href="<?= $this->Url->build($link) ?>">
                            <span class="file-format"><?= h($format ?: '—') ?></span>
                            <span>
                                <strong><?= h($files[$revision->id]) ?></strong>
                                <small><?= h($filename) ?></small>
                                <small><?= h($location) ?></small>
                            </span>
                        </a>
                    </td>
                    <td>
                        <?= $this->Html->link($thread->comment, $link, ['class' => 'thread-link']) ?>
                        <?= $this->element('Cde.replies', ['replies' => $thread->replies]) ?>
                    </td>
                    <td>
                        <?= h($names[$thread->actor_id] ?? $thread->actor_id) ?>
                        <small><?= h($thread->created->i18nFormat('dd.MM.yyyy HH:mm')) ?></small>
                    </td>
                    <td><?= $this->element('Cde.thread_state', ['resolved' => $thread->resolved]) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($total > 50) : ?>
            <nav aria-label="<?= h(__d('cde', 'Annotations')) ?>">
                <?php if ($page > 1) : ?>
                    <?= $this->Html->link(__d('cde', 'Previous page'), $url(['page' => $page - 1] + $filters)) ?>
                <?php endif; ?>
                <?= $page ?> / <?= ceil($total / 50) ?>
                <?php if ($page * 50 < $total) : ?>
                    <?= $this->Html->link(__d('cde', 'Next page'), $url(['page' => $page + 1] + $filters)) ?>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>
