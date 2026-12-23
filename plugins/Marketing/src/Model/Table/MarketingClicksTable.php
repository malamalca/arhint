<?php
declare(strict_types=1);

namespace Marketing\Model\Table;

use Cake\ORM\Table;

/**
 * @method \Marketing\Model\Entity\MarketingClick newEmptyEntity()
 */
class MarketingClicksTable extends Table
{
    /**
     * @param array<string, mixed> $config Config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('marketing_clicks');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp', ['events' => ['Model.beforeSave' => ['created' => 'new']]]);
    }
}
