<?php
declare(strict_types=1);

namespace Expenses\Policy;

use App\Model\Entity\User;
use Expenses\Model\Entity\BookingOrder;

/**
 * BookingOrder Policy Resolver
 */
class BookingOrderPolicy
{
    /**
     * Authorize view action – any user belonging to the same company.
     *
     * @param \App\Model\Entity\User $user User
     * @param \Expenses\Model\Entity\BookingOrder $entity Entity
     * @return bool
     */
    public function canView(User $user, BookingOrder $entity): bool
    {
        return $entity->owner_id == $user->company_id;
    }

    /**
     * Authorize edit action – opener or root, and order must not be locked.
     *
     * @param \App\Model\Entity\User $user User
     * @param \Expenses\Model\Entity\BookingOrder $entity Entity
     * @return bool
     */
    public function canEdit(User $user, BookingOrder $entity): bool
    {
        // Allow creating new orders – owner/opener will be set on save
        if ($entity->isNew()) {
            return true;
        }

        return self::changesDraft($user, $entity);
    }

    /**
     * Authorize delete action – root only, and order must be in draft status.
     *
     * @param \App\Model\Entity\User $user User
     * @param \Expenses\Model\Entity\BookingOrder $entity Entity
     * @return bool
     */
    public function canDelete(User $user, BookingOrder $entity): bool
    {
        return self::changesDraft($user, $entity);
    }

    /**
     * Authorize post action – moves status from draft to posted.
     *
     * @param \App\Model\Entity\User $user User
     * @param \Expenses\Model\Entity\BookingOrder $entity Entity
     * @return bool
     */
    public function canPost(User $user, BookingOrder $entity): bool
    {
        return self::changesDraft($user, $entity);
    }

    /**
     * Authorize unpost action – returns a posted (not locked) order to draft.
     *
     * @param \App\Model\Entity\User $user User
     * @param \Expenses\Model\Entity\BookingOrder $entity Entity
     * @return bool
     */
    public function canUnpost(User $user, BookingOrder $entity): bool
    {
        return $entity->owner_id == $user->company_id
            && $entity->status === BookingOrder::STATUS_POSTED
            && $user->hasRole('admin');
    }

    /**
     * Authorize lock action – moves status from posted to locked.
     *
     * @param \App\Model\Entity\User $user User
     * @param \Expenses\Model\Entity\BookingOrder $entity Entity
     * @return bool
     */
    public function canLock(User $user, BookingOrder $entity): bool
    {
        return $entity->owner_id == $user->company_id
            && $entity->status === 'posted'
            && $user->hasRole('admin');
    }

    /**
     * One rule for changing a draft and its entries (edit, add entries, post, delete): the draft
     * belongs to the user's company and the user opened it or is an administrator.
     *
     * @param \App\Model\Entity\User $user User.
     * @param \Expenses\Model\Entity\BookingOrder $order Booking order.
     * @return bool
     */
    public static function changesDraft(User $user, BookingOrder $order): bool
    {
        return $order->owner_id == $user->company_id
            && $order->status === BookingOrder::STATUS_DRAFT
            && ($order->opener_id == $user->id || $user->hasRole('admin'));
    }
}
