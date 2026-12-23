<?php
declare(strict_types=1);

namespace Marketing\Model\Table;

use ArrayObject;
use Cake\Event\EventInterface;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;
use Marketing\Lib\Tags;
use Marketing\Model\Entity\MarketingCampaign;

/**
 * @property \Marketing\Model\Table\MarketingTemplatesTable&\Cake\ORM\Association\BelongsTo $Templates
 * @property \Marketing\Model\Table\MarketingProvidersTable&\Cake\ORM\Association\BelongsTo $Providers
 * @property \Marketing\Model\Table\MarketingMessagesTable&\Cake\ORM\Association\HasMany $Messages
 * @property \Marketing\Model\Table\MarketingLinksTable&\Cake\ORM\Association\HasMany $Links
 * @method \Marketing\Model\Entity\MarketingCampaign newEmptyEntity()
 * @method \Marketing\Model\Entity\MarketingCampaign newEntity(array $data, array $options = [])
 * @method \Marketing\Model\Entity\MarketingCampaign get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Marketing\Model\Entity\MarketingCampaign patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class MarketingCampaignsTable extends Table
{
    /**
     * @param array<string, mixed> $config Config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('marketing_campaigns');
        $this->setDisplayField('name');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
        $this->addBehavior('Marketing.MarketingTags', ['foreignKey' => 'campaign_id']);

        $this->belongsTo('Templates', [
            'className' => 'Marketing.MarketingTemplates',
            'foreignKey' => 'template_id',
            'propertyName' => 'template',
        ]);
        $this->belongsTo('Providers', [
            'className' => 'Marketing.MarketingProviders',
            'foreignKey' => 'provider_id',
            'propertyName' => 'provider',
        ]);
        $this->hasMany('Messages', [
            'className' => 'Marketing.MarketingMessages',
            'foreignKey' => 'campaign_id',
            'dependent' => true,
            'cascadeCallbacks' => false,
        ]);
        $this->hasMany('Links', [
            'className' => 'Marketing.MarketingLinks',
            'foreignKey' => 'campaign_id',
            'dependent' => true,
            'cascadeCallbacks' => false,
        ]);
    }

    /**
     * Protect delivery history even when a caller bypasses the controller.
     *
     * @param \Cake\ORM\RulesChecker $rules Rules.
     * @return \Cake\ORM\RulesChecker
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->addDelete(fn(MarketingCampaign $campaign) => $campaign->status === MarketingCampaign::DRAFT
            && !$this->Messages->exists(['campaign_id' => $campaign->id]), 'unusedDraft');

        return $rules;
    }

    /**
     * Normalize tag input and empty ids.
     *
     * @param \Cake\Event\EventInterface $event Event.
     * @param \ArrayObject<string, mixed> $data Data.
     * @param \ArrayObject<string, mixed> $options Options.
     * @return void
     */
    public function beforeMarshal(EventInterface $event, ArrayObject $data, ArrayObject $options): void
    {
        if (array_key_exists('tags', (array)$data)) {
            $data['tags'] = implode(', ', Tags::toList($data['tags']));
        }
        foreach (['template_id', 'provider_id', 'scheduled', 'reply_to', 'from_name'] as $field) {
            if (isset($data[$field]) && $data[$field] === '') {
                $data[$field] = null;
            }
        }
        foreach (['from_email', 'reply_to'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = trim($data[$field]);
            }
        }
    }

    /**
     * @param \Cake\Validation\Validator $validator Validator.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator->requirePresence('name', 'create')->notEmptyString('name')->maxLength('name', 200);
        $validator->requirePresence('subject', 'create')->notEmptyString('subject')->maxLength('subject', 255);
        $validator->allowEmptyString('from_name')->maxLength('from_name', 200);
        $validator
            ->requirePresence('from_email', 'create')
            ->notEmptyString('from_email')
            ->email('from_email', false, __d('marketing', 'Enter a valid e-mail address.'));
        $validator
            ->allowEmptyString('reply_to')
            ->email('reply_to', false, __d('marketing', 'Enter a valid e-mail address.'));
        $validator->allowEmptyDateTime('scheduled')->dateTime('scheduled');
        $validator->boolean('track_clicks');
        $validator->inList('tag_match', array_keys(MarketingCampaign::tagModes()));

        return $validator;
    }
}
