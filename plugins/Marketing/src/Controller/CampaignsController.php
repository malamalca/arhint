<?php
declare(strict_types=1);

namespace Marketing\Controller;

use Cake\Core\Configure;
use Cake\Http\Response;
use Cake\I18n\DateTime;
use Marketing\Filter\CampaignsFilter;
use Marketing\Lib\CampaignRenderer;
use Marketing\Lib\CampaignSender;
use Marketing\Lib\Sender\SendException;
use Marketing\Model\Entity\MarketingCampaign;
use Marketing\Model\Entity\MarketingMessage;

/**
 * Campaigns: edit, test, start, pause, resume, cancel, and their statistics.
 *
 * @property \Marketing\Model\Table\MarketingCampaignsTable $MarketingCampaigns
 */
class CampaignsController extends AppController
{
    /**
     * @var string|null
     */
    protected ?string $defaultTable = 'Marketing.MarketingCampaigns';

    /**
     * @return void
     */
    public function index(): void
    {
        $archive = $this->getRequest()->getQuery('archive') === '1';
        $docFilter = new CampaignsFilter((string)$this->getRequest()->getQuery('q', ''));
        $params = $docFilter->query();
        $scope = [
            'MarketingCampaigns.owner_id' => $this->ownerId(),
            $archive ? 'MarketingCampaigns.archived IS NOT' : 'MarketingCampaigns.archived IS' => null,
        ];
        $query = $this->MarketingCampaigns->find()
            ->where($scope)
            ->where($params['conditions'])
            ->orderBy($params['order']);
        $campaigns = $this->paginate($query, ['limit' => 30]);

        $counts = [];
        foreach ($campaigns as $campaign) {
            $counts[$campaign->id] = $this->MarketingCampaigns->Messages->statusCounts($campaign->id);
        }
        $activeCount = $this->MarketingCampaigns->find()
            ->where($scope + ['MarketingCampaigns.status IN' => CampaignsFilter::ACTIVE])
            ->count();
        $finishedCount = $this->MarketingCampaigns->find()
            ->where($scope + ['MarketingCampaigns.status IN' => CampaignsFilter::FINISHED])
            ->count();

        $this->set(compact('campaigns', 'counts', 'archive', 'docFilter', 'activeCount', 'finishedCount'));
    }

    /**
     * @param string $id Campaign id.
     * @return void
     */
    public function view(string $id): void
    {
        $ajax = $this->getRequest()->is('ajax');
        $campaign = $this->campaign($id, $ajax ? [] : ['Templates', 'Providers']);
        $email = $this->getRequest()->getQuery('email');
        $email = is_string($email) ? trim($email) : '';
        $problems = $this->MarketingCampaigns->Messages->find()
            ->select(['Messages.email', 'Messages.status', 'Messages.error', 'Messages.subscriber_id'])
            // Older webhooks only recorded the reason on the subscriber.
            ->contain(['Subscribers' => [
                'fields' => ['id', 'status_reason'],
                'conditions' => [
                    'Subscribers.owner_id' => $this->ownerId(),
                    'Subscribers.email = Messages.email',
                    'Subscribers.status = Messages.status',
                    'Subscribers.status IN' => [MarketingMessage::BOUNCED, MarketingMessage::COMPLAINED],
                ],
            ]])
            ->where([
                'Messages.campaign_id' => $campaign->id,
                'Messages.status IN' => [MarketingMessage::FAILED, MarketingMessage::BOUNCED,
                    MarketingMessage::COMPLAINED, MarketingMessage::UNKNOWN],
            ])
            ->orderBy(['Messages.modified' => 'DESC', 'Messages.id' => 'ASC']);
        if ($email !== '') {
            $problems->where(['Messages.email LIKE' => '%' . addcslashes($email, '%_\\') . '%']);
        }
        $errors = $this->paginate($problems, ['limit' => 10, 'maxLimit' => 10]);
        $this->set(compact('campaign', 'errors', 'email'));
        if ($ajax) {
            $this->viewBuilder()->disableAutoLayout()->setTemplatePath('element')->setTemplate('delivery_problems');

            return;
        }

        $this->refreshClicks($campaign->id);
        $counts = $this->MarketingCampaigns->Messages->statusCounts($campaign->id);
        $links = $this->MarketingCampaigns->Links->find()
            ->where(['campaign_id' => $campaign->id])
            ->orderBy(['position' => 'ASC'])
            ->all();
        $clickers = $this->MarketingCampaigns->Messages->find()
            ->where(['campaign_id' => $campaign->id, 'clicks >' => 0])
            ->count();
        $recipients = $campaign->isEditable() ? $this->recipientCount($campaign) : null;

        $this->set(compact('counts', 'links', 'clickers', 'recipients'));
    }

