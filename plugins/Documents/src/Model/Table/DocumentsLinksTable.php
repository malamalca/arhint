<?php
declare(strict_types=1);

namespace Documents\Model\Table;

use ArrayObject;
use Cake\Datasource\EntityInterface;
use Cake\Datasource\ResultSetInterface;
use Cake\Event\Event;
use Cake\ORM\Entity;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Cake\Utility\Text;
use Cake\Validation\Validator;
use Documents\Model\Entity\DocumentsLink;

/**
 * DocumentsLinks Model
 *
 * @method \Documents\Model\Entity\DocumentsLink get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Documents\Model\Entity\DocumentsLink newEmptyEntity()
 * @method \Documents\Model\Entity\DocumentsLink patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class DocumentsLinksTable extends Table
{
    /**
     * Initialize method
     *
     * @param array<string, mixed> $config List of options for this table.
     * @return void
     */
    public function initialize(array $config): void
    {
        $this->setTable('documents_links');
        $this->setDisplayField('id');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->belongsTo('Documents.Invoices', [
            'foreignKey' => 'document_id',
        ]);
        $this->belongsTo('Documents.TravelOrders', ['foreignKey' => 'document_id']);
        $this->belongsTo('Documents.Documents', [
            'foreignKey' => 'document_id',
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
            ->allowEmptyString('id', 'create')
            ->add('link_id', 'valid', ['rule' => 'uuid'])
            ->allowEmptyString('link_id')
            ->add('document_id', 'valid', ['rule' => 'uuid'])
            ->allowEmptyString('document_id');

        return $validator;
    }

    /** Resolve a supported document type for authorization or locking. */
    public function target(string $model, string $id, bool $lock = false): ?EntityInterface
    {
        if (!in_array($model, ['Invoice', 'Document', 'TravelOrder'], true)) {
            return null;
        }
        $table = TableRegistry::getTableLocator()->get('Documents.' . $model . 's');
        $query = $table->find()->where(['id' => $id]);
        if ($lock) {
            $query->epilog('FOR UPDATE');
        }

        return $query->first();
    }

    /** Lock the targets in a consistent order, checking ownership and issuance state. */
    private function editable(array $members): bool
    {
        sort($members);
        $owner = null;
        foreach ($members as [$model, $id]) {
            $target = $this->target($model, $id, true);
            if (!$target || !$target->owner_id || ($owner && $owner !== $target->owner_id)) {
                return false;
            }
            if ($model === 'Invoice' && $this->Invoices->locked($id)) {
                return false;
            }
            $owner = $target->owner_id;
        }

        return true;
    }

    /** Check the entire group before removing either side of a pair. */
    public function beforeDelete(Event $event, Entity $entity, ArrayObject $options): void
    {
        $members = [];
        foreach ($this->find()->where(['link_id' => $entity->link_id]) as $link) {
            $members[] = [$link->model, $link->document_id];
        }
        if (!$this->editable($members)) {
            $event->stopPropagation();
            $event->setResult(false);
        }
    }

    /** Remove the last membership of a dissolved group. */
    public function afterDelete(Event $event, Entity $entity, ArrayObject $options): void
    {
        $cnt = $this
            ->find()
            ->where(['link_id' => $entity->link_id])
            ->count();

        // only delete when there is only one document in a group of linked documents
        if ($cnt == 1) {
            $this->deleteAll(['link_id' => $entity->link_id]);
        }
    }

    /**
     * Links two documents
     *
     * @param string $model First document's model
     * @param string $id1 First document's id
     * @param string $model2 Second document's model
     * @param string $id2 Second document's id
     * @return string|false
     */
    public function two(string $model, string $id1, string $model2, string $id2): string|false
    {
        return $this->getConnection()->transactional(function () use ($model, $id1, $model2, $id2) {
            $members = [[$model, $id1], [$model2, $id2]];
            if (($model === $model2 && strcasecmp(trim($id1), trim($id2)) === 0) || !$this->editable($members)) {
                return false;
            }
            $groups = $this->find()->select(['link_id'])->where(['model' => $model, 'document_id' => $id1]);
            if (
                $this->find()->where([
                'link_id IN' => $groups, 'model' => $model2, 'document_id' => $id2,
                ])->epilog('FOR UPDATE')->first()
            ) {
                return false;
            }
            $group = Text::uuid();
            foreach ($members as [$type, $id]) {
                $link = $this->newEntity(['link_id' => $group, 'document_id' => $id, 'model' => $type]);
                if (!$this->save($link, ['atomic' => false])) {
                    return false;
                }
            }

            return $group;
        });
    }

    /** Return the other members of all groups containing the specified document. */
    public function forDocument(string $id, string $documentScope): ResultSetInterface|array
    {
        $ret = [];
        $links = $this->find()
            ->where(['document_id' => $id, 'model' => substr($documentScope, 0, -1)])
            ->all()
            ->combine('link_id', 'document_id')
            ->toArray();

        if (!empty($links)) {
            $ret = $this->find()
                ->where([
                    'OR' => ['document_id !=' => $id, 'model !=' => substr($documentScope, 0, -1)],
                    'link_id IN' => array_keys($links),
                ])
                ->contain(['TravelOrders', 'Invoices', 'Documents'])
                ->orderBy(['DocumentsLinks.created' => 'ASC'])
                ->all();
        }

        return $ret;
    }

    /**
     * Numbers of the documents linked to the specified document.
     *
     * @param string $id Document id
     * @return array<int, string>
     */
    public function linkedDocumentNumbers(string $id): array
    {
        $links = $this->forDocument($id, 'Invoices');

        $numbers = [];
        foreach ($links as $link) {
            /** @var \Documents\Model\Entity\DocumentsLink $link */
            $linked = $link->linkedDocument()['document'] ?? null;
            $no = trim((string)($linked->no ?? ''));
            if ($no !== '') {
                $numbers[$no] = $no;
            }
        }

        return array_values($numbers);
    }

    /**
     * Checks if entity belongs to user.
     *
     * @param \Documents\Model\Entity\DocumentsLink $entity Entity
     * @param string $ownerId User Id.
     * @return bool
     */
    public function isOwnedBy(DocumentsLink $entity, string $ownerId): bool
    {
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
}
