<?php
declare(strict_types=1);

namespace Marketing\Model\Table;

use App\Lib\HtmlSanitizer;
use App\Model\Entity\Attachment;
use ArrayObject;
use Cake\Event\EventInterface;
use Cake\I18n\DateTime;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;
use InvalidArgumentException;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\UploadedFile;
use Marketing\Lib\CampaignUpload;
use Marketing\Lib\Tags;
use Marketing\Model\Entity\MarketingCampaign;
use Throwable;

/**
 * @property \Marketing\Model\Table\MarketingTemplatesTable&\Cake\ORM\Association\BelongsTo $Templates
 * @property \Marketing\Model\Table\MarketingProvidersTable&\Cake\ORM\Association\BelongsTo $Providers
 * @property \Marketing\Model\Table\MarketingMessagesTable&\Cake\ORM\Association\HasMany $Messages
 * @property \Marketing\Model\Table\MarketingLinksTable&\Cake\ORM\Association\HasMany $Links
 * @property \App\Model\Table\AttachmentsTable&\Cake\ORM\Association\HasMany $Attachments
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
        $this->hasMany('App.Attachments', [
            'foreignKey' => 'foreign_id',
            'conditions' => ['Attachments.model' => 'MarketingCampaign'],
            'dependent' => true,
            'cascadeCallbacks' => true,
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
     * Read bytes only once per sending batch. The shared MIME column is 30 characters,
     * so reconstruct long Office types from the verified extension.
     *
     * @param string $id Campaign.
     * @param bool $withData Include file bytes.
     * @return array<string, array>
     */
    public function files(string $id, bool $withData = false): array
    {
        $files = [];
        $query = $this->Attachments->find('forModel', model: 'MarketingCampaign', foreignId: $id);
        foreach ($query->orderBy(['filename' => 'ASC']) as $row) {
            /** @var \App\Model\Entity\Attachment $row */
            $path = $row->getFilePath();
            $mime = CampaignUpload::TYPES[$row->ext] ?? null;
            $available = $mime && is_file($path) && is_readable($path) && filesize($path) === $row->filesize;
            $file = [
                'id' => $row->id, 'filename' => $row->filename, 'size' => $row->filesize,
                'mimetype' => $mime ?? 'application/octet-stream', 'available' => $available,
            ];
            if ($withData && $available) {
                $file['data'] = file_get_contents($path);
                $file['available'] = is_string($file['data']) && strlen($file['data']) === $row->filesize;
            }
            $files[$row->filename] = $file;
        }

        return $files;
    }

    /**
     * A file has no parent until the editor saves its campaign. The controller checks
     * that every supplied ID belongs to this user and session.
     *
     * @param array $uploads Uploaded files.
     * @param bool $image Inserting a single image, otherwise attaching documents.
     * @return array
     */
    public function stageUploads(array $uploads, bool $image): array
    {
        $files = CampaignUpload::validate([], $uploads);
        if (!$files || ($image && count($files) !== 1)) {
            throw new InvalidArgumentException(__d('marketing', 'Invalid attachment.'));
        }
        foreach ($files as $file) {
            if ($image !== str_starts_with($file['mimetype'], 'image/')) {
                throw new InvalidArgumentException(__d('marketing', 'Unsupported file type or invalid filename.'));
            }
        }
        $created = [];
        try {
            return $this->getConnection()->transactional(function () use ($files, &$created): array {
                foreach ($files as $file) {
                    $this->storeFile(null, $file, $created);
                }

                $staged = $this->stagedFiles(array_column($created, 'id'));
                if (count($staged) !== count($files)) {
                    throw new InvalidArgumentException(__d('marketing', 'Upload failed. Please try again.'));
                }

                return $staged;
            });
        } catch (Throwable $e) {
            $this->cleanupFiles($created);
            throw $e;
        }
    }

    /**
     * @param array<string> $ids Authorized temporary attachment IDs.
     * @param bool $lock Lock for promotion.
     * @return array
     */
    public function stagedFiles(array $ids, bool $lock = false): array
    {
        if (!$ids) {
            return [];
        }
        $query = $this->Attachments->find()->where([
            'model' => 'MarketingCampaign', 'foreign_id IS' => null, 'id IN' => $ids,
            'created >=' => DateTime::now()->subDays(1),
        ]);
        if ($lock) {
            $query->epilog('FOR UPDATE');
        }
        $files = [];
        foreach ($query as $row) {
            /** @var \App\Model\Entity\Attachment $row */
            if (is_file($row->getFilePath()) && filesize($row->getFilePath()) === $row->filesize) {
                $files[$row->id] = [
                    'id' => $row->id, 'filename' => $row->filename, 'size' => $row->filesize,
                    'mimetype' => CampaignUpload::TYPES[$row->ext] ?? 'application/octet-stream',
                    'staged' => true,
                ];
            }
        }

        return $files;
    }

    /**
     * Remove abandoned uploads in batches, never files linked to a campaign.
     *
     * @return void
     */
    public function purgeUploads(): void
    {
        $conditions = [
            'model' => 'MarketingCampaign', 'foreign_id IS' => null, 'created <' => DateTime::now()->subDays(1),
        ];
        $ids = $this->Attachments->find()->select(['id'])->where($conditions)
            ->limit(50)->all()->extract('id')->toList();
        if (!$ids) {
            return;
        }
        $this->getConnection()->transactional(function () use ($conditions, $ids): void {
            $expired = $this->Attachments->find()->where($conditions + ['id IN' => $ids])->epilog('FOR UPDATE');
            foreach ($expired as $file) {
                $this->Attachments->deleteOrFail($file);
            }
        });
    }

    /**
     * @param string|null $id Campaign, or null until the form is saved.
     * @param array $file Validated file.
     * @param array<\App\Model\Entity\Attachment> $created For rollback.
     * @return void
     */
    private function storeFile(?string $id, array $file, array &$created): void
    {
        $attachment = new Attachment();
        $attachment->model = 'MarketingCampaign';
        $attachment->foreign_id = $id;
        $attachment->filename = $file['filename'];
        $attachment->ext = strtolower(pathinfo($file['filename'], PATHINFO_EXTENSION));
        $attachment->mimetype = strlen($file['mimetype']) > 30 ? 'application/octet-stream' : $file['mimetype'];
        $attachment->filesize = $file['size'];
        $stream = new Stream('php://temp', 'wb+');
        $stream->write($file['data']);
        $stream->rewind();
        $upload = new UploadedFile($stream, $file['size'], UPLOAD_ERR_OK, $file['filename']);
        $created[] = $attachment;
        $this->Attachments->saveOrFail($attachment, ['uploadedFilename' => [$file['filename'] => $upload]]);
    }

    /**
     * @param array<\App\Model\Entity\Attachment> $created Files created during the rolled back transaction.
     * @return void
     */
    private function cleanupFiles(array $created): void
    {
        foreach ($created as $attachment) {
            if ($attachment->id && is_file($attachment->getFilePath())) {
                unlink($attachment->getFilePath());
            }
        }
    }

    /**
     * Lock against a simultaneous scheduled start or another edit to the file set.
     *
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Draft or scheduled campaign.
     * @param array $uploads Files.
     * @param array $remove IDs to remove.
     * @param string|null $copyFrom Source campaign for duplication.
     * @param array<string> $staged Session-authorized uploads.
     * @return bool
     */
    public function saveDraft(
        MarketingCampaign $campaign,
        array $uploads = [],
        array $remove = [],
        ?string $copyFrom = null,
        array $staged = [],
    ): bool {
        $created = [];
        try {
            $save = function () use ($campaign, $uploads, $remove, $copyFrom, $staged, &$created): bool {
                if (!$campaign->isNew()) {
                    $current = $this->find()->where([
                        'id' => $campaign->id, 'owner_id' => $campaign->owner_id,
                        'status' => $campaign->status, 'archived IS' => null,
                    ])->epilog('FOR UPDATE')->first();
                    if (!$current || !$campaign->isEditable()) {
                        $campaign->setError('name', __d('marketing', 'The campaign has already started.'));

                        return false;
                    }
                }
                $existing = $campaign->isNew() ? [] : $this->files($campaign->id);
                $remaining = array_filter($existing, fn($file) => !in_array($file['id'], $remove, true));
                $pending = $this->stagedFiles($staged, true);
                if (count($pending) !== count($staged)) {
                    throw new InvalidArgumentException(__d('marketing', 'Invalid attachment.'));
                }
                $add = CampaignUpload::validate(array_merge($remaining, $pending), $uploads);
                if ($copyFrom !== null) {
                    $this->find()->where(['id' => $copyFrom, 'owner_id' => $campaign->owner_id])
                        ->epilog('FOR UPDATE')->firstOrFail();
                    $add = $this->files($copyFrom, true);
                    if (in_array(false, array_column($add, 'available'), true)) {
                        throw new InvalidArgumentException(__d('marketing', 'Invalid attachment.'));
                    }
                }
                if (!$this->save($campaign)) {
                    return false;
                }
                if ($staged) {
                    $this->Attachments->updateAll(['foreign_id' => $campaign->id], [
                        'model' => 'MarketingCampaign', 'foreign_id IS' => null, 'id IN' => $staged,
                    ]);
                }
                foreach ($add as $file) {
                    $this->storeFile($campaign->id, $file, $created);
                }
                foreach (array_diff_key($existing, $remaining) as $file) {
                    $this->Attachments->deleteOrFail($this->Attachments->get($file['id']));
                }

                return true;
            };

            return $this->getConnection()->transactional($save);
        } catch (Throwable $e) {
            $this->cleanupFiles($created);
            if (!$e instanceof InvalidArgumentException) {
                throw $e;
            }
            $campaign->setError('uploads', $e->getMessage());

            return false;
        }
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
        if (is_string($data['content'] ?? null)) {
            $data['content'] = HtmlSanitizer::clean($data['content'], email: true);
        }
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
        $validator->scalar('content')->allowEmptyString('content');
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
        $validator->boolean('crm_contacts');
        $validator->inList('tag_match', array_keys(MarketingCampaign::tagModes()));

        return $validator;
    }
}
