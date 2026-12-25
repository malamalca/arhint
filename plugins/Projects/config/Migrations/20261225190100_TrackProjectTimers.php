<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class TrackProjectTimers extends BaseMigration
{
    public function change(): void
    {
        // NULL denotes a manual or legacy entry. Only actual timer registrations participate in replay checks.
        $this->table('projects_workhours')
            ->addColumn('is_running', 'boolean', ['default' => null, 'null' => true])
            ->addIndex(['user_id', 'project_id', 'started'], ['name' => 'ix_workhour_timer'])
            ->update();
    }
}
