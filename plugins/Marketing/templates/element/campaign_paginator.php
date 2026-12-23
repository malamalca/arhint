<?php
/**
 * @var \App\View\AppView $this
 * @var string|null $anchor
 */
if ($this->Paginator->hasPage(2)) {
    echo '<ul class="paginator">' . $this->Paginator->numbers([
        'first' => 1, 'last' => 1, 'modulus' => 3,
        'url' => isset($anchor) ? ['#' => $anchor] : [],
    ]) . '</ul>';
}
