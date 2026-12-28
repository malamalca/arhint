<?php
declare(strict_types=1);

namespace Projects\Model\Table;

use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Cake\Validation\Validator;
use Projects\Lib\CdeRole;

/**
 * ProjectsUsers Model
 *
 * @property \Projects\Model\Table\ProjectsTable&\Cake\ORM\Association\BelongsTo $Projects
 * @property \Projects\Model\Table\UsersTable&\Cake\ORM\Association\BelongsTo $Users
 * @method \Projects\Model\Entity\ProjectsUser newEmptyEntity()
 * @method \Projects\Model\Entity\ProjectsUser newEntity(array $data, array $options = [])
 * @method \Projects\Model\Entity\ProjectsUser[] newEntities(array $data, array $options = [])
 * @method \Projects\Model\Entity\ProjectsUser get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Projects\Model\Entity\ProjectsUser findOrCreate($search, array<array-key, mixed>|callable|null $callback = null, $options = [])
 * @method \Projects\Model\Entity\ProjectsUser patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 * @method \Projects\Model\Entity\ProjectsUser[] patchEntities(iterable $entities, array $data, array $options = [])
 * @method \Projects\Model\Entity\ProjectsUser|false save(\Cake\Datasource\EntityInterface $entity, $options = [])
 * @method \Projects\Model\Entity\ProjectsUser saveOrFail(\Cake\Datasource\EntityInterface $entity, $options = [])
 */
class ProjectsUsersTable extends Table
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

        $this->setTable('projects_users');
        $this->getSchema()->setColumnType('cde_stages', 'json');
        $this->setDisplayField('id');
        $this->setPrimaryKey('id');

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
            ->allowEmptyString('id', null, 'create')
            ->notEmptyString('project_id')
            ->notEmptyString('user_id')
            ->allowEmptyString('cde_role')
            ->inList('cde_role', array_column(CdeRole::cases(), 'value'))
            ->allowEmptyString('cde_discipline')
            ->add('cde_discipline', 'validCode', ['rule' => CdeRole::validDiscipline(...)]);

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

        $rules->add($rules->isUnique(['project_id', 'user_id']), 'uniqueMember', ['errorField' => 'user_id']);
        $rules->add(
            static fn($member): bool => !$member->cde_role || (is_array($member->cde_stages) &&
                $member->cde_stages && array_all(
                    $member->cde_stages,
                    static fn($code): bool => is_string($code) && isset(CdeRole::stages()[$code]),
                )),
            'memberStages',
            ['errorField' => 'cde_stages', 'message' => __d('projects', 'Choose at least one CDE stage.')],
        );
        $rules->add(
            fn($member): bool => (!$member->cde_discipline && $member->cde_role !== CdeRole::Contributor->value) ||
                in_array($member->cde_discipline, $this->disciplinesFor((string)$member->project_id), true),
            'contributorDiscipline',
            ['errorField' => 'cde_discipline', 'message' => __d('projects', 'Choose a contributor discipline.')],
        );

        return $rules;
    }

    /**
     * Include custom discipline codes from this project only.
     *
     * @return list<string>
     */
    public function disciplinesFor(string $projectId): array
    {
        $space = TableRegistry::getTableLocator()->get('Cde.Spaces')->find()
            ->select(['stages'])->where(['project_id' => $projectId])->first();

        return CdeRole::disciplines($space->stages ?? []);
    }

    /**
     * Check if user has access on specified project
     *
     * @param string $projectId Project id.
     * @param string $userId User id.
     * @return bool
     */
    public function hasAccess(string $projectId, string $userId): bool
    {
        return $this->find()
            ->where(['project_id' => $projectId, 'user_id' => $userId])
            ->count() > 0;
    }
}
