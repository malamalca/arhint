<?php
declare(strict_types=1);

namespace Documents\Model\Table;

use ArrayObject;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\I18n\DateTime;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Cake\Validation\Validator;
use Documents\Lib\RfReference;
use Documents\Lib\SiReference;
use Documents\Model\Entity\Document;
use Documents\Model\Entity\DocumentsCounter;
use Documents\Model\Entity\Invoice;
use Documents\Model\Entity\TravelOrder;

/**
 * DocumentsCounters Model
 *
 * @method \Documents\Model\Entity\DocumentsCounter get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Documents\Model\Entity\DocumentsCounter newEmptyEntity()
 * @method \Documents\Model\Entity\DocumentsCounter patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class DocumentsCountersTable extends Table
{
    /** Allocate only under a row lock. The caller's save transaction owns the reservation. */
    public function allocate(Document|Invoice|TravelOrder $record): void
    {
        $this->getConnection()->transactional(function () use ($record): void {
            $counter = $this->find()->where(['id' => $record->counter_id])->epilog('FOR UPDATE')->firstOrFail();
            $kind = match (true) {
                $record instanceof Invoice => 'Invoices',
                $record instanceof Document => 'Documents',
                default => 'TravelOrders',
            };
            if (
                !$counter instanceof DocumentsCounter || !$counter->active
                || strcasecmp((string)$counter->kind, $kind) !== 0
                || !$record->owner_id || $counter->owner_id !== $record->owner_id
            ) {
                $record->setError('counter_id', __d('documents', 'Select an active counter for this document.'));

                return;
            }

            if ($this->numberInUse($counter, (int)$counter->counter)) {
                $record->setError('counter_id', __d('documents', 'Counter is behind existing numbers.'));

                return;
            }
            $record->documents_counter = $counter;
            $record->setDirty('documents_counter', false);
            $record->counter = $counter->counter + 1;
            $record->allocation_year = (int)(new DateTime())->format('Y');
            if ($counter->mask) {
                $record->no = (string)$this->generateNo($counter->toArray());
            }
            if ($record instanceof Invoice) {
                $record->generatePaymentReference($counter);
            }
            $this->updateAll(['counter' => $record->counter], ['id' => $counter->id]);
        });
    }

    /** Check the proposed high-water mark while holding the counter lock. */
    private function numberInUse(DocumentsCounter $counter, int $proposed): bool
    {
        $year = (int)(new DateTime())->format('Y');
        $table = TableRegistry::getTableLocator()->get('Documents.' . $counter->kind);

        return $table->exists([
            'counter_id' => $counter->id,
            'counter >' => $proposed,
            'OR' => [
                ['allocation_year' => $year],
                // Pre-upgrade rows do not have a recorded allocation period.
                [
                    'allocation_year IS' => null,
                    'dat_issue >=' => $year . '-01-01',
                    'dat_issue <' => ($year + 1) . '-01-01',
                ],
            ],
        ]);
    }

    /** Reject stale, conflicting or reclassified sequences before writing changes. */
    public function beforeSave(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        if ($entity->isNew() || !array_intersect(['counter', 'direction', 'kind'], $entity->getDirty())) {
            return;
        }
        /** @var \Documents\Model\Entity\DocumentsCounter $current */
        $current = $this->find()->where(['id' => $entity->id])->epilog('FOR UPDATE')->firstOrFail();
        $expected = $options['expectedCounter'] ?? $entity->getOriginal('counter');
        $kindChanged = $entity->isDirty('kind') && $entity->kind !== $current->kind;
        $directionChanged = $entity->isDirty('direction') && $entity->direction !== $current->direction;
        if ($kindChanged || $directionChanged) {
            foreach (['Invoices', 'Documents', 'TravelOrders'] as $model) {
                $table = TableRegistry::getTableLocator()->get('Documents.' . $model);
                if ($table->exists(['counter_id' => $entity->id])) {
                    $entity->setError($kindChanged ? 'kind' : 'direction', __d('documents', 'This counter is in use.'));
                    break;
                }
            }
        }
        if ($entity->isDirty('counter') && (int)$expected !== (int)$current->counter) {
            $entity->setError('counter', __d('documents', 'Counter advanced. Reload and review the number.'));
        } elseif (
            $entity->isDirty('counter') && in_array($current->kind, ['Invoices', 'Documents', 'TravelOrders'], true)
            && $this->numberInUse($current, (int)$entity->counter)
        ) {
            $entity->setError('counter', __d('documents', 'This would reuse an existing number.'));
        }
        if ($entity->hasErrors()) {
            $event->stopPropagation();
            $event->setResult(false);
        }
    }

    /** Keep counters referenced by existing records. */
    public function beforeDelete(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        $this->find()->where(['id' => $entity->id])->epilog('FOR UPDATE')->firstOrFail();
        foreach (['Invoices', 'Documents', 'TravelOrders'] as $model) {
            if (TableRegistry::getTableLocator()->get('Documents.' . $model)->exists(['counter_id' => $entity->id])) {
                $entity->setError('id', __d('documents', 'This counter is in use. Archive it instead.'));
                $event->stopPropagation();
                $event->setResult(false);

                return;
            }
        }
    }

    /**
     * Initialize method
     *
     * @param array<string, mixed> $config List of options for this table.
     * @return void
     */
    public function initialize(array $config): void
    {
        $this->setTable('documents_counters');
        $this->setDisplayField('title');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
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
            ->allowEmptyString('id', 'create')
            ->allowEmptyString('direction')
            ->add('counter', 'valid', ['rule' => 'numeric'])
            ->requirePresence('counter', 'create')
            ->notEmptyString('counter')
            ->allowEmptyString('title')
            ->allowEmptyString('mask')

            ->allowEmptyString('pmt_mod')
            ->add('pmt_mod', 'generatedModel', [
                'rule' => fn($value) => SiReference::canGenerate((string)$value)
                    || RfReference::isSelected((string)$value),
                'message' => __d('documents', 'Only reference models 00, 12 and RF can be generated.'),
            ])
            ->allowEmptyString('pmt_ref')
            ->add('pmt_ref', 'template', [
                'rule' => fn($value) => preg_match('/^(\d|-|\[\[(year|month|no)\]\])+$/', (string)$value) === 1,
                'message' => __d('documents', 'Use digits, hyphens and [[no]], [[year]], [[month]] templates.'),
            ])

            ->allowEmptyString('template_descript')
            ->allowEmptyString('tpl_title')
            ->allowEmptyString('tpl_header_id')
            ->allowEmptyString('tpl_body_id')
            ->allowEmptyString('tpl_footer_id')
            ->add('tax_confirmation', 'valid', ['rule' => 'boolean'])
            ->allowEmptyString('tax_confirmation')
            ->notEmptyString(
                'tax_premise_id',
                __d('documents', 'Business premise is required for tax confirmation.'),
                fn($context) => !empty($context['data']['tax_confirmation']),
            )
            ->notEmptyString(
                'device_no',
                __d('documents', 'Electronic device no is required for tax confirmation.'),
                fn($context) => !empty($context['data']['tax_confirmation']),
            )
            ->maxLength('device_no', 20)
            ->add('device_no', 'chars', [
                'rule' => ['custom', '/^[A-Za-z0-9]*$/'],
                'message' => __d('documents', 'Only letters and digits are allowed.'),
            ])
            ->add('ai_processing', 'valid', ['rule' => 'boolean'])
            ->allowEmptyString('ai_processing')
            ->add('active', 'valid', ['rule' => 'boolean'])
            ->requirePresence('active', 'create')
            ->notEmptyString('active');

        return $validator;
    }

    /**
     * generateNo method
     *
     * @param mixed $id Counter id or counter data from which a new no is generated.
     * @return string|bool Generated document number or false on failure.
     */
    public function generateNo(mixed $id): string|bool
    {
        $ret = false;

        if (is_string($id)) {
            $data = $this->find()
                ->select(['id', 'counter', 'mask'])
                ->where(['id' => $id])
                ->firstOrFail()
                ->toArray();
        } elseif (is_array($id)) {
            $data = $id;
        }

        if (isset($data['mask']) && isset($data['counter'])) {
            $ret = strtr(
                $data['mask'],
                [
                    '[[year]]' => (new DateTime())->i18nFormat('yyyy'),
                    '[[month]]' => (new DateTime())->i18nFormat('MM'),
                    '[[no]]' => (int)$data['counter'] + 1,
                    '[[no.2]]' => str_pad((string)((int)$data['counter'] + 1), 2, '0', STR_PAD_LEFT),
                    '[[no.3]]' => str_pad((string)((int)$data['counter'] + 1), 3, '0', STR_PAD_LEFT),
                ],
            );
        }

        return $ret;
    }

    /**
     * Fetch active counters for the current authorization scope.
     *
     * @param string $userId Users id
     * @param \Cake\ORM\Query\SelectQuery $scopedQuery Query with applied scope
     * @param string|null $filterKind Filter by counter kind
     * @return mixed $counters
     */
    public function rememberForUser(string $userId, SelectQuery $scopedQuery, ?string $filterKind = null): mixed
    {
        // Scope and active status may change for every member of the company.
        $counters = $scopedQuery->where(['active' => true])->orderBy(['direction DESC', 'title'])->all();

        if (!empty($filterKind)) {
            $counters = $counters->filter(fn($value, $key) => $value->kind == $filterKind);
        }

        return $counters;
    }

    /**
     * findDefaultCounter method
     *
     * @param \Cake\ORM\Query\SelectQuery $query Query with applied scope
     * @param string $kind Counter kind (document, invoice, travelorder)
     * @param string|null $counterType Counter type
     * @return mixed Counter data or false on failure.
     */
    public function findDefaultCounter(SelectQuery $query, string $kind, ?string $counterType = null): mixed
    {
        $params = ['order' => null, 'conditions' => []];

        // no counter specified; find first (or default) counter
        $params['conditions'] = ['active' => true, 'kind' => $kind];
        $params['order'] = ['active', 'direction DESC', 'title'];

        if (!empty($counterType)) {
            if (in_array($counterType, ['received', 'issued', 'other'])) {
                $params['conditions']['direction'] = $counterType;
            } elseif ($counterType == 'archived') {
                $params['conditions']['active'] = false;
            }
        }

        $ret = $query
            ->select()
            ->where($params['conditions'])
            ->orderBy($params['order'])
            ->first();

        return $ret;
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
     * filter method
     *
     * @param array<string, mixed> $filter Filter data.
     * @return array<string, mixed>
     */
    public function filter(array &$filter): array
    {
        $ret = ['conditions' => [], 'contain' => []];

        if (isset($filter['type'])) {
            $ret['conditions']['DocumentsCounters.doc_type'] = $filter['type'];
        }

        if (!empty($filter['inactive'])) {
            $ret['conditions']['DocumentsCounters.active IN'] = [true, false];
        }

        if (!empty($filter['search'])) {
            $ret['conditions']['DocumentsCounters.title LIKE'] = '%' . $filter['search'] . '%';
        }

        return $ret;
    }
}
