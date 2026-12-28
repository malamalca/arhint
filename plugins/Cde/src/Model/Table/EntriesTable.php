<?php
declare(strict_types=1);

namespace Cde\Model\Table;

use Cake\ORM\Table;

class EntriesTable extends Table
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('cde_entries');
        $this->setPrimaryKey('id');
        $this->setDisplayField('path');
        $this->belongsTo('Projects', ['className' => 'Projects.Projects', 'foreignKey' => 'project_id']);
    }
}