    /**
     * @param string $id Campaign id.
     * @param string $linkId Tracked link id.
     * @return void
     */
    public function clickers(string $id, string $linkId): void
    {
        $campaign = $this->campaign($id);
        $link = $this->MarketingCampaigns->Links->find()
            ->where(['campaign_id' => $campaign->id, 'id' => $linkId])
            ->firstOrFail();
        $this->refreshClicks($campaign->id);
        $bots = $this->getRequest()->getQuery('bots') === '1';
        $clicked = $this->fetchTable('Marketing.MarketingClicks')->find()
            ->select(['message_id'])
            ->where(['campaign_id' => $campaign->id, 'link_id' => $link->id, 'is_bot' => $bots]);
        $messages = $this->MarketingCampaigns->Messages->find()
            ->select(['subscriber_id'])
            ->where(['campaign_id' => $campaign->id, 'id IN' => $clicked]);
        $query = $this->MarketingCampaigns->Messages->Subscribers->find()
            ->select(['id', 'email', 'name'])
            ->where(['owner_id' => $this->ownerId(), 'id IN' => $messages])
            ->orderBy(['email' => 'ASC', 'id' => 'ASC']);
        $subscribers = $this->paginate($query, ['limit' => 50]);

        $this->set(compact('campaign', 'link', 'subscribers', 'bots'));
    }

    /**
     * @param string $id Campaign id.
     * @return void
     */
    private function refreshClicks(string $id): void
    {
        /** @var \Marketing\Model\Table\MarketingClicksTable $clicks */
        $clicks = $this->fetchTable('Marketing.MarketingClicks');
        $clicks->analyze($id);
    }

    /**
     * @param string|null $id Campaign id.
     * @return \Cake\Http\Response|null
     */
    public function edit(?string $id = null): ?Response
    {
        if ($id) {
            $campaign = $this->campaign($id);
            if (!$campaign->isEditable()) {
                $this->Flash->error(__d('marketing', 'A campaign that has started cannot be changed.'));

                return $this->redirect(['action' => 'view', $id]);
            }
        } else {
            $campaign = $this->MarketingCampaigns->newEntity([
                'from_email' => Configure::read('App.fromEmail.from'),
                'from_name' => Configure::read('App.fromEmail.name'),
                'track_clicks' => true,
            ], ['validate' => false]);
        }

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            $campaign = $this->MarketingCampaigns->patchEntity($campaign, $this->getRequest()->getData(), [
                'fields' => [
                    'name', 'subject', 'from_name', 'from_email', 'reply_to', 'template_id', 'provider_id',
                    'tags', 'tag_match', 'track_clicks', 'content', 'scheduled',
                ],
            ]);
            if ($campaign->isNew()) {
                $campaign->owner_id = $this->ownerId();
                $campaign->set('status', MarketingCampaign::DRAFT);
            }
            $this->checkOwned($campaign);
            if (!$campaign->getErrors() && $this->MarketingCampaigns->save($campaign)) {
                $this->Flash->success(__d('marketing', 'The campaign has been saved.'));

                return $this->redirect(['action' => 'view', $campaign->id]);
            }
            $this->Flash->error(__d('marketing', 'The campaign could not be saved. Please, try again.'));
        }

