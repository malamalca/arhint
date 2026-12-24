<?php
declare(strict_types=1);

namespace Marketing\Model\Table;

use ArrayObject;
use Cake\Event\EventInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;
use Marketing\Model\Entity\MarketingCampaign;
use Marketing\Model\Entity\MarketingTag;

/**
 * @method \Marketing\Model\Entity\MarketingTag newEmptyEntity()
 * @method \Marketing\Model\Entity\MarketingTag newEntity(array $data, array $options = [])
 * @method \Marketing\Model\Entity\MarketingTag patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class MarketingTagsTable extends Table
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('marketing_tags');
        $this->setDisplayField('name');
        $this->addBehavior('Timestamp');
    }

    /**
     * @param \Cake\Event\EventInterface $event Event.
     * @param \ArrayObject<string, mixed> $data Data.
     * @return void
     */
    public function beforeMarshal(EventInterface $event, ArrayObject $data): void
    {
        if (isset($data['name']) && is_string($data['name'])) {
            $data['name'] = mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $data['name'])));
        }
    }

    /**
     * @inheritDoc
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator->requirePresence('name', 'create')->notEmptyString('name')
            ->maxLength('name', 700)->regex('name', '/^[^,;]+$/u');
        $validator->notEmptyString('color')->regex('color', '/^#[a-fA-F0-9]{6}$/D');

        return $validator;
    }

    /**
     * @inheritDoc
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add(
            $rules->isUnique(['owner_id', 'name'], __d('marketing', 'This tag already exists.')),
            'uniqueTag',
            ['errorField' => 'name'],
        );
        $rules->addDelete(function (MarketingTag $tag): bool {
            foreach (['marketing_subscribers_tags', 'marketing_campaigns_tags'] as $table) {
                if (
                    $this->getConnection()->selectQuery()->select('tag_id')->from($table)
                    ->where(['tag_id' => $tag->id])->limit(1)->execute()->fetch()
                ) {
                    return false;
                }
            }

            return true;
        }, 'inUse', ['errorField' => 'id', 'message' => __d('marketing', 'This tag is still in use.')]);

        return $rules;
    }

    /**
     * Only tracked links increment message clicks. Unsubscribes and test clicks do not.
     *
     * @param \Marketing\Model\Entity\MarketingTag $tag New tag.
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign owned by the current company.
     * @return int|false Number tagged, or false if no tag was created.
     */
    public function createForClickers(MarketingTag $tag, MarketingCampaign $campaign): int|false
    {
        if ($campaign->crm_contacts) {
            $tag->setError('name', __d('marketing', 'Manage these contacts in CRM.'));

            return false;
        }
        $db = $this->getConnection();

        return $db->transactional(function () use ($db, $tag, $campaign): int|false {
            $tag->owner_id = $campaign->owner_id;
            $tag->color = MarketingTag::DEFAULT_COLOR;
            if (!$tag->isNew() || !$this->save($tag)) {
                return false;
            }

            $count = $db->execute(
                'INSERT INTO marketing_subscribers_tags (subscriber_id, tag_id)
                 SELECT DISTINCT s.id, :tag
                 FROM marketing_messages m
                 INNER JOIN marketing_subscribers s ON s.id = m.subscriber_id
                 WHERE m.campaign_id = :campaign AND m.clicks > 0 AND s.owner_id = :owner',
                ['tag' => $tag->id, 'campaign' => $campaign->id, 'owner' => $campaign->owner_id],
            )->rowCount();
            if (!$count) {
                $tag->setError('name', __d('marketing', 'No subscribers found.'));

                return false;
            }

            return $count;
        });
    }

    /**
     * Include unused tags and retain zero counts when filtering by status.
     *
     * @param string $ownerId Company.
     * @param string|null $status Subscriber status.
     * @param string $search Optional name fragment.
     * @param string|null $id Optional tag ID.
     * @return array<array{id: string, name: string, color: string, subscribers: int, campaigns: int}>
     */
    public function catalog(
        string $ownerId,
        ?string $status = null,
        string $search = '',
        ?string $id = null,
    ): array {
        $items = [];
        foreach ($this->catalogQuery($ownerId, $status, $search, $id) as $row) {
            $items[] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'color' => $row['color'],
                'subscribers' => (int)$row['subscribers'],
                'campaigns' => (int)$row['campaigns'],
            ];
        }

        return $items;
    }

    /**
     * @param string $ownerId Company.
     * @param string|null $status Subscriber status.
     * @param string $search Optional name fragment.
     * @param string|null $id Optional tag ID.
     * @return \Cake\ORM\Query\SelectQuery
     */
    public function catalogQuery(
        string $ownerId,
        ?string $status = null,
        string $search = '',
        ?string $id = null,
    ): SelectQuery {
        $db = $this->getConnection();
        $subscribers = $db->selectQuery()->select(['COUNT(*)'])->from(['st' => 'marketing_subscribers_tags'])
            ->innerJoin(['s' => 'marketing_subscribers'], 's.id = st.subscriber_id')
            ->where(['s.owner_id' => $ownerId])->where('st.tag_id = MarketingTags.id');
        if ($status !== null) {
            $subscribers->where(['s.status' => $status]);
        }
        $campaigns = $db->selectQuery()->select(['COUNT(*)'])->from(['ct' => 'marketing_campaigns_tags'])
            ->innerJoin(['c' => 'marketing_campaigns'], 'c.id = ct.campaign_id')
            ->where(['c.owner_id' => $ownerId])->where('ct.tag_id = MarketingTags.id');
        $query = $this->find()
            ->select(['id', 'name', 'color', 'subscribers' => $subscribers, 'campaigns' => $campaigns])
            ->where(['owner_id' => $ownerId])
            ->orderBy(['name' => 'ASC'])->disableHydration();
        if ($id !== null) {
            $query->where(['id' => $id]);
        }
        if ($search !== '') {
            $query->where(['name LIKE' => '%' . addcslashes(mb_strtolower($search), '%_\\') . '%']);
        }

        return $query;
    }
}
