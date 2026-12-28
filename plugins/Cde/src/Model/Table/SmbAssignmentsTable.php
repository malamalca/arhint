<?php
declare(strict_types=1);

namespace Cde\Model\Table;

use Cake\ORM\Table;

class SmbAssignmentsTable extends Table
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('cde_smb_assignments');
        $this->setPrimaryKey(['account_id', 'project_id']);
    }
}
