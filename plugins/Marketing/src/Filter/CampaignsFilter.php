<?php
declare(strict_types=1);

namespace Marketing\Filter;

use App\Filter\Filter;
use Cake\Validation\Validator;
use Marketing\Model\Entity\MarketingCampaign;

/**
 * Filter of the campaign list from `q`: status (active, finished or one status), sort and search terms.
 */
class CampaignsFilter extends Filter
{
    /**
     * Statuses of a campaign that is not finished.
     */
    public const ACTIVE = [
        MarketingCampaign::DRAFT, MarketingCampaign::SCHEDULED, MarketingCampaign::SENDING, MarketingCampaign::PAUSED,
        MarketingCampaign::REVIEW,
    ];

    /**
     * Statuses of a finished campaign.
     */
    public const FINISHED = [MarketingCampaign::SENT, MarketingCampaign::CANCELLED, MarketingCampaign::FAILED];

    /**
     * @inheritDoc
     */
    public function initialize(): void
    {
        $this->addField('status');
        $this->addField('sort');
    }

    /**
     * @param \Cake\Validation\Validator $validator Validator.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->allowEmptyString('status')
            ->inList('status', array_merge(['active', 'finished'], array_keys(MarketingCampaign::statuses())));
        $validator->allowEmptyString('sort')->inList('sort', ['newest', 'oldest', 'name']);

        return $validator;
    }

    /**
     * Conditions and order of the campaign query.
     *
     * @return array{conditions: array<mixed>, order: array<string, string>}
     */
    public function query(): array
    {
        $conditions = [];
        $status = $this->get('status');
        $errors = $this->getErrors();
        if (is_string($status) && !isset($errors['status'])) {
            $conditions['MarketingCampaigns.status IN'] = match ($status) {
                'active' => self::ACTIVE,
                'finished' => self::FINISHED,
                default => [$status],
            };
        }
        foreach ($this->getFields()['terms'] ?? [] as $term) {
            $like = '%' . addcslashes((string)$term, '%_\\') . '%';
            $conditions[] = ['OR' => [
                'MarketingCampaigns.name LIKE' => $like,
                'MarketingCampaigns.subject LIKE' => $like,
            ]];
        }

        $order = match (isset($errors['sort']) ? null : $this->get('sort')) {
            'oldest' => ['MarketingCampaigns.created' => 'ASC'],
            'name' => ['MarketingCampaigns.name' => 'ASC'],
            default => ['MarketingCampaigns.created' => 'DESC'],
        };

        return ['conditions' => $conditions, 'order' => $order];
    }
}
