<?php
declare(strict_types=1);

namespace Projects\Model\Table;

use App\Model\Entity\User;
use ArrayObject;
use Cake\Database\Driver\Sqlite;
use Cake\Database\Query\SelectQuery;
use Cake\Event\Event;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\ORM\Entity;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;
use DateTimeInterface;
use Projects\Filter\ProjectsTasksFilter;
use Projects\Lib\ProjectsFuncs;

/**
 * ProjectsTasks Model
 *
 * @property \Projects\Model\Table\ProjectsTable&\Cake\ORM\Association\BelongsTo $Projects
 * @property \App\Model\Table\UsersTable&\Cake\ORM\Association\BelongsTo $Users
 * @property \Projects\Model\Table\ProjectsMilestonesTable&\Cake\ORM\Association\BelongsTo $Milestones
 * @property \Projects\Model\Table\ProjectsTasksCommentsTable&\Cake\ORM\Association\HasMany $Comments
 * @method \Projects\Model\Entity\ProjectsTask newEmptyEntity()
 * @method \Projects\Model\Entity\ProjectsTask newEntity(array $data, array $options = [])
 * @method \Projects\Model\Entity\ProjectsTask get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Projects\Model\Entity\ProjectsTask patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 * @method \Projects\Model\Entity\ProjectsTask|false save(\Cake\Datasource\EntityInterface $entity, array $options = [])
 * @mixin \Cake\ORM\Behavior\TimestampBehavior
 */
class ProjectsTasksTable extends Table
{
    /**
     * Initialize method
     *
     * @param array<string, mixed> $config The configuration for the Table.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('projects_tasks');
        $this->setDisplayField('title');
        $this->setPrimaryKey('id');

        $this->addBehavior('Timestamp');

        $this->belongsTo('Projects', [
            'foreignKey' => 'project_id',
            'className' => 'Projects.Projects',
        ]);
        $this->belongsTo('Users', [
            'foreignKey' => 'user_id',
            'className' => 'App.Users',
        ]);
        $this->belongsTo('Milestones', [
            'foreignKey' => 'milestone_id',
            'className' => 'Projects.ProjectsMilestones',
        ]);
        $this->hasMany('Comments', [
            'foreignKey' => 'task_id',
            'className' => 'Projects.ProjectsTasksComments',
            'dependent' => true,
            'cascadeCallbacks' => true,
            'sort' => ['Comments.created' => 'ASC'],
        ]);

        $this->addBehavior('CounterCache', [
            'Milestones' => [
                'tasks_done' => [
                    'conditions' => ['ProjectsTasks.closed IS NOT' => null],
                ],
                'tasks_open' => [
                    'conditions' => ['ProjectsTasks.closed IS' => null],
                ],
            ],
        ]);
    }

    /**
     * Default validation rules.
     *
     * @param \Cake\Validation\Validator $validator Validator instance.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->uuid('project_id')
            ->notEmptyString('project_id');

        $validator
            ->inList('status', array_keys(ProjectsFuncs::getTaskStatuses()));

        $validator
            ->uuid('assigned_user_id')
            ->allowEmptyString('assigned_user_id');

        $validator
            ->uuid('user_id')
            ->allowEmptyString('user_id');

        $validator
            ->integer('no')
            ->notEmptyString('no');

        $validator
            ->scalar('title')
            ->notEmptyString('title');

        $validator
            ->scalar('descript')
            ->maxLength('descript', 16777215)
            ->allowEmptyString('descript');

        $validator
            ->uuid('milestone_id')
            ->notEmptyString('milestone_id');

        $validator
            ->date('closed')
            ->allowEmptyDate('closed');

        return $validator;
    }

    /**
     * Returns a rules checker object that will be used for validating
     * application integrity.
     *
     * @param \Cake\ORM\RulesChecker $rules The rules object to be modified.
     * @return \Cake\ORM\RulesChecker
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->existsIn(['project_id'], 'Projects'), ['errorField' => 'project_id']);
        $rules->add($rules->existsIn(['user_id'], 'Users'), ['errorField' => 'user_id']);
        $rules->add(function ($task): bool {
            return $task->project_id && $task->milestone_id && $this->Milestones->exists([
                'id' => $task->milestone_id,
                'project_id' => $task->project_id,
            ]);
        }, 'milestoneInProject', ['errorField' => 'milestone_id']);
        $rules->add(function ($task): bool {
            if (!$task->assigned_user_id || !$task->isDirty('assigned_user_id')) {
                return true;
            }

            return $this->Users->exists([
                'id' => $task->assigned_user_id,
                'company_id IN' => $this->Projects->find()->select(['owner_id'])->where(['id' => $task->project_id]),
            ]);
        }, 'assigneeInCompany', ['errorField' => 'assigned_user_id']);

        return $rules;
    }

    /**
     * afterSave method
     *
     * Store changed fields as JSON into ProjectsTasksComments.descript
     *
     * @param \Cake\Event\Event $event Event object.
     * @param \Cake\ORM\Entity $entity Entity object.
     * @param \ArrayObject $options Array object.
     * @return void
     */
    public function afterSave(Event $event, Entity $entity, ArrayObject $options): void
    {
        /** @var \Projects\Model\Entity\ProjectsTask $entity */
        if ($entity->isNew()) {
            return;
        }

        $dirty = $entity->getDirty();
        if (empty($dirty)) {
            return;
        }

        $normalize = function ($val) {
            if ($val instanceof DateTimeInterface) {
                return $val->format(DateTime::ATOM);
            }
            if (is_object($val)) {
                if (method_exists($val, '__toString')) {
                    return (string)$val;
                }

                return json_decode((string)json_encode($val), true);
            }

            return $val;
        };

        $changes = [];
        foreach ($dirty as $field) {
            if (in_array($field, ['modified', 'created'], true)) {
                continue;
            }
            $original = $entity->getOriginal($field);
            $current = $entity->get($field);

            $changes[$field] = [
                'old' => $normalize($original),
                'new' => $normalize($current),
            ];
        }

        if (!$changes) {
            return;
        }
        if (isset($changes['milestone_id'])) {
            foreach (['old', 'new'] as $side) {
                $id = $changes['milestone_id'][$side];
                if ($id) {
                    $milestone = $this->Milestones->find()->select(['title'])
                        ->where(['id' => $id, 'project_id' => $entity->project_id])->first();
                    $changes['milestone_id'][$side . '_title'] = $milestone?->title;
                }
            }
        }

        // Let the task transaction roll back if its history cannot be written.
        $this->Comments->saveOrFail($this->Comments->newEntity([
            'task_id' => $entity->id,
            'user_id' => $options['auditUserId'] ?? $entity->user_id,
            'kind' => ProjectsTasksCommentsTable::KIND_STATUS_CHANGE,
            'descript' => json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]));
    }

