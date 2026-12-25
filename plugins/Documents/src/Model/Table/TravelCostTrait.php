<?php
declare(strict_types=1);

namespace Documents\Model\Table;

use ArrayObject;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\I18n\DateTime;
use Cake\Routing\Router;
use Documents\Lib\TravelOrderHistory;
use Documents\Lib\TravelSettlement;
use Documents\Model\Entity\TravelOrder;
use Documents\Model\Entity\TravelOrdersExpense;

trait TravelCostTrait
{
    /**
     * Serialize changes with approval of the parent order.
     */
    private function lockCost(EntityInterface $row, ArrayObject $options): bool
    {
        $actor = $options['user'] ?? Router::getRequest()?->getAttribute('identity');
        $history = new TravelOrderHistory($this->getConnection());
        $parent = $history->lock($row->travel_order_id);
        $allowed = [TravelOrder::STATUS_APPROVED, TravelOrder::STATUS_WAITING_PROCESSING];
        if (
            !$actor || !$parent || $actor->company_id !== $parent['owner_id']
            || (!$row->isNew() && $row->isDirty('travel_order_id'))
            || !in_array($parent['status'], $allowed, true)
            || !$actor->can('edit', $row)
        ) {
            return false;
        }
        $options['lockedOrder'] = $parent;
        $options['actor'] = $actor->id;
        $history->record($row->travel_order_id, 'before-cost', $actor->id);

        return true;
    }

    /**
     * Protect issued records and preserve the previous values.
     */
    public function beforeDelete(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        if (!$this->lockCost($entity, $options)) {
            $event->stopPropagation();
            $event->setResult(false);
        }
    }

    /**
     * Validate costs and record the approver of any adjustment.
     */
    public function beforeSave(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        if (!$this->lockCost($entity, $options)) {
            $event->stopPropagation();
            $event->setResult(false);

            return;
        }
        if ($entity instanceof TravelOrdersExpense) {
            $entity->currency = strtoupper(trim((string)$entity->currency));
            if ($entity->currency === 'EUR') {
                $entity->exchange_rate = $entity->rate_date = $entity->rate_source = null;
            }
            if ($entity->category === 'daily') {
                $order = $options['lockedOrder'];
                $start = $entity->start_time?->getTimestamp();
                $offset = $start - strtotime((string)$order['departure']);
                $arrival = strtotime((string)$order['arrival']);
                if (!$start || !$order['departure'] || $offset < 0 || $offset % 86400 !== 0 || $arrival <= $start) {
                    $entity->setError('start_time', __d('documents', 'Check allowance period.'));
                    $event->stopPropagation();
                    $event->setResult(false);

                    return;
                }
                $entity->end_time = $entity->start_time->setTimestamp(min($arrival, $start + 86400));
                $entity->evidence = null;
            } elseif ($entity->category) {
                $entity->breakfast = false;
                $entity->destination = null;
            }
            $amount = TravelSettlement::amount($entity);
            if ($amount === null) {
                $entity->setError('currency', __d('documents', 'Enter the currency, exchange rate, date and source.'));

                $event->stopPropagation();
                $event->setResult(false);

                return;
            }
            $entity->total = round((float)$entity->quantity * (float)$entity->price, 2);
            $user = $options['user'] ?? Router::getRequest()?->getAttribute('identity');
            if (!$user->hasRole('admin')) {
                $entity->approved_total = null;
            }
            if (
                $entity->approved_total !== null
                && ($entity->approved_total < 0 || $entity->approved_total > $amount)
            ) {
                $entity->setError('approved_total', __d('documents', 'Check the approved amount in EUR.'));

                $event->stopPropagation();
                $event->setResult(false);

                return;
            }
            $entity->approved_by_id = $entity->approved_total !== null ? $user->id : null;
            $entity->approved_at = $entity->approved_total !== null ? new DateTime() : null;
        } else {
            $entity->total = round((float)$entity->distance_km * (float)$entity->price_per_km, 2);
        }
    }

    /**
     * Record the revised settlement after saving.
     */
    public function afterSave(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        $this->refreshOrder($entity->travel_order_id, 'save-cost', $options['actor']);
    }

    /**
     * Update the settlement after removing a cost.
     */
    public function afterDelete(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        $this->refreshOrder($entity->travel_order_id, 'remove-cost', $options['actor']);
    }

    /**
     * Recalculate the parent totals in EUR.
     */
    private function refreshOrder(string $id, string $event, string $actor): void
    {
        $orders = $this->TravelOrders->getTarget();
        $order = $orders->get($id, contain: ['TravelOrdersExpenses', 'TravelOrdersMileages']);
        $review = TravelSettlement::review($order);
        $order->total = $review['total'];
        $order->taxable_total = $review['errors'] ? null : $review['taxable'];
        $order->setDirty('total', true);
        $orders->saveOrFail($order, ['associated' => [], 'actor' => $actor, 'recalculate' => $event]);
    }
}
