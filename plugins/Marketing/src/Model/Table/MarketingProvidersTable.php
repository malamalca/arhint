<?php
declare(strict_types=1);

namespace Marketing\Model\Table;

use ArrayObject;
use Cake\Event\EventInterface;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Cake\Validation\Validator;
use Marketing\Model\Entity\MarketingProvider;

/**
 * @method \Marketing\Model\Entity\MarketingProvider newEmptyEntity()
 * @method \Marketing\Model\Entity\MarketingProvider newEntity(array $data, array $options = [])
 * @method \Marketing\Model\Entity\MarketingProvider patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class MarketingProvidersTable extends Table
{
    /**
     * @param array<string, mixed> $config Config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('marketing_providers');
        $this->setDisplayField('title');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }

    /**
     * Decimal commas; empty limits mean no limit.
     *
     * @param \Cake\Event\EventInterface $event Event.
     * @param \ArrayObject<string, mixed> $data Data.
     * @param \ArrayObject<string, mixed> $options Options.
     * @return void
     */
    public function beforeMarshal(EventInterface $event, ArrayObject $data, ArrayObject $options): void
    {
        if (isset($data['per_second']) && is_string($data['per_second'])) {
            $data['per_second'] = str_replace(',', '.', trim($data['per_second']));
        }
        foreach (['per_hour', 'per_day'] as $field) {
            if (isset($data[$field]) && $data[$field] === '') {
                $data[$field] = null;
            }
        }
    }

    /**
     * A new provider gets the secret of its notification URL; one default provider per owner.
     *
     * @param \Cake\Event\EventInterface $event Event.
     * @param \Marketing\Model\Entity\MarketingProvider $entity Provider.
     * @return void
     */
    public function beforeSave(EventInterface $event, MarketingProvider $entity): void
    {
        if (empty($entity->webhook_token)) {
            $entity->set('webhook_token', bin2hex(random_bytes(20)));
        }
    }

    /**
     * @param \Cake\Event\EventInterface $event Event.
     * @param \Marketing\Model\Entity\MarketingProvider $entity Provider.
     * @return void
     */
    public function afterSave(EventInterface $event, MarketingProvider $entity): void
    {
        if ($entity->is_default) {
            $this->updateAll(
                ['is_default' => false],
                ['owner_id' => $entity->owner_id, 'id !=' => $entity->id, 'is_default' => true],
            );
        }
    }

    /**
     * @param \Cake\Validation\Validator $validator Validator.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator->requirePresence('title', 'create')->notEmptyString('title')->maxLength('title', 200);
        $validator->requirePresence('kind', 'create')->inList('kind', array_keys(MarketingProvider::kinds()));
        $validator->decimal('per_second')->greaterThan('per_second', 0)->lessThanOrEqual('per_second', 1000);
        $validator->allowEmptyString('per_hour')->integer('per_hour')->greaterThan('per_hour', 0);
        $validator->allowEmptyString('per_day')->integer('per_day')->greaterThan('per_day', 0);

        return $validator;
    }

    /**
     * A provider used by a campaign cannot be deleted.
     *
     * @param \Cake\ORM\RulesChecker $rules Rules.
     * @return \Cake\ORM\RulesChecker
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add(function (MarketingProvider $provider): bool|string {
            $field = $provider->invalidCredential();

            return $field === null
                ? true
                : __d('marketing', 'Check the provider setting {0}.', __d('marketing', $field));
        }, 'credentials', ['errorField' => 'kind']);
        $rules->addDelete(
            fn($entity) => !TableRegistry::getTableLocator()->get('Marketing.MarketingCampaigns')
                ->exists(['provider_id' => $entity->id]),
            'inUse',
            ['errorField' => 'id', 'message' => __d('marketing', 'The provider is used by a campaign.')],
        );

        return $rules;
    }
}
