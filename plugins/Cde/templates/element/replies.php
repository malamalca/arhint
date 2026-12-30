<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
if (!$replies) {
    return;
}
?>
<details class="thread-replies">
    <summary>
        <svg aria-hidden="true"><use href="#arrow"/></svg>
        <?= h(__d('cde', 'Replies')) ?>
        <span><?= count($replies) ?></span>
    </summary>
    <ol>
        <?php foreach (array_reverse($replies) as $reply) : ?>
            <li>
                <div>
                    <strong><?= h($names[$reply->actor_id] ?? $reply->actor_id) ?></strong>
                    <time datetime="<?= h($reply->created->format(DATE_ATOM)) ?>">
                        <?= h($reply->created->i18nFormat('dd.MM.yyyy HH:mm')) ?>
                    </time>
                </div>
                <p><?= h($reply->comment) ?></p>
            </li>
        <?php endforeach; ?>
    </ol>
</details>
