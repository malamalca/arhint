<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Model\Entity\Task;
use ArrayObject;
use Cake\Event\Event;
use Cake\I18n\DateTime;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * Tasks Model
 *
 * @property \App\Model\Table\TasksFoldersTable|\Cake\ORM\Association\BelongsTo $TasksFolders
 * @method \App\Model\Entity\Task get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \App\Model\Entity\Task newEntity($data = null, array $options = [])
 * @method \App\Model\Entity\Task newEmptyEntity(array $options = [])
 * @method \App\Model\Entity\Task patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class TasksTable extends Table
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

        $this->setTable('tasks');
        $this->setDisplayField('title');
        $this->setPrimaryKey('id');

        $this->addBehavior('Timestamp');

        $this->belongsTo('TasksFolders', [
            'foreignKey' => 'folder_id',
            'className' => 'TasksFolders',
            'joinType' => 'INNER',
        ]);

        $this->belongsTo('Taskers', [
            'foreignKey' => 'tasker_id',
            'className' => 'Users',
            'joinType' => 'LEFT',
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
            ->add('id', 'valid', ['rule' => 'uuid'])
            ->allowEmptyString('id', 'create');

        $validator
            ->allowEmptyString('model');

        $validator
            ->allowEmptyString('message_guid');

        $validator
            ->notEmptyString('title');

        $validator
            ->allowEmptyString('descript');

        $validator
            ->add('started', 'valid', ['rule' => 'date'])
            ->allowEmptyString('started');

        $validator
            ->add('deadline', 'valid', ['rule' => 'date'])
            ->allowEmptyString('deadline');

        $validator
            ->add('completed', 'valid', ['rule' => 'datetime'])
            ->allowEmptyString('completed');

        $validator
            ->add('tasker_id', 'valid', ['rule' => 'uuid'])
            ->allowEmptyString('tasker_id');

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
        $rules->add(
            $rules->existsIn('tasker_id', 'Taskers', ['allowNullableNulls' => true]),
            'taskerExists',
            ['errorField' => 'tasker_id', 'message' => 'User not found.'],
        );

        return $rules;
    }

    /**
     * afterSave method
     *
     * @param \Cake\Event\Event $event Event object.
     * @param \App\Model\Entity\Task $task Entity object.
     * @param \ArrayObject $options Array object.
     * @return void
     */
    public function afterSave(Event $event, Task $task, ArrayObject $options): void
    {
        $folder = $this->TasksFolders->get($task->folder_id);
        $folder->setDirty('title');
        $this->TasksFolders->save($folder);
    }

    /**
     * Checks if entity belongs to user.
     *
     * @param string $entityId Entity Id.
     * @param string $ownerId User Id.
     * @return bool
     */
    public function isOwnedBy(string $entityId, string $ownerId): bool
    {
        return $this->exists(['id' => $entityId, 'owner_id' => $ownerId]);
    }

    /**
     * Shared tasks, tasks assigned to this user and tasks delegated by this user.
     * The caller must also scope the query to the user's company.
     *
     * @param string $userId User id.
     * @return array<string, mixed>
     */
    public function userConditions(string $userId): array
    {
        return ['OR' => [
            'Tasks.tasker_id IS' => null,
            'Tasks.tasker_id' => $userId,
            'Tasks.user_id' => $userId,
        ]];
    }

    /**
     * Filters tasks by query string
     *
     * @param array<string, mixed> $filter Filter array.
     * @return array<string, mixed>
     */
    public function filter(array &$filter): array
    {
        $ret = [];

        if (!empty($filter['folder'])) {
            $ret['conditions']['Tasks.folder_id'] = $filter['folder'];
        }

        if (!empty($filter['user'])) {
            $ret['conditions'][] = $this->userConditions($filter['user']);
        }

        if (!empty($filter['due'])) {
            switch ($filter['due']) {
                case 'today':
                    $ret['conditions']['Tasks.deadline >='] = new DateTime('today');
                    $ret['conditions']['Tasks.deadline <'] = (new DateTime('today'))->addDays(1);
                    break;
                case 'tomorrow':
                    $ret['conditions']['Tasks.deadline >='] = new DateTime('tomorrow');
                    $ret['conditions']['Tasks.deadline <'] = (new DateTime('tomorrow'))->addDays(1);
                    break;
                case 'week':
                    $ret['conditions']['Tasks.deadline >='] = (new DateTime('today'))->startOfWeek();
                    $ret['conditions']['Tasks.deadline <'] = (new DateTime('today'))->startOfWeek()->addWeeks(1);
                    break;
                case 'morethan2days':
                    $ret['conditions']['Tasks.deadline >='] = (new DateTime('tomorrow'))->addDays(1);
                    break;
                case 'empty':
                    $ret['conditions']['Tasks.deadline IS'] = null;
                    break;
                case 'overdue':
                    $ret['conditions']['Tasks.deadline <'] = new DateTime('today');
                    $ret['conditions']['Tasks.completed IS'] = null;
                    break;
                default:
                    $ret['conditions']['Tasks.deadline >='] = DateTime::createFromFormat('Y-m-d', $filter['due']);
                    break;
            }
        }

        if (!empty($filter['completed'])) {
            switch ($filter['completed']) {
                case 'only':
                    $ret['conditions']['Tasks.completed IS NOT'] = null;
                    break;
                case 'notyet':
                    $ret['conditions']['Tasks.completed IS'] = null;
                    break;
            }
        } else {
            $ret['conditions'][]['OR'] = [
                'Tasks.completed IS' => null,
                'Tasks.completed >=' => (new DateTime('today'))->subDays(8),
            ];
        }

        if (empty($filter['due']) && empty($filter['folder']) && empty($filter['completed'])) {
            $filter['all'] = true;
        }

        return $ret;
    }
}
