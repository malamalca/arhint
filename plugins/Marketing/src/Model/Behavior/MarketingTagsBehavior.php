<?php
declare(strict_types=1);

namespace Marketing\Model\Behavior;

use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\ORM\Behavior;
use Marketing\Lib\Tags;
use Marketing\Model\Entity\MarketingCampaign;

/**
 * Resolve names supplied by forms, imports and MCP within the parent save transaction.
 * Only explicit changes replace the links. A status update must leave them intact.
 */
class MarketingTagsBehavior extends Behavior
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        $table = $this->table();
        $table->belongsToMany('MarketingTags', [
            'className' => 'Marketing.MarketingTags',
            'joinTable' => $table->getTable() . '_tags',
            'foreignKey' => $config['foreignKey'],
            'targetForeignKey' => 'tag_id',
            'sort' => ['MarketingTags.name' => 'ASC'],
        ]);
    }

    /**
     * @param \Cake\Event\EventInterface $event Event.
     * @param \Cake\Datasource\EntityInterface $entity Campaign or subscriber.
     * @return bool|null
     */
    public function beforeSave(EventInterface $event, EntityInterface $entity): ?bool
    {
        if ($entity instanceof MarketingCampaign && $entity->crm_contacts) {
            if ($entity->isDirty('crm_contacts') || $entity->isDirty('tags')) {
                $entity->set('marketing_tags', []);
            }

            return null;
        }
        if (!$entity->isDirty('tags')) {
            return null;
        }
        $owner = $entity->get('owner_id');
        $names = Tags::toList($entity->get('tags'));
        /** @var \Marketing\Model\Table\MarketingTagsTable $table */
        $table = $this->table()->getAssociation('MarketingTags')->getTarget();
        $known = $names ? $table->find()->where(['owner_id' => $owner, 'name IN' => $names])
            ->all()->indexBy('name')->toArray() : [];
        $tags = [];
        foreach ($names as $name) {
            $tag = $known[$name] ?? $table->newEntity(['name' => $name]);
            if ($tag->getErrors()) {
                $entity->setError('tags', __d('marketing', 'Invalid tag name.'));

                return false;
            }
            if ($tag->isNew()) {
                $tag->owner_id = $owner;
            }
            $tags[] = $tag;
        }
        $entity->set('marketing_tags', $tags);

        return null;
    }
}
