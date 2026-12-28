<?php
declare(strict_types=1);

namespace Cde\Model\Table;

use Cake\ORM\Table;

class RevisionsTable extends Table
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('cde_revisions');
        $this->getSchema()->setColumnType('document_metadata', 'json');
        $this->belongsTo('Documents', ['className' => 'Cde.Documents']);
    }
}
