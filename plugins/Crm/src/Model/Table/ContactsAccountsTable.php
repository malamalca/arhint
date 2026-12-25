<?php
declare(strict_types=1);

namespace Crm\Model\Table;

use ArrayObject;
use Cake\Core\Configure;
use Cake\Event\Event;
use Cake\ORM\Entity;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * ContactsAccounts Model
 *
 * @property \Crm\Model\Table\ContactsTable $Contacts
 * @method \Crm\Model\Entity\ContactsAccount newEmptyEntity()
 * @method \Crm\Model\Entity\ContactsAccount newEntity(array $data, array $options = [])
 * @method \Crm\Model\Entity\ContactsAccount|false save(\Cake\Datasource\EntityInterface $entity, array $options = [])
 */
class ContactsAccountsTable extends Table
{
    use TouchContactTrait;

    /**
     * Initialize method
     *
     * @param array<string, mixed> $config List of options for this table.
     * @return void
     */
    public function initialize(array $config): void
    {
        $this->setTable('contacts_accounts');
        $this->setDisplayField('id');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
        $this->addBehavior('Crm.PrimaryDetail', ['priority' => 5]);

        $this->belongsTo('Crm.Contacts', [
            'foreignKey' => 'contact_id',
            'joinType' => 'INNER',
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
            ->allowEmptyString('id', 'create')
            ->add('contact_id', 'valid', ['rule' => 'uuid'])
            ->allowEmptyString('contact_id')
            ->add('primary', 'valid', ['rule' => 'boolean'])
            ->notEmptyString('primary')
            ->allowEmptyString('kind')
            ->add('kind', 'inList', ['rule' => [
                'inList',
                array_keys(Configure::read('Crm.accountTypes', [])),
            ]])
            ->notEmptyString('iban')
            ->allowEmptyString('bic');

        return $validator;
    }

    /**
     * Validation rules for contact form.
     *
     * @param \Cake\Validation\Validator $validator Validator instance.
     * @return \Cake\Validation\Validator
     */
    public function validationContact(Validator $validator): Validator
    {
        $validator = $this->validationDefault($validator)
            ->allowEmptyString('iban');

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
        $rules->add($rules->existsIn(['contact_id'], 'Contacts'));

        // check that only one entry for specified kind
        $rules->add(function ($entity, $options) {
            $conditions = [
                'contact_id' => $entity->contact_id,
                'kind' => $entity->kind,
            ];
            if ($entity->isNew() === false) {
                $conditions['NOT'] = ['id' => $entity->id];
            }

            return !$this->exists($conditions);
        }, ['errorField' => 'kind', 'message' => 'kindOccupied']);

        return $rules;
    }

    /**
     * beforeSave method
     *
     * @param \Cake\Event\Event $event Event object.
     * @param \Crm\Model\Entity\ContactsAccount $entity Entity object.
     * @param \ArrayObject $options Array object.
     * @return void
     */
    public function beforeSave(Event $event, Entity $entity, ArrayObject $options): void
    {
        if (!empty($entity->iban)) {
            $entity->iban = str_replace(' ', '', $entity->iban);
        }

        if (empty($entity->bank) || (!$entity->isNew() && $entity->isDirty('bic') && !$entity->isDirty('bank'))) {
            $banks = array_column(Configure::read('Crm.banks', []), 'name', 'bic');
            $entity->bank = $banks[strtoupper(trim((string)$entity->bic))] ?? null;
        }
    }

    /**
     * afterSave method
     *
     * @param \Cake\Event\Event $event Event object.
     * @param \Crm\Model\Entity\ContactsAccount $entity Entity object.
     * @param \ArrayObject $options Array object.
     * @return void
     */
    public function afterSave(Event $event, Entity $entity, ArrayObject $options): void
    {
        if ($entity->primary) {
            $this->updateAll(['primary' => false], [
                'contact_id' => $entity->contact_id,
                'NOT' => ['id' => $entity->id],
            ]);
        }
        $this->touchContact($entity, $options);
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
        /** @var \Crm\Model\Entity\ContactsAccount $entity */
        $entity = $this->get($entityId, ['fields' => 'contact_id']);

        return $this->Contacts->isOwnedBy($entity->contact_id, $ownerId);
    }
}
