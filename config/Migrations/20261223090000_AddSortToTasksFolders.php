<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Order of the task lists, set by the user in the task lists manager of the dashboard card.
 */
class AddSortToTasksFolders extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('tasks_folders')
            ->addColumn('sort', 'integer', [
                'default' => 0,
                'null' => false,
                'after' => 'user_created',
            ])
            ->update();
    }
}
