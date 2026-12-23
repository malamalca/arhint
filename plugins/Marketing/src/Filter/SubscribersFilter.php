<?php
declare(strict_types=1);

namespace Marketing\Filter;

use App\Filter\Filter;
use Cake\Validation\Validator;
use Marketing\Model\Entity\MarketingSubscriber;

/**
 * Filter of the subscriber list from `q`: status, tag, sort and search terms.
 */
class SubscribersFilter extends Filter
{
    /**
     * @inheritDoc
     */
    public function initialize(): void
    {
        $this->addField('status');
        $this->addField('tag');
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
            ->inList('status', array_merge(['inactive'], array_keys(MarketingSubscriber::statuses())));
        $validator->allowEmptyString('tag');
        $validator->allowEmptyString('sort')->inList('sort', ['email', 'newest', 'oldest', 'name']);

        return $validator;
    }

    /**
     * Conditions and order of the subscriber query.
     *
     * @return array{conditions: array<mixed>, order: array<string, string>, tag: string|null}
     */
    public function query(): array
    {
        $conditions = [];
        $errors = $this->getErrors();
        $status = $this->get('status');
        if (is_string($status) && !isset($errors['status'])) {
            $conditions['status IN'] = $status === 'inactive'
                ? [MarketingSubscriber::UNSUBSCRIBED, MarketingSubscriber::BOUNCED, MarketingSubscriber::COMPLAINED]
                : [$status];
        }
        foreach ($this->getFields()['terms'] ?? [] as $term) {
            $like = '%' . addcslashes((string)$term, '%_\\') . '%';
            $conditions[] = ['OR' => ['email LIKE' => $like, 'name LIKE' => $like]];
        }
        $order = match (isset($errors['sort']) ? null : $this->get('sort')) {
            'newest' => ['created' => 'DESC'],
            'oldest' => ['created' => 'ASC'],
            'name' => ['name' => 'ASC', 'email' => 'ASC'],
            default => ['email' => 'ASC'],
        };
        $tag = $this->get('tag');

        return ['conditions' => $conditions, 'order' => $order, 'tag' => is_string($tag) && $tag !== '' ? $tag : null];
    }
}
