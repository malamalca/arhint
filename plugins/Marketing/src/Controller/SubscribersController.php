<?php
declare(strict_types=1);

namespace Marketing\Controller;

use ArrayIterator;
use Cake\Datasource\Paging\PaginatedResultSet;
use Cake\Http\Response;
use Marketing\Filter\SubscribersFilter;
use Marketing\Model\Entity\MarketingSubscriber;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Subscribers: list with filters, edit, CSV import and import from Crm contacts.
 *
 * @property \Marketing\Model\Table\MarketingSubscribersTable $MarketingSubscribers
 */
class SubscribersController extends AppController
{
    /**
     * @var string|null
     */
    protected ?string $defaultTable = 'Marketing.MarketingSubscribers';

    /**
     * @return void
     */
    public function index(): void
    {
        $docFilter = new SubscribersFilter((string)$this->getRequest()->getQuery('q', ''));
        $params = $docFilter->query();
        $query = $this->MarketingSubscribers->find('tagged', tags: $params['tag'])
            ->contain(['MarketingTags'])
            ->where(['owner_id' => $this->ownerId()])
            ->where($params['conditions'])
            ->orderBy($params['order'] + ['id' => 'ASC']);

        $subscribers = $this->paginate($query);
        $tagCounts = $this->MarketingSubscribers->tagCounts($this->ownerId());
        $subscribedCount = $this->MarketingSubscribers->find()
            ->where(['owner_id' => $this->ownerId(), 'status' => MarketingSubscriber::SUBSCRIBED])
            ->count();
        $inactiveCount = $this->MarketingSubscribers->find()
            ->where(['owner_id' => $this->ownerId(), 'status !=' => MarketingSubscriber::SUBSCRIBED])
            ->count();

        $this->set(compact('subscribers', 'docFilter', 'tagCounts', 'subscribedCount', 'inactiveCount'));
    }

    /**
     * Read-only audience. The contact links lead back to CRM for editing.
     *
     * @return void
     */
    public function crm(): void
    {
        $rows = $this->MarketingSubscribers->crmRecipients($this->ownerId());
        $search = trim((string)$this->getRequest()->getQuery('q', ''));
        if ($search !== '') {
            $rows = array_filter($rows, fn($row) => mb_stripos($row['name'] . ' ' . $row['email'], $search) !== false);
        }
        $total = count($rows);
        // Page the normalized, deduplicated addresses, not raw CRM email rows.
        $limit = max(1, min(self::PAGE_SIZE, (int)$this->getRequest()->getQuery('limit', self::PAGE_SIZE)));
        $pages = max(1, (int)ceil($total / $limit));
        $page = max(1, min($pages, (int)$this->getRequest()->getQuery('page', 1)));
        $offset = ($page - 1) * $limit;
        $items = array_slice($rows, $offset, $limit);
        $contacts = new PaginatedResultSet(new ArrayIterator($items), [
            'count' => count($items), 'totalCount' => $total, 'perPage' => $limit,
            'limit' => $limit === self::PAGE_SIZE ? null : $limit,
            'currentPage' => $page, 'pageCount' => $pages, 'hasPrevPage' => $page > 1, 'hasNextPage' => $page < $pages,
            'start' => $total ? $offset + 1 : 0, 'end' => $offset + count($items),
        ]);
        $this->set(compact('contacts', 'search'));
    }

    /**
     * Campaign history includes archived campaigns and follows the subscriber across e-mail changes.
     *
     * @param string $id Subscriber id.
     * @return void
     */
    public function view(string $id): void
    {
        /** @var \Marketing\Model\Entity\MarketingSubscriber $subscriber */
        $subscriber = $this->MarketingSubscribers->find()
            ->contain(['MarketingTags'])
            ->where(['id' => $id, 'owner_id' => $this->ownerId()])
            ->firstOrFail();
        /** @var \Marketing\Model\Table\MarketingClicksTable $clicks */
        $clicks = $this->fetchTable('Marketing.MarketingClicks');
        /** @var \Marketing\Model\Table\MarketingMessagesTable $messageTable */
        $messageTable = $this->fetchTable('Marketing.MarketingMessages');
        $query = $messageTable->find()->where($messageTable->historyConditions($subscriber));
        $clicks->analyzeCampaigns(campaigns: (clone $query)
            ->innerJoinWith('Campaigns')->select(['MarketingMessages.campaign_id']));
        $query->select(['MarketingMessages.campaign_id', 'MarketingMessages.status', 'MarketingMessages.sent',
            'MarketingMessages.clicks', 'MarketingMessages.unsubscribed_at'])
            ->contain(['Campaigns' => ['fields' => ['id', 'name', 'track_clicks']]]);
        $unsubscribe = null;
        if ($subscriber->status === MarketingSubscriber::UNSUBSCRIBED) {
            $current = (clone $query)->where([
                'MarketingMessages.email' => $subscriber->email,
                'MarketingMessages.unsubscribed_at IS NOT' => null,
            ]);
            // A later manual unsubscribe must not be attributed to an earlier campaign.
            if ($subscriber->status_changed) {
                $current->where(['MarketingMessages.unsubscribed_at >=' => $subscriber->status_changed]);
            }
            $unsubscribe = $current->orderByDesc('MarketingMessages.unsubscribed_at')->first();
        }
        $query->orderBy([
            'MarketingMessages.created' => 'DESC', 'Campaigns.name' => 'ASC', 'MarketingMessages.id' => 'ASC',
        ]);
        $messages = $this->paginate($query, self::DETAIL_PAGINATION);
        $activity = $this->paginate($messageTable->activity($subscriber, $unsubscribe !== null), [
            'scope' => 'activity', 'sortableFields' => [],
        ] + self::DETAIL_PAGINATION);

        $this->set(compact('subscriber', 'messages', 'unsubscribe', 'activity'));
    }

