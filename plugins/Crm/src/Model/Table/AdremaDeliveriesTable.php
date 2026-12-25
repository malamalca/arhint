<?php
declare(strict_types=1);

namespace Crm\Model\Table;

use Cake\ORM\Table;

class AdremaDeliveriesTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('adrema_deliveries');
        $this->belongsTo('Crm.Adremas', ['foreignKey' => 'adrema_id']);
    }
}
