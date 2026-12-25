<?php
declare(strict_types=1);

namespace Projects\Model\Table;

use App\Model\Entity\User;
use Cake\Database\Driver\Sqlite;
use Cake\I18n\DateTime;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;
use Projects\Filter\ProjectsWorkhoursFilter;
use Projects\Policy\ProjectsWorkhoursTablePolicy;

/**
 * ProjectsWorkhours Model
 *
 * @property \Projects\Model\Table\ProjectsTable&\Cake\ORM\Association\BelongsTo $Projects
 * @property \App\Model\Table\UsersTable&\Cake\ORM\Association\BelongsTo $Users
 * @method \Projects\Model\Entity\ProjectsWorkhour get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Projects\Model\Entity\ProjectsWorkhour newEntity($data = null, array $options = [])
 * @method \Projects\Model\Entity\ProjectsWorkhour newEmptyEntity(array $options = [])
 * @method \Projects\Model\Entity\ProjectsWorkhour[] newEntities(array $data, array $options = [])
 * @method \Projects\Model\Entity\ProjectsWorkhour|false save(\Cake\Datasource\EntityInterface $entity, $options = [])
 * @method \Projects\Model\Entity\ProjectsWorkhour patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 * @method \Projects\Model\Entity\ProjectsWorkhour[] patchEntities(iterable $entities, array $data, array $options = [])
 * @method \Projects\Model\Entity\ProjectsWorkhour findOrCreate($search, array<array-key, mixed>|callable|null $callback = null, $options = [])
 * @mixin \Cake\ORM\Behavior\TimestampBehavior
 */
class ProjectsWorkhoursTable extends Table
{
    /**
     * Initialize method
     *
     * @param array<string, mixed> $config List of options for this table.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('projects_workhours');
        $this->setDisplayField('id');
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
            ->uuid('id')
            ->allowEmptyString('id', 'create');

        $validator
            ->dateTime('started')
            ->notEmptyDateTime('started');

        $validator
            ->allowEmptyString('descript');

        $validator
            ->integer('duration')
            ->greaterThanOrEqual('duration', 0);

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
        $rules->add($rules->existsIn(['project_id'], 'Projects'));
        $rules->add($rules->existsIn(['user_id'], 'Users'));
        $rules->add(function ($hour): bool {
            return $hour->project_id && $hour->user_id && $this->Users->exists([
                'id' => $hour->user_id,
                'company_id IN' => $this->Projects->find()->select(['owner_id'])->where(['id' => $hour->project_id]),
            ]);
        }, 'sameCompany', ['errorField' => 'user_id']);

        return $rules;
    }

    /**
     * Process one timer event. Serialize changes for this user, including the first start.
     */
    public function recordTimer(string $userId, string $projectId, string $mode, DateTime $time): string
    {
        return $this->getConnection()->transactional(function () use ($userId, $projectId, $mode, $time): string {
            $user = $this->Users->find()->select(['id'])->where(['id' => $userId]);
            if (!$this->getConnection()->getDriver() instanceof Sqlite) {
                $user->epilog('FOR UPDATE');
            }
            $user->firstOrFail();
            $pair = ['user_id' => $userId, 'project_id' => $projectId];
            /** @var \Projects\Model\Entity\ProjectsWorkhour|null $open */
            $open = $this->find()->where($pair + ['is_running' => true])->first();

            if ($mode === 'start') {
                if ($open || $this->exists($pair + ['started' => $time, 'is_running IS NOT' => null])) {
                    return 'duplicate_start';
                }
                $hour = $this->newEmptyEntity();
                $hour->user_id = $userId;
                $hour->project_id = $projectId;
                $hour->started = $time;
                $hour->duration = 0;
                $hour->is_running = true;
            } elseif ($mode === 'stop') {
                if (!$open || $open->dat_confirmed) {
                    return 'no_open_interval';
                }
                if ($time <= $open->started) {
                    return 'invalid_order';
                }
                $hour = $open;
                $hour->duration = $time->getTimestamp() - $hour->started->getTimestamp();
                $hour->is_running = false;
            } else {
                return 'invalid_mode';
            }

            return $this->save($hour) ? 'saved' : 'save_failed';
        });
    }

    /**
     * Returns total duration for specified project id.
     *
     * @param string $projectId Project id
     * @return int Duration in seconds
     */
    public function getTotalDuration(string $projectId): int
    {
        $query = $this->find();
        /** @var array<string, mixed>|null $data */
        $data = $query->select(['totalDuration' => $query->func()->sum('duration')])
            ->where(['project_id' => $projectId])
            ->disableHydration()
            ->first();

        return (int)($data['totalDuration'] ?? 0);
    }

    /**
     * filter method
     *
     * @param array<string, mixed> $filter Filter data.
     * @return array<string, mixed>
     */
    public function filter(array &$filter): array
    {
        $ret = ['conditions' => [], 'contain' => []];

        if (!empty($filter['id'])) {
            $ret['conditions'] = ['ProjectsWorkhours.id' => $filter['id']];
        }

        if (!empty($filter['project'])) {
            $ret['conditions'][]['ProjectsWorkhours.project_id IN'] = (array)$filter['project'];
        }

        if (!empty($filter['user'])) {
            $ret['conditions'][]['ProjectsWorkhours.user_id IN'] = (array)$filter['user'];
        }

        $ret['contain'] = [];

        if (isset($filter['sort'])) {
            $ret['order'] = [];
        } else {
            $ret['order'] = $filter['order'] ?? [];
        }

        if (isset($filter['limit'])) {
            $ret['limit'] = $filter['limit'];
        } else {
            $ret['limit'] = null;
        }

        return $ret;
    }

    /**
     * Find workhours count
     *
     * @param \Cake\ORM\Query\SelectQuery $query Query object.
     * @param \App\Model\Entity\User $currentUser Current user.
     * @param \Projects\Filter\ProjectsWorkhoursFilter $filter Filter object.
     * @return \Cake\ORM\Query\SelectQuery
     */
    public function findWorkhoursCount(
        SelectQuery $query,
        User $currentUser,
        ProjectsWorkhoursFilter $filter,
    ): SelectQuery {
        $filter->delete('status');
        $query = (new ProjectsWorkhoursTablePolicy())->scopeIndex($currentUser, $query);

        return $query
            ->select([
                'open' => $query->func()->count(
                    $query->expr()->case()
                        ->when(['dat_confirmed IS' => null])
                        ->then(1),
                ),
                'closed' => $query->func()->count(
                    $query->expr()->case()
                        ->when(['dat_confirmed IS NOT' => null])
                        ->then(1),
                ),
            ])
            ->where($filter->getParams($currentUser)['conditions']);
    }
}
