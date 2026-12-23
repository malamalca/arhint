<?php
/**
 * Keep free entry for new names and let the user toggle existing tags without typing.
 *
 * @var \App\View\AppView $this
 * @var array<string, int> $tagCounts
 */
if (!$tagCounts) {
    return;
}
?>
<details id="marketing-tag-choices">
    <summary><?= __d('marketing', 'Tags') ?> (<?= count($tagCounts) ?>)</summary>
    <?php foreach ($tagCounts as $name => $count) : ?>
        <button type="button" class="btn-small tonal" data-tag="<?= h((string)$name) ?>" aria-pressed="false">
            <?= h((string)$name) ?> (<?= (int)$count ?>)
        </button>
    <?php endforeach; ?>
</details>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        const input = document.getElementById('marketing-tag-names');
        const choices = document.querySelectorAll('#marketing-tag-choices [data-tag]');
        const names = () => input.value.split(/[,;]+/).map(s => s.trim().replace(/\s+/g, ' ')).filter(Boolean);
        function refresh() {
            const selected = new Set(names().map(s => s.toLowerCase()));
            choices.forEach(button => {
                const active = selected.has(button.dataset.tag);
                button.setAttribute('aria-pressed', String(active));
                button.classList.toggle('filled', active);
                button.classList.toggle('tonal', !active);
            });
        }
        choices.forEach(button => button.addEventListener('click', function () {
            const tag = button.dataset.tag;
            const current = names();
            const remaining = current.filter(s => s.toLowerCase() !== tag);
            if (remaining.length === current.length) {
                remaining.push(tag);
            }
            input.value = remaining.join(', ');
            input.dispatchEvent(new Event('input', {bubbles: true}));
        }));
        input.addEventListener('input', refresh);
        refresh();
    });
</script>
