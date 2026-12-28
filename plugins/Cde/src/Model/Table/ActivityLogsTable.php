<?php
declare(strict_types=1);

namespace Cde\Model\Table;

use Cake\ORM\Table;

class ActivityLogsTable extends Table
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('cde_activity_logs');
        $this->belongsTo('Revisions', ['className' => 'Cde.Revisions', 'joinType' => 'LEFT']);
    }
}
