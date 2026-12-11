<?php
declare(strict_types=1);

namespace Expenses\Policy;

use App\Model\Entity\User;
use Expenses\Model\Entity\FixedAsset;

/**
 * FixedAsset Policy: users of the company may view, admins may change.
 */
class FixedAssetPolicy
{
    /**
     * @param \App\Model\Entity\User $user User
     * @param \Expenses\Model\Entity\FixedAsset $entity Entity
     * @return bool
     */
    public function canView(User $user, FixedAsset $entity): bool
    {
        return $entity->owner_id == $user->company_id;
    }

    /**
     * @param \App\Model\Entity\User $user User
     * @param \Expenses\Model\Entity\FixedAsset $entity Entity
     * @return bool
     */
    public function canEdit(User $user, FixedAsset $entity): bool
    {
        return ($entity->isNew() || $entity->owner_id == $user->company_id) && $user->hasRole('admin');
    }

    /**
     * @param \App\Model\Entity\User $user User
     * @param \Expenses\Model\Entity\FixedAsset $entity Entity
     * @return bool
     */
    public function canDelete(User $user, FixedAsset $entity): bool
    {
        return $entity->owner_id == $user->company_id && $user->hasRole('admin');
    }
}
