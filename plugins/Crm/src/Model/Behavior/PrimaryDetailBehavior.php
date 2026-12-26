<?php
declare(strict_types=1);

namespace Crm\Model\Behavior;

use ArrayObject;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\ORM\Behavior;
use Cake\ORM\TableRegistry;

/** Keep exactly one preferred value per contact for ordinary CRM edits. */
class PrimaryDetailBehavior extends Behavior
{
    /**
     * Makes the entry primary when the contact has no other primary entry.
     *
     * @param \Cake\Event\EventInterface $event Event object.
     * @param \Cake\Datasource\EntityInterface $entity Entity object.
     * @param \ArrayObject $options Options array.
     * @return void
     */
    public function beforeSave(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        if (!($options['touchContact'] ?? true) || !$entity->contact_id) {
            return;
        }

        $conditions = ['contact_id' => $entity->contact_id, 'primary' => true];
        if (!$entity->isNew()) {
            $conditions['id !='] = $entity->id;
        }
        if (!$entity->primary && !$this->_table->exists($conditions)) {
            $entity->primary = true;
        }
    }

    /**
     * Prevents deleting an entry used in a mailing list.
     *
     * @param \Cake\Event\EventInterface $event Event object.
     * @param \Cake\Datasource\EntityInterface $entity Entity object.
     * @param \ArrayObject $options Options array.
     * @return void
     */
    public function beforeDelete(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        if (!($options['touchContact'] ?? true)) {
            return;
        }
        $field = match ($this->_table->getTable()) {
            'contacts_emails' => 'contacts_email_id',
            'contacts_addresses' => 'contacts_address_id',
            default => null,
        };
        if ($field && TableRegistry::getTableLocator()->get('Crm.AdremasContacts')->exists([$field => $entity->id])) {
            $entity->setError('id', __d('crm', 'This entry is used in a mailing list.'));
            $event->setResult(false);
            $event->stopPropagation();
        }
    }

    /**
     * Promotes the next entry when the primary one was deleted.
     *
     * @param \Cake\Event\EventInterface $event Event object.
     * @param \Cake\Datasource\EntityInterface $entity Entity object.
     * @param \ArrayObject $options Options array.
     * @return void
     */
    public function afterDelete(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        if (!($options['touchContact'] ?? true) || !$entity->contact_id) {
            return;
        }

        $next = $this->_table->find()->select(['id', 'primary'])
            ->where(['contact_id' => $entity->contact_id])
            ->orderBy(['primary' => 'DESC', 'created' => 'ASC', 'id' => 'ASC'])->first();
        if ($next && !$next->primary) {
            $this->_table->updateAll(['primary' => true], ['id' => $next->id]);
        }
    }
}
