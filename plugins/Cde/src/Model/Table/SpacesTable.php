<?php
declare(strict_types=1);

namespace Cde\Model\Table;

use Cake\ORM\Table;
use Cde\Lib\Location;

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

    /**
     * Never offer a linked project as a parent, or a parent of linked projects as a project.
     *
     * @return array{array<string, true>, array<string, true>}
     */
    public function reservedLocations(Location $location): array
    {
        $linked = $parents = [];
        foreach ($this->find()->select(['location_key', 'folder']) as $space) {
            $linked[$space->location_key] = true;
            if (str_contains($space->folder, '/') && $location->key($space->folder) === $space->location_key) {
                $parents[$location->key(explode('/', $space->folder, 2)[0])] = true;
            }
        }

        return [$linked, $parents];
    }
}
