<?php
declare(strict_types=1);

namespace Documents\Model\Table;

use ArrayObject;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * InvoicesItems Model
 *
 * @property \Documents\Model\Table\VatsTable&\Cake\ORM\Association\BelongsTo $Vats
 * @method \Documents\Model\Entity\InvoicesItem get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Documents\Model\Entity\InvoicesItem newEmptyEntity()
 * @method \Documents\Model\Entity\InvoicesItem newEntity(array $data, array $options = [])
 * @method \Documents\Model\Entity\InvoicesItem patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class InvoicesItemsTable extends Table
{
    use InvoiceChildTrait;

    /** Refresh the invoice after a standalone item save. */
    public function afterSave(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        // Parent saves refresh once after all associated rows have been written.
        if ($options['_primary'] ?? true) {
            $this->Invoices->refreshLines((string)$entity->invoice_id);
        }
    }

    /** Recalculate the balance even after removing the last line. */
    public function afterDelete(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        $this->Invoices->refreshLines((string)$entity->invoice_id);
    }

    /**
     * Initialize method
     *
     * @param array<string, mixed> $config List of options for this table.
     * @return void
     */
    public function initialize(array $config): void
    {
        $this->setTable('invoices_items');
        $this->setDisplayField('id');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
        $this->belongsTo('Invoices', [
            'foreignKey' => 'invoice_id',
            'className' => 'Documents\Model\Table\InvoicesTable',
        ]);
        $this->belongsTo('Vats', [
            'foreignKey' => 'vat_id',
            'className' => 'Documents\Model\Table\VatsTable',
        ]);
    }

    /**
     * Fills the rate and the label of the VAT from `vat_id` when only the id is given.
     *
     * The edit form sends `vat_percent` and `vat_title` with the id; the API and the AI and MCP
     * tools give the id only, and without the rate the item would be taxed at 0 %.
     *
     * @param \Cake\Event\EventInterface $event Event object.
     * @param \ArrayObject $data Data to be marshalled.
     * @param \ArrayObject $options Options.
     * @return void
     */
    public function beforeMarshal(EventInterface $event, ArrayObject $data, ArrayObject $options): void
    {
        if (empty($data['vat_id']) || !is_string($data['vat_id']) || isset($data['vat_percent'])) {
            return;
        }

        /** @var \Documents\Model\Entity\Vat|null $vat */
        $vat = $this->Vats->find()
            ->select(['id', 'descript', 'percent'])
            ->where(['id' => $data['vat_id']])
            ->first();
        if ($vat === null) {
            return;
        }

        $data['vat_percent'] = $vat->percent;
        if (!isset($data['vat_title'])) {
            $data['vat_title'] = $vat->descript;
        }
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
            ->add('id', 'valid', ['rule' => 'numeric'])
            ->allowEmptyString('id', 'create')
            ->allowEmptyString('invoice_id', 'create')
            ->allowEmptyString('item_id', 'create')

            ->add('vat_id', 'valid', ['rule' => 'uuid'])
            ->notEmptyString('vat_id')

            ->requirePresence('descript', 'create')
            ->notEmptyString('descript')
            //->add('qty', 'valid', ['rule' => 'decimal'])

            ->requirePresence('qty', 'create')
            ->notEmptyString('qty')

            ->notEmptyString('unit')

            //->add('price', 'valid', ['rule' => 'decimal'])
            ->requirePresence('price', 'create')
            ->notEmptyString('price')

            //->add('discount', 'valid', ['rule' => 'decimal'])
            ->requirePresence('discount', 'create')
            ->notEmptyString('discount');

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
        $rules->add($rules->existsIn(['invoice_id'], 'Invoices'));
        //$rules->add($rules->existsIn(['item_id'], 'Items'));
        $rules->add($rules->existsIn(['vat_id'], 'Vats'));

        return $rules;
    }
}