    /**
     * Action on the subscribers selected in the list: delete or unsubscribe.
     *
     * An administrator never subscribes someone again from the list: consent comes from the subscriber.
     *
     * @return \Cake\Http\Response|null
     */
    public function bulk(): ?Response
    {
        $this->getRequest()->allowMethod(['post']);
        $ids = array_values(array_filter(array_map('strval', (array)$this->getRequest()->getData('ids'))));
        $action = (string)$this->getRequest()->getData('action');
        $done = $this->MarketingSubscribers->bulk($this->ownerId(), $ids, $action);
        $this->Flash->success(__d('marketing', '{0} subscribers changed.', $done));

        return $this->redirect(['action' => 'index', '?' => $this->getRequest()->getQuery()]);
    }

    /**
     * @param string|null $id Subscriber id.
     * @return \Cake\Http\Response|null
     */
    public function edit(?string $id = null): ?Response
    {
        $subscriber = $id
            ? $this->MarketingSubscribers->find()->contain(['MarketingTags'])
                ->where(['id' => $id, 'owner_id' => $this->ownerId()])->firstOrFail()
            : $this->MarketingSubscribers->newEmptyEntity();

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            $subscriber = $this->MarketingSubscribers->patchEntity($subscriber, $this->getRequest()->getData(), [
                'fields' => ['email', 'name', 'tags', 'status', 'notes', 'consent_source', 'consent_at'],
            ]);
            if ($subscriber->isNew()) {
                $subscriber->owner_id = $this->ownerId();
            }
            if ($this->MarketingSubscribers->save($subscriber)) {
                $this->Flash->success(__d('marketing', 'The subscriber has been saved.'));

                return $this->redirect(['action' => 'index']);
            }
            $this->Flash->error(__d('marketing', 'The subscriber could not be saved. Please, try again.'));
        }
        if ($subscriber instanceof MarketingSubscriber && !$subscriber->isDirty('tags')) {
            $subscriber->set('tags', implode(', ', $subscriber->tagList()));
        }
        $statuses = MarketingSubscriber::statuses();
        $tagCounts = $this->MarketingSubscribers->tagCounts($this->ownerId());

        $this->set(compact('subscriber', 'statuses', 'tagCounts'));

        return null;
    }

    /**
     * @param string $id Subscriber id.
     * @return \Cake\Http\Response|null
     */
    public function delete(string $id): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'delete']);
        $subscriber = $this->MarketingSubscribers->find()
            ->where(['id' => $id, 'owner_id' => $this->ownerId()])
            ->firstOrFail();
        if ($this->MarketingSubscribers->delete($subscriber)) {
            $this->Flash->success(__d('marketing', 'The subscriber has been deleted.'));
        } else {
            $this->Flash->error(__d('marketing', 'The subscriber could not be deleted.'));
        }

        return $this->redirect(['action' => 'index']);
    }

    /**
     * Import from CSV (file or pasted text) or from the e-mails of Crm contacts.
     *
     * @return \Cake\Http\Response|null
     */
    public function import(): ?Response
    {
        if ($this->getRequest()->is(['post', 'put'])) {
            $source = (string)$this->getRequest()->getData('source');
            $tags = (string)$this->getRequest()->getData('tags');

            if ($source === 'crm') {
                $rows = $this->MarketingSubscribers->crmRows(
                    $this->ownerId(),
                    null,
                    (string)$this->getRequest()->getData('kind'),
                );
            } else {
                $text = (string)$this->getRequest()->getData('csv');
                $file = $this->getRequest()->getData('file');
                if ($file instanceof UploadedFileInterface && $file->getError() === UPLOAD_ERR_OK) {
                    $text = (string)$file->getStream();
                }
                if (!mb_check_encoding($text, 'UTF-8')) {
                    $text = (string)mb_convert_encoding($text, 'UTF-8', 'Windows-1250');
                }
                $rows = $this->MarketingSubscribers::parseCsv($text);
            }

            $consent = [
                'consent_source' => $this->getRequest()->getData('consent_source'),
                'consent_at' => $this->getRequest()->getData('consent_at'),
            ];
            $check = $this->MarketingSubscribers->patchEntity($this->MarketingSubscribers->newEmptyEntity(), $consent);
            if ($check->getError('consent_source') || $check->getError('consent_at')) {
                $this->Flash->error(__d('marketing', 'Enter a consent source and date together or leave both empty.'));

                return null;
            }
            $result = $this->MarketingSubscribers->import($this->ownerId(), $rows, $tags, $consent);
            $this->Flash->success(__d(
                'marketing',
                'Import: {0} added, {1} updated, {2} invalid.',
                $result['added'],
                $result['updated'],
                count($result['invalid']),
            ));
            if ($result['invalid']) {
                $this->Flash->error(__d(
                    'marketing',
                    'Invalid addresses: {0}',
                    implode(', ', array_slice($result['invalid'], 0, 30)),
                ));
            }

            return $this->redirect(['action' => 'index']);
        }

        return null;
    }
}
