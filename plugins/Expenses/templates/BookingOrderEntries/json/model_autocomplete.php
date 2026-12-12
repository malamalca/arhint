<?php
/**
 * @var iterable<\Cake\Datasource\EntityInterface> $items
 * @var string $model
 */
use Expenses\Model\Table\BookingOrderEntriesTable;

$ret = [];
foreach ($items as $item) {
    $value = BookingOrderEntriesTable::documentTitle($model, $item);
    $ret[] = [
        'id' => $item->id,
        'text' => h($value),
        'value' => $value,
    ];
}

echo json_encode($ret);
