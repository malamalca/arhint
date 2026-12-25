<?php
declare(strict_types=1);

namespace Documents\Model\Table;

use Cake\Core\Plugin;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Cake\Validation\Validator;
use Documents\Model\Entity\DocumentsClient;

/**
 * DocumentsClients Model
 *
 * @property \Cake\ORM\Association\BelongsTo $Contacts
 * @method \Documents\Model\Entity\DocumentsClient get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Documents\Model\Entity\DocumentsClient newEntity(array $data = [], array $options = [])
 * @method \Documents\Model\Entity\DocumentsClient newEmptyEntity()
 * @method \Documents\Model\Entity\DocumentsClient patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class DocumentsClientsTable extends Table
{
    use InvoiceChildTrait;

    /**
     * Initialize method
     *
     * @param array<string, mixed> $config List of options for this table.
     * @return void
     */
    public function initialize(array $config): void
    {
        $this->setTable('documents_clients');
        $this->setDisplayField('title');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->belongsTo('Documents', [
            'foreignKey' => 'document_id',
            'className' => 'Documents.Documents',
        ]);

        $this->belongsTo('Contacts', [
            'foreignKey' => 'contact_id',
            'className' => 'Crm.Contacts',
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
            ->notEmptyString('kind');

        $validator
            ->notEmptyString('title');

        $validator
            ->allowEmptyString('person');

        $validator
            ->allowEmptyString('phone');

        $validator
            ->allowEmptyString('fax');

        $validator
            ->add('email', 'valid', ['rule' => 'email'])
            ->allowEmptyString('email');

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
        //$rules->add($rules->isUnique(['email']));
        //$rules->add($rules->existsIn(['contact_id'], 'Contacts'));
        return $rules;
    }

    /**
     * Checks if entity belongs to user.
     *
     * @param \Documents\Model\Entity\DocumentsClient $entity Entity Id.
     * @param string|null $ownerId User Id.
     * @return bool
     */
    public function isOwnedBy(DocumentsClient $entity, ?string $ownerId): bool
    {
        if (empty($ownerId)) {
            return false;
        }

        switch ($entity->model) {
            case 'Document':
                /** @var \Documents\Model\Table\DocumentsTable $ModelTable */
                $ModelTable = TableRegistry::getTableLocator()->get('Documents.Documents');
                break;
            case 'TravelOrder':
                /** @var \Documents\Model\Table\TravelOrdersTable $ModelTable */
                $ModelTable = TableRegistry::getTableLocator()->get('Documents.TravelOrders');
                break;
            default:
                /** @var \Documents\Model\Table\InvoicesTable $ModelTable */
                $ModelTable = TableRegistry::getTableLocator()->get('Documents.Invoices');
        }

        return $ModelTable->isOwnedBy($entity->document_id, $ownerId);
    }

    /**
     * Finds the CRM contact of the company with the given tax number.
     *
     * The number is compared without spaces, dots and dashes, and a Slovenian number with and without
     * the "SI" prefix ("SI 5500 6787" finds a contact stored as "55006787" and vice versa). Returns null
     * when Crm is not loaded, the number is empty or more than one contact matches.
     *
     * @param string $ownerId Company id.
     * @param mixed $taxNo Tax number as written on the document.
     * @return string|null Contact id.
     */
    public function findContactIdByTaxNo(string $ownerId, mixed $taxNo): ?string
    {
        if ($ownerId === '' || !is_string($taxNo) || !Plugin::isLoaded('Crm')) {
            return null;
        }
        $normalized = strtoupper((string)preg_replace('/[\s.\-]+/', '', $taxNo));
        if ($normalized === '') {
            return null;
        }

        $candidates = [trim($taxNo), $normalized];
        if (preg_match('/^SI(\d{8})$/', $normalized, $match)) {
            $candidates[] = $match[1];
            $candidates[] = 'SI ' . $match[1];
        } elseif (preg_match('/^\d{8}$/', $normalized)) {
            $candidates[] = 'SI' . $normalized;
            $candidates[] = 'SI ' . $normalized;
        }

        $ids = TableRegistry::getTableLocator()->get('Crm.Contacts')->find()
            ->select(['id'])
            ->where([
                'Contacts.owner_id' => $ownerId,
                'Contacts.tax_no IN' => array_values(array_unique($candidates)),
            ])
            ->limit(2)
            ->all()
            ->extract('id')
            ->toList();

        return count($ids) === 1 ? (string)$ids[0] : null;
    }
}
