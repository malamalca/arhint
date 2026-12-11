<?php
declare(strict_types=1);

namespace Expenses\Policy;

use App\Model\Entity\User;
use Cake\ORM\TableRegistry;
use Expenses\Model\Entity\BookingOrder;
use Expenses\Model\Entity\BookingOrderEntry;

/**
 * BookingOrderEntry Policy Resolver
 */
class BookingOrderEntryPolicy
{
    /**
     * Authorize view action – only entries of the user's company.
     *
     * @param \App\Model\Entity\User $user User
     * @param \Expenses\Model\Entity\BookingOrderEntry $entity Entity
     * @return bool
     */
    public function canView(User $user, BookingOrderEntry $entity): bool
    {
        $order = $this->order($entity);

        return $order !== null && $order->owner_id == $user->company_id;
    }

    /**
     * Authorize edit action – a new entry without an order yet (the empty form), or an entry
     * of a draft order of the user's company.
     *
     * @param \App\Model\Entity\User $user User
     * @param \Expenses\Model\Entity\BookingOrderEntry $entity Entity
     * @return bool
     */
    public function canEdit(User $user, BookingOrderEntry $entity): bool
    {
        $order = $this->order($entity);
        if ($order === null) {
            return $entity->isNew() && empty($entity->booking_order_id);
        }

        return $order->owner_id == $user->company_id && $order->status === BookingOrder::STATUS_DRAFT;
    }

    /**
     * Authorize delete action – only entries of a draft order of the user's company.
     *
     * @param \App\Model\Entity\User $user User
     * @param \Expenses\Model\Entity\BookingOrderEntry $entity Entity
     * @return bool
     */
    public function canDelete(User $user, BookingOrderEntry $entity): bool
    {
        $order = $this->order($entity);

        return $order !== null
            && $order->owner_id == $user->company_id
            && $order->status === BookingOrder::STATUS_DRAFT;
    }

    /**
     * The order of the entry by its current booking_order_id (it may have been changed by the form).
     *
     * @param \Expenses\Model\Entity\BookingOrderEntry $entity Entity
     * @return \Expenses\Model\Entity\BookingOrder|null
     */
    private function order(BookingOrderEntry $entity): ?BookingOrder
    {
        if (empty($entity->booking_order_id)) {
            return null;
        }
        $order = $entity->booking_order;
        if ($order instanceof BookingOrder && $order->id === $entity->booking_order_id) {
            return $order;
        }
        /** @var \Expenses\Model\Entity\BookingOrder|null $order */
        $order = TableRegistry::getTableLocator()->get('Expenses.BookingOrders')->find()
            ->where(['id' => $entity->booking_order_id])
            ->first();

        return $order;
    }
}
