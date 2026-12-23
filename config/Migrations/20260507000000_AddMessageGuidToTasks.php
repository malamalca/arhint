<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddMessageGuidToTasks extends BaseMigration
{
    /**
     * Change Method.
     *
     * @return void
     */
    public function change()
    {
        // Already applied when Tasks was a plugin.
        if ($this->table('tasks')->hasColumn('message_guid')) {
            return;
        }

        $this->table('tasks')
            ->addColumn('message_guid', 'string', [
                'default' => null,
                'limit' => 255,
                'null' => true,
                'after' => 'foreign_id',
            ])
            ->update();
    }
}
