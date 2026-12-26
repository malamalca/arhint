<?php
declare(strict_types=1);

namespace Crm\Model\Table;

use ArrayObject;
use Cake\Database\Expression\FunctionExpression;
use Cake\Event\Event;
use Cake\ORM\Entity;
use Cake\ORM\Rule\IsUnique;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Cake\Validation\Validator;
use Crm\Lib\CardDAVChanges;
use Crm\Model\Entity\Contact;

/**
 * Contacts Model
 *
 * @extends \Cake\ORM\Table<array{}, \Crm\Model\Entity\Contact>
 * @method bool touch(\Crm\Model\Entity\Contact $entity)
 * @property \Crm\Model\Table\ContactsAccountsTable $ContactsAccounts
 * @property \Crm\Model\Table\ContactsAddressesTable $ContactsAddresses
 * @property \Crm\Model\Table\ContactsEmailsTable $ContactsEmails
 * @property \Crm\Model\Table\ContactsPhonesTable $ContactsPhones
 */
class ContactsTable extends Table
{
    /**
     * Initialize method
     *
     * @param array<string, mixed> $config List of options for this table.
     * @return void
     */
    public function initialize(array $config): void
    {
        $this->setTable('contacts');
        $this->setDisplayField('title');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->belongsTo('Companies', [
            'foreignKey' => 'company_id',
            'className' => 'Crm\Model\Table\ContactsTable',
        ]);

        $this->belongsTo('Users', [
            'foreignKey' => 'owner_id',
            'className' => 'App\Model\Table\UsersTable',
        ]);

        $this->hasMany('Employees', [
            'foreignKey' => 'company_id',
            'className' => 'Crm\Model\Table\ContactsTable',
        ]);

        $this->hasMany('Crm.ContactsEmails', [
            'dependent' => true,
            'sort' => 'ContactsEmails.primary DESC, ContactsEmails.email',
        ]);

        $this->hasMany('Crm.ContactsPhones', [
            'dependent' => true,
        ]);

        $this->hasMany('Crm.ContactsAddresses', [
            'dependent' => true,
            'sort' => 'ContactsAddresses.primary DESC, ContactsAddresses.street',
        ]);

        $this->hasMany('Crm.ContactsAccounts', [
            'dependent' => true,
            'sort' => 'ContactsAccounts.primary DESC, ContactsAccounts.bic',
        ]);

        $this->hasOne('PrimaryAddresses', [
            'className' => 'Crm\Model\Table\ContactsAddressesTable',
            'foreignKey' => 'contact_id',
            'conditions' => ['PrimaryAddresses.primary' => true],
        ]);
        $this->hasOne('PrimaryEmails', [
            'className' => 'Crm\Model\Table\ContactsEmailsTable',
            'foreignKey' => 'contact_id',
            'conditions' => ['PrimaryEmails.primary' => true],
        ]);
        $this->hasOne('PrimaryPhones', [
            'className' => 'Crm\Model\Table\ContactsPhonesTable',
            'foreignKey' => 'contact_id',
            'conditions' => ['PrimaryPhones.primary' => true],
        ]);
        $this->hasOne('PrimaryAccounts', [
            'className' => 'Crm\Model\Table\ContactsAccountsTable',
            'foreignKey' => 'contact_id',
            'conditions' => ['PrimaryAccounts.primary' => true],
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
            ->requirePresence('kind', 'create')
            ->notEmptyString('kind')
            ->inList('kind', ['T', 'C'])
            ->requirePresence('title', fn($context) => $context['newRecord']
                && ($context['data']['kind'] ?? '') === 'C')
            ->allowEmptyString('title', null, fn($context) => ($context['data']['kind'] ?? '') !== 'C')
            ->requirePresence('surname', fn($context) => $context['newRecord']
                && ($context['data']['kind'] ?? '') === 'T'
                && trim((string)($context['data']['name'] ?? '')) === '')
            ->allowEmptyString('name')
            ->allowEmptyString('surname', null, fn($context) => !$context['newRecord']
                || ($context['data']['kind'] ?? '') !== 'T'
                || trim((string)($context['data']['name'] ?? '')) !== '')

            ->allowEmptyString('descript')
            ->allowEmptyString('mat_no')

            ->allowEmptyString('tax_no')

            ->add('tax_status', 'valid', ['rule' => 'boolean'])

            ->allowEmptyString('tax_status')
            ->allowEmptyString('company_id')
            ->allowEmptyString('job')
            ->add('syncable', 'valid', ['rule' => 'boolean']);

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
        $rules->add(fn($contact) => match ($contact->kind) {
            'T' => trim((string)$contact->name) !== '' || trim((string)$contact->surname) !== '',
            'C' => trim((string)$contact->title) !== '',
            default => false,
        }, 'contactName', ['errorField' => 'title', 'message' => __d('crm', 'Enter a contact name.')]);
        $rules->add(fn($contact) => !$contact->company_id || !$contact->isDirty('company_id') ||
            ($contact->id !== $contact->company_id && $this->exists([
                'id' => $contact->company_id, 'kind' => 'C', 'owner_id' => $contact->owner_id,
            ])), 'employer', ['errorField' => 'company_id']);
        $rules->add(new IsUnique(['owner_id', 'tax_no'], ['allowMultipleNulls' => true]), 'uniqueTax', [
            'errorField' => 'tax_no',
        ]);

        return $rules;
    }

    /**
     * Trims names and stores an empty tax number as null.
     *
     * @param \Cake\Event\Event $event Event object.
     * @param \ArrayObject $data Request data.
     * @param \ArrayObject $options Options array.
     * @return void
     */
    public function beforeMarshal(Event $event, ArrayObject $data, ArrayObject $options): void
    {
        foreach (['name', 'surname', 'title'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = trim($data[$field]);
            }
        }
        if (isset($data['tax_no']) && trim((string)$data['tax_no']) === '') {
            $data['tax_no'] = null;
        }
    }

    /**
     * beforeSave method
     *
     * @param \Cake\Event\Event $event Event object.
     * @param \Crm\Model\Entity\Contact $entity Entity object.
     * @param \ArrayObject $options Options array.
     * @return void
     */
    public function beforeSave(Event $event, Entity $entity, ArrayObject $options): void
    {
        if ($entity->kind == 'T') {
            $entity->title = implode(' ', array_filter([$entity->surname, $entity->name]));
        }
    }

    /**
     * afterSave method
     *
     * @param \Cake\Event\Event $event Event object.
     * @param \Crm\Model\Entity\Contact $entity Entity object.
     * @param \ArrayObject $options Options array.
     * @return void
     */
    public function afterSave(Event $event, Entity $entity, ArrayObject $options): void
    {
        /** @var \Crm\Model\Table\ContactsSearchIndexTable $ContactsSearchIndexTable */
        $ContactsSearchIndexTable = TableRegistry::getTableLocator()->get('Crm.ContactsSearchIndex');
        $ContactsSearchIndexTable->updateContactIndex($entity->id);
        if ($entity instanceof Contact) {
            (new CardDAVChanges($this))->record($entity);
        }
    }

    /**
     * @param \Cake\Event\Event $event Delete event.
     * @param \Crm\Model\Entity\Contact $entity Deleted contact.
     * @return void
     */
    public function afterDelete(Event $event, Contact $entity): void
    {
        TableRegistry::getTableLocator()->get('Crm.ContactsSearchIndex')->deleteAll(['contact_id' => $entity->id]);
        (new CardDAVChanges($this))->record($entity, true);
    }

    /**
     * Checks if entity belongs to user.
     *
     * @param string|null $entityId Entity Id.
     * @param string|null $ownerId User Id.
     * @return bool
     */
    public function isOwnedBy(?string $entityId, ?string $ownerId): bool
    {
        return !empty($entityId) && !empty($ownerId) && $this->exists(['id' => $entityId, 'owner_id' => $ownerId]);
    }

    /** Filter by kind before the full-text limit and preserve relevance in the final ORM query. */
    public function filter(array $filter, ?string $ownerId = null): array
    {
        $conditions = [];
        $order = ['Contacts.title' => 'ASC', 'Contacts.id' => 'ASC'];
        $kind = $filter['kind'] ?? null;
        if ($kind !== null) {
            $conditions['Contacts.kind'] = $kind;
        }
        $term = trim((string)($filter['search'] ?? ''));
        if ($term !== '') {
            /** @var \Crm\Model\Table\ContactsSearchIndexTable $index */
            $index = TableRegistry::getTableLocator()->get('Crm.ContactsSearchIndex');
            $ids = array_keys($index->search($term, (string)$ownerId, $kind));
            if ($ids) {
                $order = [new FunctionExpression('FIELD', ['Contacts.id' => 'identifier', ...$ids])];
            }
            $filter['id'] = $ids;
        }
        if (isset($filter['id'])) {
            if ($filter['id']) {
                $conditions['Contacts.id IN'] = (array)$filter['id'];
            } else {
                $conditions['Contacts.id IS'] = null;
            }
        }

        return compact('conditions', 'order');
    }
}
