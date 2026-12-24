<?php
declare(strict_types=1);

namespace Marketing\Model\Table;

use ArrayObject;
use Cake\Database\Query\SelectQuery as DatabaseQuery;
use Cake\Event\EventInterface;
use Cake\I18n\DateTime;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Cake\Validation\Validation;
use Cake\Validation\Validator;
use LogicException;
use Marketing\Lib\Tags;
use Marketing\Model\Entity\MarketingCampaign;
use Marketing\Model\Entity\MarketingSubscriber;

/**
 * @method \Marketing\Model\Entity\MarketingSubscriber newEmptyEntity()
 * @method \Marketing\Model\Entity\MarketingSubscriber newEntity(array $data, array $options = [])
 * @method \Marketing\Model\Entity\MarketingSubscriber patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class MarketingSubscribersTable extends Table
{
    /**
     * @param array<string, mixed> $config Config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('marketing_subscribers');
        $this->setDisplayField('email');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
        $this->addBehavior('Marketing.MarketingTags', ['foreignKey' => 'subscriber_id']);
    }

    /**
     * E-mail in lower case without spaces; normalize tag input.
     *
     * @param \Cake\Event\EventInterface $event Event.
     * @param \ArrayObject<string, mixed> $data Data.
     * @param \ArrayObject<string, mixed> $options Options.
     * @return void
     */
    public function beforeMarshal(EventInterface $event, ArrayObject $data, ArrayObject $options): void
    {
        if (isset($data['email']) && is_string($data['email'])) {
            $data['email'] = mb_strtolower(trim($data['email']));
        }
        if (isset($data['consent_source'])) {
            $data['consent_source'] = trim((string)$data['consent_source']);
        }
        foreach (['consent_at', 'consent_source'] as $field) {
            if (($data[$field] ?? null) === '') {
                $data[$field] = null;
            }
        }
        if (array_key_exists('consent_source', (array)$data) || array_key_exists('consent_at', (array)$data)) {
            $data['consent_source'] ??= null;
            $data['consent_at'] ??= null;
        }
        if (array_key_exists('tags', (array)$data)) {
            $data['tags'] = implode(', ', Tags::toList($data['tags']));
        }
    }

    /**
     * A changed status remembers when it changed.
     *
     * @param \Cake\Event\EventInterface $event Event.
     * @param \Marketing\Model\Entity\MarketingSubscriber $entity Subscriber.
     * @return void
     */
    public function beforeSave(EventInterface $event, MarketingSubscriber $entity): void
    {
        if (!$entity->isNew() && $entity->isDirty('email') && !$entity->isDirty('consent_at')) {
            $entity->consent_source = null;
            $entity->consent_at = null;
        }
        if ($entity->isDirty('status') && !$entity->isDirty('status_changed')) {
            $entity->status_changed = DateTime::now();
        }
    }

    /**
     * @param \Cake\Validation\Validator $validator Validator.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->requirePresence('email', 'create')
            ->notEmptyString('email')
            ->email('email', false, __d('marketing', 'Enter a valid e-mail address.'))
            ->maxLength('email', 200);
        $validator->allowEmptyString('name')->maxLength('name', 200);
        $validator->allowEmptyString('consent_source', when: fn($context) => empty($context['data']['consent_at']))
            ->maxLength('consent_source', 200);
        $validator->allowEmptyDateTime('consent_at', when: fn($context) => empty($context['data']['consent_source']))
            ->dateTime('consent_at');
        $validator->inList('status', array_keys(MarketingSubscriber::statuses()));

        return $validator;
    }

    /**
     * @param \Cake\ORM\RulesChecker $rules Rules.
     * @return \Cake\ORM\RulesChecker
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->isUnique(
            ['owner_id', 'email'],
            __d('marketing', 'This e-mail address is already a subscriber.'),
        ), 'uniqueEmail', ['errorField' => 'email']);

        return $rules;
    }

    /**
     * @param \Cake\ORM\Query\SelectQuery $query Query.
     * @param array<string>|string|null $tags Tag names.
     * @param string $mode any, all or none.
     * @return \Cake\ORM\Query\SelectQuery
     */
    public function findTagged(SelectQuery $query, array|string|null $tags = null, string $mode = 'any'): SelectQuery
    {
        $names = Tags::toList($tags);
        if (!$names) {
            return $query;
        }
        $ids = $this->getConnection()->selectQuery()->select(['t.id'])->from(['t' => 'marketing_tags'])
            ->where('t.owner_id = ' . $this->aliasField('owner_id'))->where(['t.name IN' => $names]);

        return $this->matchTags($query, $ids, count($names), $mode);
    }

    /**
     * Read the current CRM group without importing contacts or changing subscription status.
     * A primary address may already have a Marketing history, including an opt-out.
     *
     * @param string $ownerId Company.
     * @return array<array{email: string, name: string|null, contact_id: string, subscriber_id: string|null}>
     */
    public function crmRecipients(string $ownerId): array
    {
        $recipients = [];
        foreach (array_chunk($this->crmRows($ownerId, null, 'T'), 500) as $contacts) {
            $subscribers = $this->find()->select(['id', 'email', 'status'])
                ->where(['owner_id' => $ownerId, 'email IN' => array_column($contacts, 'email')])
                ->disableHydration()->all()->indexBy(fn($row) => mb_strtolower(trim($row['email'])))->toArray();
            foreach ($contacts as $row) {
                $email = $row['email'];
                $subscriber = $subscribers[$email] ?? null;
                if ($subscriber && $subscriber['status'] !== MarketingSubscriber::SUBSCRIBED) {
                    continue;
                }
                if (mb_strlen($email) > 200 || !Validation::email($email)) {
                    continue;
                }
                $recipients[$email] = [
                    'subscriber_id' => $subscriber['id'] ?? null,
                    'contact_id' => $row['contact_id'],
                    'email' => $email,
                    'name' => $row['name'] === null ? null : mb_substr($row['name'], 0, 200),
                ];
            }
        }
        ksort($recipients);

        return array_values($recipients);
    }

    /**
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign.
     * @return int
     */
    public function recipientCount(MarketingCampaign $campaign): int
    {
        return $campaign->crm_contacts
            ? count($this->crmRecipients($campaign->owner_id))
            : $this->subscribedRecipients($campaign)->count();
    }

    /**
     * The preview and the queue use the same audience. Only the queue excludes existing messages.
     *
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign.
     * @param int|null $limit Page size, null for all.
     * @param int $offset First row.
     * @param bool $unqueued Skip previously queued addresses.
     * @return iterable<array<string, string|null>>
     */
    public function recipientRows(
        MarketingCampaign $campaign,
        ?int $limit = null,
        int $offset = 0,
        bool $unqueued = false,
    ): iterable {
        $messages = $unqueued ? TableRegistry::getTableLocator()->get('Marketing.MarketingMessages')->find()
            ->where(['campaign_id' => $campaign->id]) : null;
        if ($campaign->crm_contacts) {
            $rows = $this->crmRecipients($campaign->owner_id);
            if ($messages) {
                $queued = array_flip($messages->select(['email'])->all()->extract('email')->toList());
                $rows = array_filter($rows, fn($row) => !isset($queued[$row['email']]));
            }

            return array_slice($rows, $offset, $limit);
        }
        $query = $this->subscribedRecipients($campaign)
            ->select(['subscriber_id' => 'id', 'email', 'name'])
            ->orderBy(['email' => 'ASC'])->disableHydration();
        if ($messages) {
            $already = $messages->select(['subscriber_id'])->where(['subscriber_id IS NOT' => null]);
            $query->where(['id NOT IN' => $already]);
        }
        if ($limit !== null) {
            $query->limit($limit)->offset($offset);
        }

        return $query->all();
    }

    /**
     * Use the same tag IDs for all previews, counters and delivery, even after a rename.
     *
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign with MarketingTags loaded.
     * @return \Cake\ORM\Query\SelectQuery
     */
    private function subscribedRecipients(MarketingCampaign $campaign): SelectQuery
    {
        if (!isset($campaign->marketing_tags)) {
            throw new LogicException('Load MarketingTags before selecting recipients.');
        }
        $query = $this->find()->where(['owner_id' => $campaign->owner_id, 'status' => MarketingSubscriber::SUBSCRIBED]);
        $ids = array_column($campaign->marketing_tags, 'id');

        return $ids ? $this->matchTags($query, $ids, count($ids), $campaign->tag_match) : $query;
    }

    /**
     * The composite primary key counts each tag once. A semi-join returns each subscriber once.
     *
     * @param \Cake\ORM\Query\SelectQuery $query Query.
     * @param \Cake\Database\Query\SelectQuery|array<string> $ids Tag IDs.
     * @param int $count Number of requested tags.
     * @param string $mode Match mode.
     * @return \Cake\ORM\Query\SelectQuery
     */
    private function matchTags(
        SelectQuery $query,
        array|DatabaseQuery $ids,
        int $count,
        string $mode,
    ): SelectQuery {
        $links = $this->getConnection()->selectQuery()->select(['subscriber_id'])->from('marketing_subscribers_tags')
            ->where(['tag_id IN' => $ids]);
        if ($mode === 'all') {
            $links->groupBy('subscriber_id')->having(['COUNT(*) =' => $count], ['COUNT(*)' => 'integer']);
        }
        $operator = $mode === 'none' ? ' NOT IN' : ' IN';

        return $query->where([$this->aliasField('id') . $operator => $links]);
    }

    /**
     * @param string $ownerId Owner.
     * @param string|null $status Optional status filter.
     * @return array<string, int>
     */
    public function tagCounts(string $ownerId, ?string $status = null): array
    {
        /** @var \Marketing\Model\Table\MarketingTagsTable $tags */
        $tags = $this->getAssociation('MarketingTags')->getTarget();

        return array_column($tags->catalog($ownerId, $status), 'subscribers', 'name');
    }

    /**
     * Primary e-mail of every contact of the owner in Crm.
     *
     * @param string $ownerId Company.
     * @param array<string>|null $contactIds Selected contacts or null for all.
     * @param string $kind T: persons, C: companies, empty: all.
     * @return array<array{email: string, name: string|null, contact_id: string}>
     */
    public function crmRows(string $ownerId, ?array $contactIds, string $kind = ''): array
    {
        $query = TableRegistry::getTableLocator()->get('Crm.ContactsEmails')->find()
            ->select(['email' => 'ContactsEmails.email', 'name' => 'Contacts.title', 'contact_id' => 'Contacts.id'])
            ->innerJoinWith('Contacts')
            ->where([
                'Contacts.owner_id' => $ownerId,
                'ContactsEmails.primary' => true,
                'ContactsEmails.email IS NOT' => null,
                'ContactsEmails.email !=' => '',
            ])
            ->orderBy(['Contacts.id' => 'ASC', 'ContactsEmails.id' => 'ASC'])
            ->disableHydration();
        if ($contactIds !== null) {
            $query->where(['Contacts.id IN' => $contactIds]);
        }
        if (in_array($kind, ['T', 'C'], true)) {
            $query->where(['Contacts.kind' => $kind]);
        }

        $rows = [];
        $contacts = [];
        foreach ($query->all() as $row) {
            $email = mb_strtolower(trim((string)$row['email']));
            if ($email !== '' && !isset($contacts[$row['contact_id']]) && !isset($rows[$email])) {
                $contacts[$row['contact_id']] = true;
                $rows[$email] = ['email' => $email, 'name' => $row['name'], 'contact_id' => $row['contact_id']];
            }
        }

        return array_values($rows);
    }

    /**
     * CRM recipients have no Marketing record until an address needs to be suppressed.
     * A complaint outranks a bounce and an unsubscribe does not undo either.
     *
     * @param string $ownerId Company.
     * @param string $email Normalized address.
     * @param string $status Inactive status.
     * @param string $reason Source of the change.
     * @param bool $crm Whether the address was targeted by a CRM campaign.
     * @return bool Whether the status changed.
     */
    public function suppress(string $ownerId, string $email, string $status, string $reason, bool $crm): bool
    {
        /** @var \Marketing\Model\Entity\MarketingSubscriber|null $subscriber */
        $subscriber = $this->find()->where(['owner_id' => $ownerId, 'email' => $email])
            ->epilog('FOR UPDATE')->first();
        if (!$subscriber) {
            if (!$crm) {
                return false;
            }
            $subscriber = $this->newEntity(['email' => $email]);
            $subscriber->owner_id = $ownerId;
        } elseif (
            $subscriber->status === $status || $subscriber->status === MarketingSubscriber::COMPLAINED ||
            ($status === MarketingSubscriber::UNSUBSCRIBED && $subscriber->status !== MarketingSubscriber::SUBSCRIBED)
        ) {
            return false;
        }
        $subscriber->patch([
            'status' => $status,
            'status_changed' => DateTime::now(),
            'status_reason' => mb_substr($reason, 0, 500),
        ]);
        $this->saveOrFail($subscriber);

        return true;
    }

    /**
     * @param string $ownerId Company.
     * @param array<string> $ids Selected subscribers.
     * @param string $action Delete or unsubscribe.
     * @return int Number of rows changed.
     */
    public function bulk(string $ownerId, array $ids, string $action): int
    {
        $done = 0;
        if ($ids !== []) {
            $conditions = ['owner_id' => $ownerId, 'id IN' => $ids];
            $done = match ($action) {
                'delete' => $this->deleteAll($conditions),
                'unsubscribe' => $this->updateAll(
                    [
                        'status' => MarketingSubscriber::UNSUBSCRIBED,
                        'status_changed' => DateTime::now(),
                        'status_reason' => 'admin',
                    ],
                    $conditions + ['status' => MarketingSubscriber::SUBSCRIBED],
                ),
                default => 0,
            };
        }

        return $done;
    }

    /**
     * Adds or updates subscribers from rows of e-mail, name and tags.
     *
     * An existing subscriber gets the new tags added and an empty name filled; their status stays as it is, so
     * an import never subscribes again someone who has unsubscribed.
     *
     * @param string $ownerId Owner.
     * @param iterable<array{email: string, name?: string|null, tags?: string|null, contact_id?: string|null}> $rows Rows.
     * @param string|null $extraTags Tags added to every row.
     * @param array<string, mixed> $consent Explicit consent details for new records only.
     * @return array{added: int, updated: int, invalid: array<string>}
     */
    public function import(
        string $ownerId,
        iterable $rows,
        ?string $extraTags = null,
        array $consent = [],
    ): array {
        $result = ['added' => 0, 'updated' => 0, 'invalid' => []];
        foreach ($rows as $row) {
            $email = mb_strtolower(trim((string)($row['email'] ?? '')));
            if ($email === '') {
                continue;
            }
            $tags = Tags::toList(array_merge(
                Tags::toList($row['tags'] ?? null),
                Tags::toList($extraTags),
            ));
            /** @var \Marketing\Model\Entity\MarketingSubscriber|null $subscriber */
            $subscriber = $this->find()->contain(['MarketingTags'])
                ->where(['owner_id' => $ownerId, 'email' => $email])->first();
            if ($subscriber) {
                $data = [];
                if (array_diff($tags, $subscriber->tagList())) {
                    $data['tags'] = array_merge($subscriber->tagList(), $tags);
                }
                if (empty($subscriber->name) && !empty($row['name'])) {
                    $data['name'] = $row['name'];
                }
                if (empty($subscriber->contact_id) && !empty($row['contact_id'])) {
                    $data['contact_id'] = $row['contact_id'];
                }
                $subscriber = $this->patchEntity($subscriber, $data);
                if ($subscriber->isDirty() && $this->save($subscriber)) {
                    $result['updated']++;
                }
                continue;
            }
            $subscriber = $this->newEntity([
                'email' => $email,
                'name' => $row['name'] ?? null,
                'tags' => $tags,
                'contact_id' => $row['contact_id'] ?? null,
                'consent_source' => $consent['consent_source'] ?? null,
                'consent_at' => $consent['consent_at'] ?? null,
            ]);
            $subscriber->owner_id = $ownerId;
            if ($this->save($subscriber)) {
                $result['added']++;
            } else {
                $result['invalid'][] = $email;
            }
        }

        return $result;
    }

    /**
     * Rows from CSV text: e-mail, name, tags separated by ";", "," or a tab; a header line is skipped.
     *
     * @param string $text CSV.
     * @return array<array{email: string, name: string|null, tags: string|null}>
     */
    public static function parseCsv(string $text): array
    {
        $text = (string)preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $first = '';
        foreach ($lines as $line) {
            if (trim($line) !== '') {
                $first = $line;
                break;
            }
        }
        $delimiter = ';';
        foreach (["\t", ';', ','] as $candidate) {
            if (str_contains($first, $candidate)) {
                $delimiter = $candidate;
                break;
            }
        }

        $rows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = array_map(fn($cell) => trim((string)$cell), str_getcsv($line, $delimiter, '"', '\\'));
            $email = (string)($cells[0] ?? '');
            if (!str_contains($email, '@')) {
                continue;
            }
            $rows[] = [
                'email' => $email,
                'name' => ($cells[1] ?? '') !== '' ? $cells[1] : null,
                // With "," as the delimiter, every cell after the name is a tag.
                'tags' => count($cells) > 2 ? implode(',', array_slice($cells, 2)) : null,
            ];
        }

        return $rows;
    }
}