    /**
     * beforeSave method
     *
     * @param \Cake\Event\Event $event Event object.
     * @param \Cake\ORM\Entity $entity Entity object.
     * @param \ArrayObject $options Array object.
     * @return void
     */
    public function beforeSave(Event $event, Entity $entity, ArrayObject $options): void
    {
        /** @var \Projects\Model\Entity\ProjectsTask $entity */
        if ($entity->isNew()) {
            // Serialize numbers per project. Both reads must see the latest commit under REPEATABLE READ.
            $project = $this->Projects->find()->select(['id'])->where(['id' => $entity->project_id]);
            $last = $this->find()->select(['no'])->where(['project_id' => $entity->project_id])
                ->orderByDesc('no')->limit(1);
            if (!$this->getConnection()->getDriver() instanceof Sqlite) {
                $project->epilog('FOR UPDATE');
                $last->epilog('FOR UPDATE');
            }
            $project->firstOrFail();
            $entity->no = (int)($last->first()->no ?? 0) + 1;
        }

        // Invalid tasks are terminal and included in the closed counters.
        if ($entity->isDirty('status')) {
            $terminal = in_array($entity->status, [ProjectsFuncs::STATUS_CLOSED, ProjectsFuncs::STATUS_INVALID], true);
            $entity->closed = $terminal ? ($entity->closed ?? Date::today()) : null;
            $entity->reopened = $entity->status === ProjectsFuncs::STATUS_REOPENED ? DateTime::now() : null;
        } elseif ($entity->isDirty('reopened') && $entity->reopened !== null) {
            $entity->status = ProjectsFuncs::STATUS_REOPENED;
            $entity->closed = null;
        } elseif ($entity->isDirty('closed') || $entity->isDirty('reopened')) {
            $entity->status = $entity->closed ? ProjectsFuncs::STATUS_CLOSED : ProjectsFuncs::STATUS_OPEN;
            $entity->reopened = null;
        }
    }

    /**
     * Find tasks count
     *
     * @param \Cake\Database\Query\SelectQuery<mixed> $query Query object.
     * @param string $projectId Project id.
     * @param \App\Model\Entity\User $currentUser Current user.
     * @param \Projects\Filter\ProjectsTasksFilter $filter Filter object.
     * @return \Cake\Database\Query\SelectQuery<mixed>
     */
    public function findTasksCount(
        SelectQuery $query,
        string $projectId,
        User $currentUser,
        ProjectsTasksFilter $filter,
    ): SelectQuery {
        $filter->delete('status');

        return $query
            ->select([
                'open' => $query->func()->count(
                    $query->expr()->case()
                        ->when(['closed IS' => null])
                        ->then(1),
                ),
                'closed' => $query->func()->count(
                    $query->expr()->case()
                        ->when(['closed IS NOT' => null])
                        ->then(1),
                ),
            ])
            ->where(['project_id' => $projectId])
            ->where($filter->getParams($projectId, $currentUser)['conditions']);
    }
}
