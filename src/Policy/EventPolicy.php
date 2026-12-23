<?php
declare(strict_types=1);

namespace App\Policy;

use App\Model\Entity\Event;
use App\Model\Entity\User;

/**
 * Event Policy Resolver
 */
class EventPolicy
{
    /**
     * Authorize view action
     *
     * @param \App\Model\Entity\User $user User
     * @param \App\Model\Entity\Event $entity Entity
     * @return bool
     */
    public function canView(User $user, Event $entity): bool
    {
        return $entity->calendar_id === $user->id ||
            (!empty($user->company_id) && $entity->calendar_id === $user->company_id);
    }

    /**
     * Authorize edit action
     *
     * @param \App\Model\Entity\User $user User
     * @param \App\Model\Entity\Event $entity Entity
     * @return bool
     */
    public function canEdit(User $user, Event $entity): bool
    {
        return $entity->calendar_id == $user->id;
    }

    /**
     * Authorize delete action
     *
     * @param \App\Model\Entity\User $user User
     * @param \App\Model\Entity\Event $entity Entity
     * @return bool
     */
    public function canDelete(User $user, Event $entity): bool
    {
        return $entity->calendar_id == $user->id;
    }
}
