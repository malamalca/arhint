<?php
declare(strict_types=1);

use Cde\Lib\Audience;
use Cde\Lib\Issue;
use Cde\Lib\Journal;

/** @var \App\View\AppView $this */
$labels = Journal::labels();
?>
<section class="catalog">
    <h2><?= h($audit ? __d('cde', 'Audit trail') : __d('cde', 'Notifications')) ?></h2>
    <table>
        <thead><tr>
            <th><?= h(__d('cde', 'Document')) ?></th>
            <th><?= h(__d('cde', 'Action')) ?></th>
            <th><?= h(__d('cde', 'User')) ?></th>
            <th><?= h(__d('cde', 'Date')) ?></th>
        </tr></thead>
        <tbody>
        <?php foreach ($events as $event) : ?>
            <?php $revision = $event->revision; ?>
            <tr>
                <td>
                    <?php if ($revision && !$audit && Audience::withdrawal($event->action)) : ?>
                        <?= h($event->path . sprintf(' · R%02d', $revision->number)) ?>
                        <small><?= h(Issue::usage($revision)) ?></small>
                    <?php elseif ($revision) : ?>
                        <?= $this->Html->link($event->path . sprintf(' · R%02d', $revision->number), [
                            'action' => 'review', $id, $revision->id,
                        ]) ?>
                        <small><?= h(Issue::purpose($revision)) ?></small>
                    <?php elseif ($event->document_id) : ?>
                        <?= $this->Html->link($event->path, ['action' => 'document', $id, $event->document_id]) ?>
                    <?php else : ?>
                        <?= h($event->path) ?>
                    <?php endif; ?>
                </td>
                <td><?= h($labels[$event->action]) ?></td>
                <td>
                    <?= h($event->actor_id === Journal::SCANNER
                        ? 'SimpleCDE' : ($names[$event->actor_id] ?? $event->actor_id)) ?>
                </td>
                <td><?= h($event->created->i18nFormat('dd.MM.yyyy HH:mm:ss')) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if (!$events) : ?>
        <p class="empty"><?= h(__d('cde', 'No events to display.')) ?></p>
    <?php endif; ?>
    <?php if ($next) : ?>
        <?= $this->Html->link(__d('cde', 'Older events'), $url(['before' => $next])) ?>
    <?php endif; ?>
</section>
