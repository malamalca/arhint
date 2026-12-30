<?php
declare(strict_types=1);

use Cake\I18n\I18n;
use Cde\Lib\StageLayout;
use Projects\Lib\CdeRole;

/** @var \App\View\AppView $this */
$home = ['action' => 'index'];
if (isset($project)) {
    $home[] = $project->id;
    $home['?'] = ['stage' => $stage];
}
?>
<!doctype html>
<html data-theme="light" lang="<?= h(substr(I18n::getLocale(), 0, 2)) ?>">
<head>
    <?= $this->Html->charset() ?>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h($project->title ?? __d('projects', 'Projects')) ?></title>
    <?= $this->Html->css('Cde.portal', ['timestamp' => 'force']) ?>
    <?= $this->Html->script('Cde.portal', ['defer' => true, 'timestamp' => 'force']) ?>
</head>
<body>
<svg xmlns="http://www.w3.org/2000/svg" class="icons" aria-hidden="true">
    <symbol id="building" viewBox="0 0 24 24"><path d="M2 21h20M5 21V4h9v17m0-12h5v12M8 8h2m-2 4h2m-2 4h2"/></symbol>
    <symbol id="hard-hat" viewBox="0 0 24 24">
        <path d="M10 11V5a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v6M4 16v-2a8 8 0 0 1 6-7.75M20 16v-2a8 8 0 0 0-6-7.75"/>
        <rect x="2" y="16" width="20" height="4" rx="1.5"/>
    </symbol>
    <symbol id="user" viewBox="0 0 24 24">
        <circle cx="12" cy="12" r="9"/>
        <circle cx="12" cy="10" r="3"/>
        <path d="M6 19q6-8 12 0"/>
    </symbol>
    <symbol id="bell" viewBox="0 0 24 24">
        <path d="M6 9a6 6 0 0 1 12 0c0 5 2 6 2 8H4c0-2 2-3 2-8ZM10 20a2.5 2.5 0 0 0 4 0"/>
    </symbol>
    <symbol id="lens" viewBox="0 0 24 24"><circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/></symbol>
    <symbol id="preview" viewBox="0 0 24 24">
        <path d="M2 12Q12 -3 22 12Q12 27 2 12Z"/><circle cx="12" cy="12" r="3"/>
    </symbol>
    <symbol id="review" viewBox="0 0 24 24">
        <rect x="8" y="2" width="8" height="4" rx="1"/>
        <path d="M8 4H5v18h14V4h-3M8 14l3 3 5-6"/>
    </symbol>
    <symbol id="filter" viewBox="0 0 24 24"><path d="M3 4h18l-7 9v8l-4-3v-5Z"/></symbol>
    <symbol id="file" viewBox="0 0 24 24">
        <rect x="4" y="3" width="16" height="18" rx="3"/>
        <path d="M9 9h6m-6 4h3"/>
    </symbol>
    <symbol id="folder" viewBox="0 0 24 24"><path d="M3 5h7l3 3h8v12H3Z"/></symbol>
    <symbol id="folder-export" viewBox="0 0 24 24">
        <path d="M21 10V8h-9L9 5H2v15h13M10 15h12m-4-4 4 4-4 4"/>
    </symbol>
    <symbol id="cube" viewBox="0 0 24 24">
        <path d="m12 2 9 5v10l-9 5-9-5V7zM3 7l9 5 9-5m-9 5v10"/>
    </symbol>
    <symbol id="arrow" viewBox="0 0 24 24"><path d="m5 9 7 7 7-7"/></symbol>
    <symbol id="gear" viewBox="0 0 24 24">
        <path d="M10.4 2h3.2l.6 2.3 1.7.7 2.1-1.2 2.2 2.2L19 8.1l.7 1.7 2.3.6v3.2l-2.3.6-.7
            1.7 1.2 2.1-2.2 2.2-2.1-1.2-1.7.7-.6 2.3h-3.2l-.6-2.3-1.7-.7L6 20.2 3.8 18 5
            15.9l-.7-1.7-2.3-.6v-3.2l2.3-.6.7-1.7L3.8 6 6 3.8 8.1 5l1.7-.7Z"/>
        <circle cx="12" cy="12" r="3.3"/>
    </symbol>
</svg>
<main>
    <header class="switches">
        <?php if (isset($project)) : ?>
            <a class="project-home" title="<?= h($project->title) ?>" href="<?= $this->Url->build($home) ?>">
                <svg aria-hidden="true"><use href="#building"/></svg>
                <strong><?= h($project->title) ?></strong>
            </a>
            <?= $this->element('Cde.switches') ?>
        <?php endif; ?>
        <details class="menu account">
            <summary aria-label="<?= h(__d('cde', 'Account')) ?>"><svg><use href="#user"/></svg></summary>
            <div>
                <strong><?= h($this->getCurrentUser()->name) ?></strong>
                <?php if (isset($project)) : ?>
                    <span>
                        <?= h(implode(' · ', array_filter([CdeRole::labels()[$role->value], $memberDiscipline]))) ?>
                    </span>
                    <?php if ($stage && !$role->managesFiles()) : ?>
                        <?= $this->Html->link(__d('cde', 'Project information'), [
                            'action' => 'index', $project->id, '?' => ['stage' => $stage, 'tab' => 'overview'],
                        ]) ?>
                    <?php endif; ?>
                    <?= $this->Html->link(__d('cde', 'Back to project'), [
                        'plugin' => 'Projects', 'controller' => 'Projects', 'action' => 'view', $project->id,
                    ]) ?>
                <?php endif; ?>
                <?= $this->Html->link(__d('cde', 'Sign out'), [
                    'plugin' => null, 'controller' => 'Users', 'action' => 'logout',
                ]) ?>
            </div>
        </details>
    </header>
    <?php if (isset($project) && !$project->active) : ?>
        <p class="message"><?= h(__d('cde', 'Inactive project. Read-only access.')) ?></p>
    <?php elseif (isset($project) && $readOnly && $stage) : ?>
        <p class="message"><?= h(StageLayout::statuses()[$stages[$stage]['status']]) ?>
            · <?= h(__d('cde', 'This stage is read-only.')) ?></p>
    <?php endif; ?>
    <?= $this->Flash->render() ?>
    <?= $this->fetch('content') ?>
</main>
</body>
</html>
