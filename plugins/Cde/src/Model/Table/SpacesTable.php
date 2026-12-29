<?php
declare(strict_types=1);

namespace Cde\Model\Table;

use Cake\ORM\Table;

class SpacesTable extends Table
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('cde_spaces');
        $this->getSchema()->setColumnType('stages', 'json');
        $this->getSchema()->setColumnType('disabled_stages', 'json');
        $this->getSchema()->setColumnType('smb_report', 'json');
        $this->getSchema()->setColumnType('integrity_report', 'json');
        $this->setPrimaryKey('project_id');
        $this->belongsTo('Projects', ['className' => 'Projects.Projects', 'foreignKey' => 'project_id']);
    }
}
