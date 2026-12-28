<?php
declare(strict_types=1);

namespace Cde\Model\Table;

use Cake\ORM\Table;

class ReviewEventsTable extends Table
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('cde_review_events');
        $this->belongsTo('Revisions', ['className' => 'Cde.Revisions']);
    }
}
