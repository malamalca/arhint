<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddCdeDiscussionNotices extends BaseMigration
{
    /**
     * Reading an alert is independent of email delivery and publication receipts.
     */
    public function change(): void
    {
        $this->table('cde_notifications')
            ->addColumn('seen_at', 'datetime', ['null' => true])
            ->addIndex(['user_id', 'seen_at'])
            ->update();
        $this->table('cde_activity_logs')
            ->addColumn('annotation_id', 'integer', ['null' => true])
            ->update();
    }
}
