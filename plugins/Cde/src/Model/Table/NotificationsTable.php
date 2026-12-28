<?php
declare(strict_types=1);

namespace Cde\Model\Table;

use Cake\ORM\Table;

class NotificationsTable extends Table
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('cde_notifications');
        $this->belongsTo('ActivityLogs', [
            'className' => 'Cde.ActivityLogs', 'foreignKey' => 'activity_id', 'propertyName' => 'activity',
        ]);
    }
}
