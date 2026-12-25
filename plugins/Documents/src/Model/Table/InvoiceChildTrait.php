<?php
declare(strict_types=1);

namespace Documents\Model\Table;

use ArrayObject;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\ORM\TableRegistry;

trait InvoiceChildTrait
{
    /** Check the persisted parent under lock and forbid reparenting. */
    private function guardParent(EventInterface $event, EntityInterface $entity): void
    {
        $field = $this->getTable() === 'documents_clients' ? 'document_id' : 'invoice_id';
        /** @var \Documents\Model\Table\InvoicesTable $invoices */
        $invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $id = (string)$entity->get($field);
        $moved = !$entity->isNew() && $entity->getOriginal($field) !== $entity->get($field);
        $party = $field === 'document_id';
        $moved = $moved || ($party && !$entity->isNew() && $entity->isDirty('model')
            && $entity->getOriginal('model') !== $entity->get('model'));
        $invoiceChild = !$party || ($entity->get('model') ?? 'Invoice') === 'Invoice';
        if ($moved || ($invoiceChild && $id !== '' && $invoices->locked($id))) {
            $entity->setError($field, __d('documents', 'Issued invoice data is locked.'));
            $event->stopPropagation();
            $event->setResult(false);
        }
    }

    /** Apply the parent lock to individual and associated writes. */
    public function beforeSave(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        $this->guardParent($event, $entity);
    }

    /** Apply the same restriction to line and party removal. */
    public function beforeDelete(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        $this->guardParent($event, $entity);
    }
}