        if (!$campaign->isDirty('tags')) {
            $campaign->set('tags', implode(', ', $campaign->tagList()));
        }
        $templates = $this->MarketingCampaigns->Templates->find('list')
            ->where(['owner_id' => $this->ownerId()])
            ->orderBy(['title' => 'ASC'])
            ->toArray();
        $activeProviders = $this->MarketingCampaigns->Providers->find()
            ->select(['id', 'title', 'is_default'])
            ->where(['owner_id' => $this->ownerId(), 'active' => true])
            ->orderBy(['title' => 'ASC'])
            ->all();
        $providers = $activeProviders->count() === 1 && $activeProviders->first()->is_default
            ? []
            : $activeProviders->combine('id', 'title')->toArray();
        /** @var \Marketing\Model\Table\MarketingSubscribersTable $Subscribers */
        $Subscribers = $this->fetchTable('Marketing.MarketingSubscribers');
        $tagCounts = $Subscribers->tagCounts($this->ownerId());

        $this->set(compact('campaign', 'templates', 'providers', 'tagCounts'));

        return null;
    }

    /**
     * Template and provider must belong to the same company.
     *
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign.
     * @return void
     */
    private function checkOwned(MarketingCampaign $campaign): void
    {
        $tables = [
            'template_id' => $this->MarketingCampaigns->Templates,
            'provider_id' => $this->MarketingCampaigns->Providers,
        ];
        foreach ($tables as $field => $table) {
            $value = $campaign->get($field);
            if ($value && !$table->exists(['id' => $value, 'owner_id' => $this->ownerId()])) {
                $campaign->setError($field, __d('marketing', 'Choose from the list.'));
            }
        }
    }

    /**
     * Campaign e-mail as a recipient would see it, without tracking.
     *
     * @param string $id Campaign id.
     * @return \Cake\Http\Response
     */
    public function preview(string $id): Response
    {
        $campaign = $this->campaign($id, ['Templates']);
        $html = (new CampaignRenderer($campaign, $campaign->template))
            ->render(['email' => 'janez@example.com', 'name' => 'Janez Novak'], '#')['html'];

        return $this->getResponse()->withType('html')->withStringBody($html)
            ->withHeader('Content-Security-Policy', "script-src 'none'");
    }

    /**
     * Shows the test form and sends a test to one address on submission.
     *
     * @param string $id Campaign id.
     * @return \Cake\Http\Response|null
     */
    public function test(string $id): ?Response
    {
        $this->getRequest()->allowMethod(['get', 'post', 'put']);
        if ($this->getRequest()->is('get')) {
            $this->set('campaign', $this->campaign($id));
            $this->viewBuilder()->setTemplate('send_test');

            return null;
        }

        $campaign = $this->campaign($id, ['Templates', 'Providers']);
        $email = trim((string)$this->getRequest()->getData('email'));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->Flash->error(__d('marketing', 'Enter a valid e-mail address.'));

            return $this->redirect(['action' => 'view', $id]);
        }
        try {
            (new CampaignSender())->sendTest($campaign, $email);
            $this->Flash->success(__d('marketing', 'A test has been sent to {0}.', $email));
        } catch (SendException $e) {
            $this->Flash->error(__d('marketing', 'The test could not be sent: {0}', $e->getMessage()));
        }

        return $this->redirect(['action' => 'view', $id]);
    }

    /**
     * Create a new tag for the campaign's clickers from the dialog.
     *
     * @param string $id Campaign id.
     * @return \Cake\Http\Response|null
     */
    public function tagClickers(string $id): ?Response
    {
        $this->getRequest()->allowMethod(['get', 'post']);
        $campaign = $this->campaign($id);
        /** @var \Marketing\Model\Table\MarketingTagsTable $tags */
        $tags = $this->fetchTable('Marketing.MarketingTags');
        $tag = $tags->newEmptyEntity();
        if ($this->getRequest()->is('post')) {
            $this->refreshClicks($campaign->id);
            $tag = $tags->patchEntity($tag, $this->getRequest()->getData(), ['fields' => ['name']]);
            $count = $tags->createForClickers($tag, $campaign);
            if ($count !== false) {
                $this->Flash->success(__d('marketing', 'Subscribers added to the new tag: {0}.', $count));
                if ($this->getRequest()->is('ajax')) {
                    return $this->getResponse()->withType('json')
                        ->withStringBody((string)json_encode(['count' => $count]));
                }

                return $this->redirect(['action' => 'view', $id]);
            }
        }
        $this->set(compact('campaign', 'tag'));

        return null;
    }

    /**
     * Starts sending now, or schedules it when the campaign has a time in the future.
     *
     * @param string $id Campaign id.
     * @return \Cake\Http\Response|null
     */
    public function start(string $id): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'put']);
        $campaign = $this->campaign($id, ['Templates']);
        if (!$campaign->isEditable()) {
            $this->Flash->error(__d('marketing', 'The campaign has already started.'));

            return $this->redirect(['action' => 'view', $id]);
        }
        if (trim(strip_tags((string)$campaign->content)) === '' && !str_contains((string)$campaign->content, '<img')) {
            $this->Flash->error(__d('marketing', 'The campaign has no content.'));

            return $this->redirect(['action' => 'view', $id]);
        }

        $scheduled = $campaign->scheduled;
        if ($scheduled !== null && $scheduled->isFuture()) {
            if ($campaign->status === MarketingCampaign::DRAFT) {
                $changed = $this->MarketingCampaigns->updateAll(
                    ['status' => MarketingCampaign::SCHEDULED, 'modified' => DateTime::now()],
                    ['id' => $id, 'status' => MarketingCampaign::DRAFT, 'scheduled' => $scheduled],
                );
                if (!$changed) {
                    $this->Flash->error(__d('marketing', 'This cannot be done with the campaign now.'));

                    return $this->redirect(['action' => 'view', $id]);
                }
            }
            $this->Flash->success(__d(
                'marketing',
                'The campaign will start at {0}.',
                $scheduled->i18nFormat('d. M. yyyy HH:mm'),
            ));
        } else {
            $count = (new CampaignSender())->start($campaign);
            $this->Flash->success(__d('marketing', 'Sending has started: {0} recipients queued.', $count));
        }

        return $this->redirect(['action' => 'view', $id]);
    }

    /**
     * @param string $id Campaign id.
     * @return \Cake\Http\Response|null
     */
    public function pause(string $id): ?Response
    {
        return $this->changeStatus($id, [MarketingCampaign::SENDING], MarketingCampaign::PAUSED);
    }

    /**
     * @param string $id Campaign id.
     * @return \Cake\Http\Response|null
     */
    public function resume(string $id): ?Response
    {
        return $this->changeStatus($id, [MarketingCampaign::PAUSED], MarketingCampaign::SENDING);
    }

    /**
     * Cancels sending; queued messages are skipped. A scheduled campaign goes back to a draft.
     *
     * @param string $id Campaign id.
     * @return \Cake\Http\Response|null
     */
    public function cancel(string $id): ?Response
    {
        $campaign = $this->campaign($id);
        if ($campaign->status === MarketingCampaign::SCHEDULED) {
            return $this->changeStatus($id, [MarketingCampaign::SCHEDULED], MarketingCampaign::DRAFT);
        }

        return $this->changeStatus(
            $id,
            [MarketingCampaign::SENDING, MarketingCampaign::PAUSED],
            MarketingCampaign::CANCELLED,
        );
    }

    /**
     * @param string $id Campaign id.
     * @param array<string> $from Allowed current statuses.
     * @param string $to New status.
     * @return \Cake\Http\Response|null
     */
    private function changeStatus(string $id, array $from, string $to): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'put']);
        $changed = $this->MarketingCampaigns->getConnection()->transactional(function () use ($id, $from, $to): int {
            $values = ['status' => $to, 'modified' => DateTime::now()];
            if ($to === MarketingCampaign::CANCELLED) {
                $values['finished'] = DateTime::now();
            }
            $changed = $this->MarketingCampaigns->updateAll($values, [
                'id' => $id,
                'owner_id' => $this->ownerId(),
                'status IN' => $from,
            ]);
            if ($changed && $to === MarketingCampaign::CANCELLED) {
                $this->MarketingCampaigns->Messages->updateAll(
                    ['status' => MarketingMessage::SKIPPED, 'error' => 'cancelled'],
                    ['campaign_id' => $id, 'status' => MarketingMessage::QUEUED],
                );
            }

            return $changed;
        });
        if ($changed) {
            $this->Flash->success(__d('marketing', 'The campaign is now: {0}.', MarketingCampaign::statuses()[$to]));
        } else {
            $this->Flash->error(__d('marketing', 'This cannot be done with the campaign now.'));
        }

        return $this->redirect(['action' => 'view', $id]);
    }

    /**
     * Copies a campaign into a new draft.
     *
     * @param string $id Campaign id.
     * @return \Cake\Http\Response|null
     */
    public function duplicate(string $id): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'put']);
        $source = $this->campaign($id);
        $campaign = $this->MarketingCampaigns->newEntity($source->draftData());
        $campaign->owner_id = $this->ownerId();
        $campaign->set('status', MarketingCampaign::DRAFT);
        $this->MarketingCampaigns->saveOrFail($campaign);

        return $this->redirect(['action' => 'edit', $campaign->id]);
    }

    /**
     * Only drafts may be deleted. Archive completed campaigns to keep public links and quota history.
     *
     * @param string $id Campaign id.
     * @return \Cake\Http\Response|null
     */
    public function delete(string $id): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'delete']);
        $this->MarketingCampaigns->getConnection()->transactional(function () use ($id): void {
            $campaign = $this->MarketingCampaigns->find()
                ->where(['id' => $id, 'owner_id' => $this->ownerId(), 'archived IS' => null])
                ->epilog('FOR UPDATE')->firstOrFail();
            if ($campaign->status === MarketingCampaign::DRAFT) {
                $this->MarketingCampaigns->deleteOrFail($campaign);
                $this->Flash->success(__d('marketing', 'The campaign has been deleted.'));
            } elseif ($campaign instanceof MarketingCampaign && $campaign->canArchive()) {
                $campaign->archived = DateTime::now();
                $this->MarketingCampaigns->saveOrFail($campaign);
                $this->Flash->success(__d('marketing', 'The campaign has been archived.'));
            } else {
                $this->Flash->error(__d('marketing', 'Cancel the campaign before you delete it.'));
            }
        });

        return $this->redirect(['action' => 'index']);
    }

    /**
     * @param string $id Campaign id.
     * @param array<string> $contain Associations.
     * @return \Marketing\Model\Entity\MarketingCampaign
     */
    private function campaign(string $id, array $contain = []): MarketingCampaign
    {
        /** @var \Marketing\Model\Entity\MarketingCampaign $campaign */
        $campaign = $this->MarketingCampaigns->find()
            ->contain(['MarketingTags', ...$contain])
            ->where(['MarketingCampaigns.id' => $id, 'MarketingCampaigns.owner_id' => $this->ownerId()])
            ->firstOrFail();

        return $campaign;
    }

    /**
     * Subscribed subscribers who would get the campaign now.
     *
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign.
     * @return int
     */
    private function recipientCount(MarketingCampaign $campaign): int
    {
        return $this->fetchTable('Marketing.MarketingSubscribers')
            ->find('recipients', campaign: $campaign)
            ->count();
    }
}
