<?php
declare(strict_types=1);

namespace Marketing\Model\Table;

use App\Lib\HtmlSanitizer;
use ArrayObject;
use Cake\Event\EventInterface;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Cake\Validation\Validator;

/**
 * @method \Marketing\Model\Entity\MarketingTemplate newEmptyEntity()
 * @method \Marketing\Model\Entity\MarketingTemplate newEntity(array $data, array $options = [])
 * @method \Marketing\Model\Entity\MarketingTemplate patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class MarketingTemplatesTable extends Table
{
    /**
     * @param array<string, mixed> $config Config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('marketing_templates');
        $this->setDisplayField('title');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }

    /**
     * Validate the placeholder after removing unsupported markup.
     *
     * @param \ArrayObject<string, mixed> $data Template fields.
     */
    public function beforeMarshal(EventInterface $event, ArrayObject $data): void
    {
        if (is_string($data['body'] ?? null)) {
            $data['body'] = HtmlSanitizer::clean($data['body'], email: true);
        }
    }

    /**
     * @param \Cake\Validation\Validator $validator Validator.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator->requirePresence('title', 'create')->notEmptyString('title')->maxLength('title', 200);
        $validator
            ->scalar('body')
            ->allowEmptyString('body')
            ->add('body', 'content', [
                'rule' => fn($value) => is_string($value) && str_contains(strip_tags($value), '{{content}}')
                    && !preg_match('/<[^>]*\{\{content\}\}/', $value),
                'message' => __d('marketing', 'The template needs the placeholder {{content}}.'),
            ]);

        return $validator;
    }

    /**
     * A template used by a campaign cannot be deleted.
     *
     * @param \Cake\ORM\RulesChecker $rules Rules.
     * @return \Cake\ORM\RulesChecker
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->addDelete(
            fn($entity) => !TableRegistry::getTableLocator()->get('Marketing.MarketingCampaigns')
                ->exists(['template_id' => $entity->id]),
            'inUse',
            ['errorField' => 'id', 'message' => __d('marketing', 'The template is used by a campaign.')],
        );

        return $rules;
    }
}
