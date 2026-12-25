<?php
declare(strict_types=1);

namespace Crm\Model\Table;

use ArrayObject;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;

trait TouchContactTrait
{
    /**
     * Keep sync timestamps and the search index current on standalone deletes.
     * Sync backends save the parent once after applying all changes.
     *
     * @param \Cake\Event\EventInterface $event Delete event.
     * @param \Cake\Datasource\EntityInterface $entity Deleted detail.
     * @param \ArrayObject $options Delete options.
     * @return void
     */
    public function afterDelete(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        $this->touchContact($entity, $options);
    }

    /**
     * @param \Cake\Datasource\EntityInterface $entity Saved or deleted detail.
     * @param \ArrayObject $options Persistence options.
     * @return void
     */
    private function touchContact(EntityInterface $entity, ArrayObject $options): void
    {
        $id = $entity->get('contact_id');
        if (!$id || !($options['_primary'] ?? true) || !($options['touchContact'] ?? true)) {
            return;
        }

        /** @var \Crm\Model\Entity\Contact|null $contact */
        $contact = $this->Contacts->find()->where(['Contacts.id' => $id])->first();
        if ($contact) {
            /** @var \Cake\ORM\Behavior\TimestampBehavior $timestamp */
            $timestamp = $this->Contacts->getBehavior('Timestamp');
            $timestamp->touch($contact);
            $this->Contacts->saveOrFail($contact);
        }
    }
}
