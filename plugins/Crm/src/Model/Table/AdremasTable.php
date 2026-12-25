<?php
declare(strict_types=1);

namespace Crm\Model\Table;

use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Cake\Validation\Validator;

/**
 * Adremas Model
 *
 * @method \Crm\Model\Entity\Adrema newEmptyEntity()
 * @method \Crm\Model\Entity\Adrema newEntity(array $data, array $options = [])
 * @method \Crm\Model\Entity\Adrema get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Crm\Model\Entity\Adrema patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class AdremasTable extends Table
{
    use AdremaFilesTrait;

    private const DATA_COLUMN = 'user_values';
    private const FILE_MODELS = ['atch' => 'Adrema.atch', 'xls' => 'Adrema.xls'];

    /**
     * Initialize method
     *
     * @param array<string, mixed> $config List of options for this table.
     * @return void
     */
    public function initialize(array $config): void
    {
        $this->setTable('adremas');
        $this->setDisplayField('title');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
        $this->hasMany('FormAttachments', [
            'foreignKey' => 'foreign_id',
            'conditions' => ['model LIKE' => 'Adrema.%'],
            'dependent' => true,
            'cascadeCallbacks' => true,
            'className' => 'App\Model\Table\AttachmentsTable',
        ]);
        $this->hasMany('Attachments', [
            'foreignKey' => 'foreign_id',
            'conditions' => ['model' => 'Adrema'],
            'dependent' => true,
            'cascadeCallbacks' => true,
        ]);
        $this->hasMany('Crm.AdremaDeliveries', ['foreignKey' => 'adrema_id', 'dependent' => true]);
        $this->hasMany('Crm.AdremasContacts', [
            'foreignKey' => 'adrema_id',
            'dependent' => true,
            'cascadeCallbacks' => true,
        ]);
        $this->belongsToMany('Contacts', [
            'foreignKey' => 'adrema_id',
            'targetForeignKey' => 'contact_id',
            'through' => 'Crm.AdremasContacts',
            'className' => 'Crm\Model\Table\ContactsTable',
            'dependent' => false,
        ]);
        $this->belongsTo('Projects', [
            'foreignKey' => 'project_id',
            'className' => 'Projects\Model\Table\ProjectsTable',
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
            ->allowEmptyString('title');

        return $validator;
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

    /** Called within the transaction that creates the destination. */
    public function copyAddresses(string $sourceId, string $destId): bool
    {
        $dest = $this->get($destId);
        if ($sourceId === $destId || !$this->isOwnedBy($sourceId, $dest->owner_id)) {
            return false;
        }
        $rows = TableRegistry::getTableLocator()->get('Crm.AdremasContacts');
        foreach ($rows->find()->where(['adrema_id' => $sourceId]) as $address) {
            $values = $address->user_data ?? [];
            unset($values['atch']);
            $copy = $rows->newEntity([
                'adrema_id' => $destId,
                'contact_id' => $address->contact_id,
                'contacts_email_id' => $address->contacts_email_id,
                'contacts_address_id' => $address->contacts_address_id,
                'data' => $values,
            ]);
            if (!$rows->save($copy)) {
                return false;
            }
        }

        return true;
    }
}
