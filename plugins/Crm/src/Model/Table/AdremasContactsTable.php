<?php
declare(strict_types=1);

namespace Crm\Model\Table;

use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * AdremasContacts Model
 *
 * @property \Crm\Model\Table\AdremasTable $Adremas
 * @method \Crm\Model\Entity\AdremasContact newEmptyEntity()
 * @method \Crm\Model\Entity\AdremasContact newEntity(array $data, array $options = [])
 * @method \Crm\Model\Entity\AdremasContact get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Crm\Model\Entity\AdremasContact patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class AdremasContactsTable extends Table
{
    use AdremaFilesTrait;

    private const DATA_COLUMN = 'descript';
    private const FILE_MODELS = ['atch' => 'AdremasContact'];

    /**
     * Initialize method
     *
     * @param array<string, mixed> $config List of options for this table.
     * @return void
     */
    public function initialize(array $config): void
    {
        $this->setTable('adremas_contacts');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
        $this->belongsTo('Adremas', [
            'foreignKey' => 'adrema_id',
            'className' => 'Crm.Adremas',
        ]);
        $this->belongsTo('Contacts', [
            'foreignKey' => 'contact_id',
            'className' => 'Crm.Contacts',
        ]);
        $this->belongsTo('ContactsAddresses', [
            'foreignKey' => 'contacts_address_id',
            'className' => 'Crm.ContactsAddresses',
        ]);
        $this->belongsTo('ContactsEmails', [
            'foreignKey' => 'contacts_email_id',
            'className' => 'Crm.ContactsEmails',
        ]);
        $this->hasMany('Attachments', [
            'foreignKey' => 'foreign_id',
            'conditions' => ['model' => 'AdremasContact'],
            'dependent' => true,
            'cascadeCallbacks' => true,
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
            //->add('id', 'valid', ['rule' => 'uuid'])
            ->allowEmptyString('id', 'create')
            //->add('owner_id', 'valid', ['rule' => 'uuid'])
            ->allowEmptyString('owner_id')
            ->add('adrema_id', 'valid', ['rule' => 'uuid'])
            ->notEmptyString('adrema_id')
            ->notEmptyString('contact_id')
            //->add('contacts_address_id', 'valid', ['rule' => 'uuid'])
            ->allowEmptyString('contacts_address_id');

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
        $rules->add(function ($row) {
            $parent = $this->Adremas->find()->select(['owner_id'])->where(['id' => $row->adrema_id])->first();

            return $parent && $this->Contacts->isOwnedBy($row->contact_id, $parent->owner_id);
        }, ['errorField' => 'contact_id']);
        $details = ['contacts_address_id' => 'ContactsAddresses', 'contacts_email_id' => 'ContactsEmails'];
        foreach ($details as $field => $table) {
            $rules->add(fn($row) => !$row->get($field) || $this->{$table}->exists([
                'id' => $row->get($field),
                'contact_id' => $row->contact_id,
            ]), ['errorField' => $field]);
        }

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
        return $this->find()->innerJoinWith('Adremas')->where([
            'AdremasContacts.id' => $entityId,
            'Adremas.owner_id' => $ownerId,
        ])->count() > 0;
    }
}
