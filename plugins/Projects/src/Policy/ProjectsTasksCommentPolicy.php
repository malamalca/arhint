<?php
declare(strict_types=1);

namespace Projects\Policy;

use App\Model\Entity\User;
use Cake\ORM\TableRegistry;
use Projects\Model\Entity\ProjectsTasksComment;
use Projects\Model\Table\ProjectsTasksCommentsTable;

/**
 * ProjectsTasksComment Policy Resolver
 */
class ProjectsTasksCommentPolicy
{
    use ProjectAccessTrait;

    /**
     * Authorize edit action
     *
     * @param \App\Model\Entity\User $user User
     * @param \Projects\Model\Entity\ProjectsTasksComment $entity Entity
     * @return bool
     */
    public function canEdit(User $user, ProjectsTasksComment $entity): bool
    {
        if (!$entity->task_id || $entity->kind !== ProjectsTasksCommentsTable::KIND_TASK_COMMENT) {
            return false;
        }
        $task = TableRegistry::getTableLocator()->get('Projects.ProjectsTasks')->find()
            ->select(['project_id'])->where(['id' => $entity->task_id])->first();

        return $task && $this->canAccess($task->project_id, $user) &&
            ($entity->user_id === $user->id || $user->hasRole('admin'));
    }

    /**
     * Authorize delete action
     *
     * @param \App\Model\Entity\User $user User
     * @param \Projects\Model\Entity\ProjectsTasksComment $entity Entity
     * @return bool
     */
    public function canDelete(User $user, ProjectsTasksComment $entity): bool
    {
        return $this->canEdit($user, $entity);
    }
}
