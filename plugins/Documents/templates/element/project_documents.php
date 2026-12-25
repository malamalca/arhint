<?php
declare(strict_types=1);

/**
 * Documents or invoices of a project, the newest first; invoices with totals by direction.
 *
 * @var \App\View\AppView $this
 * @var array<int, \Documents\Model\Entity\Document|\Documents\Model\Entity\Invoice> $documents
 * @var string $controller Documents or Invoices.
 */
$isInvoice = $controller === 'Invoices';
$rows = [];
$totals = [];
foreach ($documents as $document) {
    $date = $this->ProjectDashboard->day($document->dat_issue);
    $link = $this->Html->link('#' . $document->no . ' – ' . $document->title, [
        'plugin' => 'Documents', 'controller' => $controller, 'action' => 'view', $document->id,
    ]);
    if ($isInvoice) {
        $total = (float)$document->total;
        $direction = $document->direction === 'issued' ? 'issued' : 'received';
        $totals[$direction] = ($totals[$direction] ?? 0) + $total;
        $rows[] = '<li><div class="grow">' . $link . '<div class="pd-small muted">' . h($date) . '</div></div>' .
            '<span class="num">' . h($this->Number->currency($total)) . '</span></li>';
    } else {
        $rows[] = '<li><div class="grow">' . $link . '</div><span class="num pd-small muted">' . h($date) .
            '</span></li>';
    }
}
echo $this->ProjectDashboard->rows($rows, 5, $isInvoice ?
    __d('documents', 'All invoices ({0})', count($rows)) : __d('documents', 'All documents ({0})', count($rows)));

$labels = [
    'issued' => __d('documents', 'Issued invoices'),
    'received' => __d('documents', 'Received invoices'),
];
foreach ($labels as $direction => $label) {
    if (isset($totals[$direction])) {
        echo '<div class="pd-total"><span>' . h($label) . '</span><span>' .
            h($this->Number->currency($totals[$direction])) . '</span></div>';
    }
}
