<?php
use Documents\Lib\TravelSettlement;

$labels = [
    'approve' => __d('documents', 'Approve'),
    'process' => __d('documents', 'Sign & Complete'),
    'cancel' => __d('documents', 'Cancel order'),
];
$this->assign('title', $labels[$action]);
$bulk = $this->getRequest()->getParam('action') === 'bulk';
$valid = true;
echo $this->Form->create(null);
echo $this->Form->hidden('reviewed', ['value' => '1']);
if ($bulk) {
    echo $this->Form->hidden('action', ['value' => $action]);
}
foreach ($orders as $index => $order) :
    if ($bulk) {
        echo $this->Form->hidden('ids.' . $index, ['value' => $order->id]);
    }
    echo $this->Form->hidden('versions.' . $order->id, ['value' => $order->revision]);
    $summary = TravelSettlement::review($order);
    $errors = $action === 'process' ? $summary['errors'] : [];
    if ($action !== 'cancel' && ($issue = TravelSettlement::headerError($order))) {
        $errors[] = $issue;
    }
    $valid = $valid && !$errors;
    ?>
    <section>
        <h3><?= $this->Html->link($order->no . ' · ' . $order->title, ['action' => 'view', $order->id]) ?></h3>
        <p><?= h($order->employee->name ?? '') ?> · <?= h((string)$order->departure) ?> – <?= h((string)$order->arrival) ?></p>
        <p><?= nl2br(h($order->descript)) ?></p>
        <p><?= h(implode(', ', array_intersect_key(TravelSettlement::transports(), array_flip(explode(',', (string)$order->transport))))) ?>
            <?= h($order->vehicle_registration) ?></p>
        <?= $this->Html->link(__d('documents', 'Preview'), ['action' => 'export', $order->id, 'review.pdf'], ['target' => '_blank']) ?>
        <?php foreach ($errors as $error) : ?>
            <p class="red-text"><?= h($error) ?></p>
        <?php endforeach; ?>
        <?php if ($action === 'process') : ?>
            <table>
                <thead><tr>
                    <th><?= __d('documents', 'Description') ?></th>
                    <th><?= __d('documents', 'Receipt or archive reference') ?></th>
                    <th class="right-align">EUR</th>
                </tr></thead>
                <tbody>
                <?php foreach ($order->travel_orders_mileages as $row) : ?>
                    <tr><td><?= h($row->road_description) ?></td>
                        <td><?= h($row->distance_km) ?> km × <?= h($row->price_per_km) ?></td>
                        <td class="right-align"><?= h($row->total) ?></td></tr>
                <?php endforeach; ?>
                <?php foreach ($order->travel_orders_expenses as $row) : ?>
                    <tr><td><?= h($row->type . ' · ' . $row->description) ?><br>
                        <?= h($row->total . ' ' . $row->currency) ?>
                        <?= h($row->destination) ?> <?= $row->breakfast ? __d('documents', 'Breakfast included') : '' ?>
                        <?= h((string)$row->start_time) ?></td>
                        <td><?= h($row->evidence) ?><br>
                            <?= h(implode(' ', [$row->exchange_rate, (string)$row->rate_date, $row->rate_source])) ?></td>
                        <td class="right-align"><?= h($row->approved_total ?? TravelSettlement::amount($row)) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php foreach ($order->attachments as $file) : ?>
                <?= $this->Html->link($file->filename, [
                    'plugin' => false, 'controller' => 'Attachments', 'action' => 'download', $file->id,
                ], ['target' => '_blank']) ?>
            <?php endforeach; ?>
            <p><?= __d('documents', 'Total') ?> <?= $this->Number->currency($summary['total'], 'EUR') ?>
                · <?= __d('documents', 'Advance') ?> <?= $this->Number->currency((float)$order->advance, 'EUR') ?>
                · <?= __d('documents', 'Total Payout') ?> <?= $this->Number->currency($summary['total'] - (float)$order->advance, 'EUR') ?>
                · <strong><?= __d('documents', 'Excess and other costs for payroll review') ?>
                    <?= $this->Number->currency($summary['taxable'], 'EUR') ?></strong></p>
        <?php endif; ?>
    </section>
<?php endforeach;
if ($valid) {
    if ($action === 'process') {
        echo $this->Form->control('basis', [
            'label' => __d('documents', 'Applicable agreement or reimbursement rules'),
            'required' => true, 'maxlength' => 255,
        ]);
        echo '<p>' . __d('documents', 'Check actual travel, receipts, breakfast, field work, meals and payroll treatment for every order.') . '</p>';
    }
    if ($action === 'cancel') {
        echo $this->Form->control('reason', [
            'label' => __d('documents', 'Cancellation reason'), 'required' => true, 'type' => 'textarea',
        ]);
    } else {
        echo $this->Form->control('authorized', [
            'type' => 'checkbox', 'required' => true,
            'label' => __d('documents', 'I have reviewed each order and am authorized to approve it, including any order of my own.'),
        ]);
    }
    echo $this->Form->button($labels[$action], ['class' => 'btn filled']);
}
echo $this->Form->end();
