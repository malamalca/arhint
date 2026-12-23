<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Model\Entity\TasksFolder;
use Cake\Datasource\ResultSetInterface;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * TasksFolders Model
 *
 * @extends \Cake\ORM\Table<array{}, \App\Model\Entity\TasksFolder>
 * @property \Cake\ORM\Association\BelongsTo $Owners
 * @method \App\Model\Entity\TasksFolder get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \App\Model\Entity\TasksFolder newEntity($data = null, array $options = [])
 * @method \App\Model\Entity\TasksFolder newEmptyEntity(array $options = [])
 * @method \App\Model\Entity\TasksFolder patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class TasksFoldersTable extends Table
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

        $this->setTable('tasks_folders');
        $this->setDisplayField('title');
        $this->setPrimaryKey('id');

        $this->addBehavior('Timestamp');

        $this->hasMany('Tasks', [
            'foreignKey' => 'folder_id',
            'className' => 'Tasks',
            'dependent' => true,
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
            ->notEmptyString('title');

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
        return $rules;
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
     * Filters accounts by query string
     *
     * @param array<string, mixed> $filter Filter array.
     * @return array<string, mixed>
     */
    public function filter(array &$filter): array
    {
        $ret = [];

        return $ret;
    }

    /**
     * Returns list of accounts for specified owner
     *
     * @param string $ownerId Company Id.
     * @return \Cake\Datasource\ResultSetInterface
     */
    public function findForOwner(string $ownerId): ResultSetInterface
    {
        $conditions = ['TasksFolders.owner_id' => $ownerId];
        $ret = $this->find()->where($conditions)->orderBy(['TasksFolders.sort', 'TasksFolders.title'])->all();

        return $ret;
    }

    /**
     * Folders of the company (id => entity), the default folder first.
     *
     * The default folder is created when the company does not have one yet.
     *
     * @param string $ownerId Company Id.
     * @param bool $withDefault Include the default folder.
     * @return array<string, \App\Model\Entity\TasksFolder>
     */
    public function listForOwner(string $ownerId, bool $withDefault = true): array
    {
        $default = $this->defaultFor($ownerId);

        $ret = $withDefault ? [$default->id => $default] : [];
        $folders = $this->find()
            ->where(['TasksFolders.owner_id' => $ownerId, 'TasksFolders.id !=' => $default->id])
            ->orderBy(['TasksFolders.sort', 'TasksFolders.title'])
            ->all();
        foreach ($folders as $folder) {
            $ret[$folder->id] = $folder;
        }

        return $ret;
    }

    /**
     * The default folder of the company: a task without a folder goes here. The user cannot see it in
     * the folders manager, rename or delete it. It is the oldest folder not created by the user (the
     * same one ActiveSync reports to devices as their default task folder); created when missing.
     *
     * @param string $ownerId Company Id.
     * @return \App\Model\Entity\TasksFolder
     */
    public function defaultFor(string $ownerId): TasksFolder
    {
        /** @var \App\Model\Entity\TasksFolder|null $folder */
        $folder = $this->find()
            ->where(['TasksFolders.owner_id' => $ownerId, 'TasksFolders.user_created' => false])
            ->orderBy(['TasksFolders.created' => 'ASC', 'TasksFolders.id' => 'ASC'])
            ->first();

        if ($folder === null) {
            $folder = $this->newEmptyEntity();
            $folder->owner_id = $ownerId;
            $folder->title = __d('tasks', 'Default Folder');
            $folder->user_created = false;
            $folder->sort = 0;
            $this->saveOrFail($folder);
        }

        $folder->set('is_default', true);
        $folder->clean();

        return $folder;
    }

    /**
     * Checks if the folder is the default folder of its company.
     *
     * @param \App\Model\Entity\TasksFolder $folder Folder.
     * @return bool
     */
    public function isDefault(TasksFolder $folder): bool
    {
        if ($folder->isNew() || $folder->user_created) {
            return false;
        }

        return $this->defaultFor((string)$folder->owner_id)->id === $folder->id;
    }

    /**
     * Stores the order of the lists of a company.
     *
     * @param string $ownerId Company Id.
     * @param array<mixed> $ids Ids of the lists in the new order; lists of other companies are skipped.
     * @return void
     */
    public function reorder(string $ownerId, array $ids): void
    {
        $this->getConnection()->transactional(function () use ($ownerId, $ids): void {
            $defaultId = $this->defaultFor($ownerId)->id;
            $sort = 0;
            foreach (array_unique(array_filter($ids, 'is_string')) as $id) {
                if ($id === $defaultId) {
                    continue;
                }
                $this->updateAll(
                    ['sort' => ++$sort],
                    ['TasksFolders.id' => $id, 'TasksFolders.owner_id' => $ownerId],
                );
            }
        });
    }
}
