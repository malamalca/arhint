<?php
declare(strict_types=1);

namespace Marketing\Controller;

use App\Model\Entity\Attachment;
use Cake\Core\Configure;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Cake\I18n\DateTime;
use Cake\Routing\Router;
use InvalidArgumentException;
use Marketing\Filter\CampaignsFilter;
use Marketing\Lib\CampaignRenderer;
use Marketing\Lib\CampaignSender;
use Marketing\Lib\CampaignUpload;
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
            ->orderBy($params['order'] + ['MarketingCampaigns.id' => 'ASC']);
        $campaigns = $this->paginate($query);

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
        $errors = $this->paginate($problems, self::DETAIL_PAGINATION);
        $this->set(compact('campaign', 'errors', 'email'));
        if ($ajax) {
            $this->viewBuilder()->disableAutoLayout()->setTemplatePath('element')->setTemplate('delivery_problems');

            return;
        }

        $this->refreshClicks($campaign->id);
        $counts = $this->MarketingCampaigns->Messages->statusCounts($campaign->id);
        $linkQuery = $this->MarketingCampaigns->Links->find()
            ->where(['campaign_id' => $campaign->id])
            ->orderBy(['position' => 'ASC', 'id' => 'ASC']);
        $links = $this->paginate($linkQuery, ['scope' => 'links'] + self::DETAIL_PAGINATION);
        $unsubscribeQuery = $this->MarketingCampaigns->Messages->find()
            ->select(['email', 'name', 'unsubscribed_at'])
            ->where(['campaign_id' => $campaign->id, 'unsubscribed_at IS NOT' => null])
            ->orderBy(['unsubscribed_at' => 'DESC', 'id' => 'DESC']);
        $unsubscribes = $this->paginate($unsubscribeQuery, ['scope' => 'unsubscribes'] + self::DETAIL_PAGINATION);
        $clickers = $this->MarketingCampaigns->Messages->find()
            ->where(['campaign_id' => $campaign->id, 'clicks >' => 0])
            ->count();
        $recipients = $campaign->isEditable() ? $this->recipientCount($campaign) : null;

        $renderer = $this->previewRenderer($campaign);
        $attachments = array_filter($renderer->attachments(), fn($file) => !isset($file['contentId']));
        $this->set('imageWarning', $renderer->warning());
        $this->set(compact('counts', 'links', 'clickers', 'unsubscribes', 'recipients', 'attachments'));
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
            ->where(['campaign_id' => $campaign->id, 'id IN' => $clicked]);
        $query = $campaign->crm_contacts
            ? $messages->select(['id', 'contact_id', 'email', 'name'])
            : $this->MarketingCampaigns->Messages->Subscribers->find()
                ->select(['id', 'email', 'name'])
                ->where(['owner_id' => $this->ownerId(), 'id IN' => $messages->select(['subscriber_id'])]);
        $subscribers = $this->paginate($query->orderBy(['email' => 'ASC', 'id' => 'ASC']));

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

        $staged = [];
        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            $campaign = $this->MarketingCampaigns->patchEntity($campaign, $this->getRequest()->getData(), [
                'fields' => [
                    'name', 'subject', 'from_name', 'from_email', 'reply_to', 'template_id', 'provider_id',
                    'crm_contacts', 'tags', 'tag_match', 'track_clicks', 'content', 'scheduled',
                ],
            ]);
            if ($campaign->isNew()) {
                $campaign->owner_id = $this->ownerId();
                $campaign->set('status', MarketingCampaign::DRAFT);
            }
            $this->checkOwned($campaign);
            $uploads = $this->getRequest()->getData('uploads', []);
            $remove = $this->getRequest()->getData('remove_files', []);
            $ids = $this->getRequest()->getData('staged_files', []);
            $allowed = $this->sessionUploads();
            if (is_array($ids) && count($ids) <= CampaignUpload::MAX_FILES) {
                $staged = array_filter($ids, fn($key) => is_string($key) && isset($allowed[$key]));
            }
            if ($staged !== $ids) {
                $campaign->setError('uploads', __d('marketing', 'Invalid attachment.'));
            }
            if (
                !$campaign->getErrors() && is_array($uploads) && is_array($remove) &&
                $this->MarketingCampaigns->saveDraft($campaign, $uploads, $remove, staged: $staged)
            ) {
                if ($staged) {
                    $remaining = array_diff_key($allowed, array_flip($staged));
                    $this->getRequest()->getSession()->write($this->uploadKey(), $remaining);
                }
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

        $attachments = $id ? $this->MarketingCampaigns->files($id) : [];
        $attachments = array_merge($attachments, $this->MarketingCampaigns->stagedFiles($staged));
        $this->set(compact('campaign', 'templates', 'providers', 'tagCounts', 'attachments'));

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
     * @return string
     */
    private function uploadKey(): string
    {
        return 'Marketing.uploads.' . $this->ownerId() . '.' . $this->getCurrentUser()->id;
    }

    /**
     * @return array<string, int>
     */
    private function sessionUploads(): array
    {
        $uploads = $this->getRequest()->getSession()->read($this->uploadKey(), []);

        return array_filter($uploads, fn(int $expires) => $expires > time());
    }

    /**
     * Upload from the editor without creating or changing a campaign.
     *
     * @return \Cake\Http\Response
     */
    public function upload(): Response
    {
        $this->getRequest()->allowMethod(['post']);
        $uploads = $this->getRequest()->getData('uploads');
        $response = $this->getResponse()->withType('json');
        try {
            $files = $this->MarketingCampaigns->stageUploads(
                is_array($uploads) ? $uploads : [],
                $this->getRequest()->getData('kind') === 'image',
            );
        } catch (InvalidArgumentException $e) {
            return $response->withStatus(422)->withStringBody((string)json_encode(['error' => $e->getMessage()]));
        }
        $allowed = $this->sessionUploads();
        foreach ($files as $id => &$file) {
            $allowed[$id] = time() + 86400;
            $file['url'] = Router::url(['action' => 'stagedAttachment', $id]);
        }
        unset($file);
        $this->getRequest()->getSession()->write($this->uploadKey(), $allowed);

        return $response->withStringBody((string)json_encode(['files' => array_values($files)]));
    }

    /**
     * @param string $id Temporary attachment.
     * @return \Cake\Http\Response
     */
    public function stagedAttachment(string $id): Response
    {
        $this->getRequest()->allowMethod(['get']);
        if (!isset($this->sessionUploads()[$id])) {
            throw new NotFoundException();
        }
        /** @var \App\Model\Entity\Attachment $file */
        $file = $this->MarketingCampaigns->Attachments->find()
            ->where(['id' => $id, 'model' => 'MarketingCampaign', 'foreign_id IS' => null])->firstOrFail();

        return $this->fileResponse($file);
    }

    /**
     * @param string $id Campaign id.
     * @param string $fileId Attachment id.
     * @return \Cake\Http\Response
     */
    public function attachment(string $id, string $fileId): Response
    {
        $this->getRequest()->allowMethod(['get']);
        $campaign = $this->campaign($id);
        /** @var \App\Model\Entity\Attachment $file */
        $file = $this->MarketingCampaigns->Attachments
            ->find('forModel', model: 'MarketingCampaign', foreignId: $campaign->id)
            ->where(['id' => $fileId])->firstOrFail();

        return $this->fileResponse($file);
    }

    /**
     * @param \App\Model\Entity\Attachment $file Authorized attachment.
     * @return \Cake\Http\Response
     */
    private function fileResponse(Attachment $file): Response
    {
        $mime = CampaignUpload::TYPES[$file->ext] ?? null;
        if (!$mime || !is_file($file->getFilePath())) {
            throw new NotFoundException();
        }
        $inline = str_starts_with($mime, 'image/') && !$this->getRequest()->getQuery('download');

        return $this->getResponse()->withFile($file->getFilePath(), ['name' => $file->filename, 'download' => !$inline])
            ->withHeader('Content-Type', $mime)
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Security-Policy', "default-src 'none'; sandbox");
    }

    /**
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign with template.
     * @return \Marketing\Lib\CampaignRenderer
     */
    private function previewRenderer(MarketingCampaign $campaign): CampaignRenderer
    {
        return new CampaignRenderer(
            $campaign,
            $campaign->template,
            $this->MarketingCampaigns->files($campaign->id),
            fn(string $id) => Router::url(['action' => 'attachment', $campaign->id, $id]),
        );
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
        $html = $this->previewRenderer($campaign)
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

        $warning = $this->previewRenderer($campaign)->warning();
        if ($warning) {
            $this->Flash->error($warning);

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
            try {
                $count = (new CampaignSender())->start($campaign);
                $this->Flash->success(__d('marketing', 'Sending has started: {0} recipients queued.', $count));
            } catch (SendException $e) {
                $this->Flash->error($e->getMessage());
            }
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
        if (!$this->MarketingCampaigns->saveDraft($campaign, copyFrom: $source->id)) {
            $this->Flash->error(__d('marketing', 'The campaign could not be saved. Please, try again.'));

            return $this->redirect(['action' => 'view', $id]);
        }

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
     * Recipients who would get the campaign now.
     *
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign.
     * @return int
     */
    private function recipientCount(MarketingCampaign $campaign): int
    {
        return $this->MarketingCampaigns->Messages->Subscribers->recipientCount($campaign);
    }
}
