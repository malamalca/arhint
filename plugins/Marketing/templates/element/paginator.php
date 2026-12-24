<?php
/**
 * @var \App\View\AppView $this
 * @var \Cake\Datasource\Paging\PaginatedInterface $results
 * @var string|null $anchor
 */
$this->Paginator->setPaginated($results);
echo '<ul class="paginator">' . $this->Paginator->numbers([
    'first' => 1, 'last' => 1, 'modulus' => 3,
    'url' => isset($anchor) ? ['#' => $anchor] : [],
]) . '</ul>';
