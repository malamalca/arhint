<?php
declare(strict_types=1);

namespace Projects\Policy;

use App\AppPluginsEnum;
use App\Model\Entity\User;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\TableRegistry;
use Projects\Model\Table\ProjectsWorkhoursTable;

/**
 * ProjectsWorkhoursTable Policy Resolver
 */
class ProjectsWorkhoursTablePolicy
{
    /**
     * Index scope
     *
     * @param \App\Model\Entity\User $user User
     * @param \Cake\ORM\Query\SelectQuery $query Query object
     * @return \Cake\ORM\Query\SelectQuery
     */
    public function scopeIndex(User $user, SelectQuery $query): SelectQuery
    {
        $projects = TableRegistry::getTableLocator()->get('Projects.Projects')->find()->select(['Projects.id']);
        $projects = (new ProjectsTablePolicy())->scopeIndex($user, $projects);
        if (!$user->hasRole('admin')) {
            $query->where(['ProjectsWorkhours.user_id' => $user->id]);
        }

        return $query->where(['ProjectsWorkhours.project_id IN' => $projects]);
    }

    /**
     * A blank form is scoped by its project picker. The chosen project is checked on submit.
     */
    public function canAdd(User $user, ProjectsWorkhoursTable $table): bool
    {
        return $user->hasAccess(AppPluginsEnum::Projects);
    }
}
