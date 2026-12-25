<?php
declare(strict_types=1);

use Projects\Lib\KnowledgeBase\KbDocument;
use Projects\Lib\KnowledgeBase\KbItem;
use Projects\Lib\KnowledgeBase\KbRenderer;

/**
 * State of the project: the overview, or the description of a project without one.
 *
 * @var \App\View\AppView $this
 * @var \Projects\Model\Entity\Project $project
 * @var \Projects\Lib\KnowledgeBase\KbDocument|null $kbDocument
 * @var bool $kbPending
 */
$renderer = new KbRenderer();
if (!$kbDocument) {
    echo '<div class="pd-text">' . $renderer->markdown((string)$project->descript) . '</div>';

    return;
}

$inline = fn(string $text): string => (string)preg_replace('#^<p>(.*)</p>$#s', '$1', trim($renderer->markdown($text)));
$heading = function (string $section): string {
    $title = KbDocument::SECTIONS[$section];
    $anchor = KbDocument::ANCHOR_PREFIX . str_replace(' ', '-', mb_strtolower($title));

    return '<h6 id="' . h($anchor) . '">' . h($title) . '</h6>';
};
$severities = [
    'high' => __d('projects', 'High'),
    'medium' => __d('projects', 'Medium'),
    'low' => __d('projects', 'Low'),
];
$resolve = fn(KbItem $item): string => $this->ProjectDashboard->post(
    __d('projects', 'Resolved'),
    ['controller' => 'ProjectsKnowledge', 'action' => 'resolve', $project->id],
    ['item_id' => $item->id],
    ['class' => 'pd-small'],
);
$text = fn(string $section): string => $kbDocument->text($section) === '' ? '' :
    $heading($section) . '<div class="pd-text">' . $renderer->markdown($kbDocument->text($section)) . '</div>';
$items = function (string $section) use ($kbDocument, $heading, $inline, $severities, $resolve): string {
    $rows = '';
    foreach ($kbDocument->items($section) as $item) {
        if ($item->isOpen()) {
            $mark = $section !== 'warnings' ? '' :
                '<span class="pd-mark ' . h($item->severity) . '">' . h($severities[$item->severity]) . '</span> ';
            $rows .= '<li><div class="grow">' . $mark . $inline($item->text) . '</div>' . $resolve($item) . '</li>';
        }
    }

    return $rows === '' ? '' : $heading($section) . '<ul class="pd-list">' . $rows . '</ul>';
};

$columns = array_filter([$text('next_steps') . $text('decisions'), $items('warnings') . $items('open_questions')]);
$version = array_filter([
    __d('projects', 'version {0}', $project->kb_version),
    $project->kb_synced?->i18nFormat('d. M. yyyy HH:mm'),
    $kbPending ? __d('projects', 'Review needed') : null,
]);
?>
<div class="pd-state">
    <div>
        <p class="pd-small muted"><?= h(implode(' · ', $version)) ?></p>
        <?php if ($kbDocument->text('status') !== '') : ?>
            <p class="pd-lead"><?= $inline($kbDocument->text('status')) ?></p>
        <?php endif; ?>
        <?php if ($kbDocument->text('summary') !== '') : ?>
            <div class="pd-text"><?= $renderer->markdown($kbDocument->text('summary')) ?></div>
        <?php endif; ?>
    </div>
    <?php if ($columns) : ?>
        <div class="pd-cols"><div><?= implode('</div><div>', $columns) ?></div></div>
    <?php endif; ?>
</div>
