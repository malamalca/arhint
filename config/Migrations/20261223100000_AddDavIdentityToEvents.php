<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddDavIdentityToEvents extends BaseMigration
{
    /**
     * Client-chosen filenames and UIDs are scoped to a calendar. Existing events keep their id-based URLs.
     *
     * @return void
     */
    public function change(): void
    {
        $this->table('events')
            ->addColumn('dav_uri', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('dav_uid', 'string', ['limit' => 255, 'null' => true])
            ->addIndex(['calendar_id', 'dav_uri'], ['unique' => true])
            ->addIndex(['calendar_id', 'dav_uid'], ['unique' => true])
            ->update();
    }
}
