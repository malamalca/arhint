<?php
declare(strict_types=1);

namespace App\Policy;

use App\Model\Entity\TasksFolder;
use App\Model\Entity\User;
use Cake\ORM\TableRegistry;

/**
 * TasksFolder Policy Resolver
 */
class TasksFolderPolicy
{
    /**
     * Authorize view action
     *
     * @param \App\Model\Entity\User $user User
     * @param \App\Model\Entity\TasksFolder $entity Entity
     * @return bool
     */
    public function canView(User $user, TasksFolder $entity): bool
    {
        return $entity->owner_id == $user->company_id;
    }

    /**
     * Authorize edit action
     *
     * @param \App\Model\Entity\User $user User
     * @param \App\Model\Entity\TasksFolder $entity Entity
     * @return bool
     */
    public function canEdit(User $user, TasksFolder $entity): bool
    {
        return $entity->owner_id == $user->company_id && !$this->isDefault($entity);
    }

    /**
     * Authorize delete action
     *
     * @param \App\Model\Entity\User $user User
     * @param \App\Model\Entity\TasksFolder $entity Entity
     * @return bool
     */
    public function canDelete(User $user, TasksFolder $entity): bool
    {
        return $entity->owner_id == $user->company_id && !$this->isDefault($entity);
    }

    /**
     * The default folder of the company is managed by the application only.
     *
     * @param \App\Model\Entity\TasksFolder $entity Entity
     * @return bool
     */
    private function isDefault(TasksFolder $entity): bool
    {
        /** @var \App\Model\Table\TasksFoldersTable $TasksFolders */
        $TasksFolders = TableRegistry::getTableLocator()->get('TasksFolders');

        return $TasksFolders->isDefault($entity);
    }
}
