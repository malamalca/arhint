<?php
declare(strict_types=1);

use Cde\Lib\DocumentMetadata;

/** @var \App\View\AppView $this */
$groups = array_fill_keys($activeDisciplines, []);
foreach ($rows as $revision) {
    $code = DocumentMetadata::discipline($revision->document->path, $stages[$stage]);
    $groups[$code][] = $revision;
}
?>
<section class="site-home" data-online>
    <div data-result>
        <h2><?= h(__d('cde', 'Authorized for construction')) ?> <small><?= count($rows) ?></small></h2>
        <?= $this->Html->link(__d('cde', 'Annotations') . ' (' . $openCount . ')', $url(['tab' => 'annotations'])) ?>
        <details class="site-search"<?= array_diff($filters, ['']) ? ' open' : '' ?>>
            <summary>
                <svg aria-hidden="true"><use href="#lens"/></svg>
                <?= h(__d('cde', 'Search')) ?>
                <svg aria-hidden="true"><use href="#arrow"/></svg>
            </summary>
            <?= $this->element('Cde.filters', compact('id', 'url', 'activeDisciplines')) ?>
        </details>
        <?php foreach (array_filter($groups) as $code => $revisions) : ?>
            <section class="site-discipline">
                <h3><?= h($code !== '' ? $code : __d('cde', 'No discipline')) ?></h3>
                <?php foreach ($revisions as $revision) : ?>
                    <?php
                    $meta = DocumentMetadata::submitted($revision);
                    $file = basename($revision->storage_path);
                    $label = DocumentMetadata::label($meta);
                    $info = [
                        $meta['location'],
                        strtoupper(pathinfo($file, PATHINFO_EXTENSION)),
                        $revision->published_at->i18nFormat('dd.MM.yyyy'),
                    ];
                    ?>
                    <article>
                        <a class="drawing" href="<?= $this->Url->build(['action' => 'review', $id, $revision->id]) ?>"
                            title="<?= h($file) ?>">
                            <strong><?= h($label) ?></strong>
                            <b><?= sprintf('R%02d', $revision->number) ?></b>
                            <small><?= h(implode(' · ', array_filter($info, 'strlen'))) ?></small>
                        </a>
                        <div class="site-actions">
                            <?= $this->Html->link(__d('cde', 'Download'), [
                                'action' => 'snapshot', $id, $revision->id,
                            ], ['aria-label' => __d('cde', 'Download') . ' · ' . $label]) ?>
                            <?= $this->Html->link(__d('cde', 'Check revision'), [
                                'action' => 'check', $id, $revision->id,
                            ], ['aria-label' => __d('cde', 'Check revision') . ' · ' . $label]) ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </section>
        <?php endforeach; ?>
        <?php if (!$rows) : ?>
            <p class="empty"><?= h(__d('cde', 'No revisions to display.')) ?></p>
        <?php endif; ?>
    </div>
    <?= $this->element('Cde.online') ?>
</section>
