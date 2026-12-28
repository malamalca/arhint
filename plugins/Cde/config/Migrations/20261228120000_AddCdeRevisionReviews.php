<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddCdeRevisionReviews extends BaseMigration
{
    public function change(): void
    {
        $this->table('cde_revisions')
            ->addColumn('reviewer_id', 'uuid', ['null' => true])
            ->addColumn('review_result', 'string', ['limit' => 16, 'null' => true])
            ->addColumn('review_version', 'integer', ['default' => 0])
            ->addIndex(['reviewer_id', 'review_result'])
            ->update();

        $this->table('cde_review_events')
            ->addColumn('revision_id', 'uuid')
            ->addColumn('actor_id', 'uuid')
            ->addColumn('reviewer_id', 'uuid', ['null' => true])
            ->addColumn('action', 'string', ['limit' => 16])
            ->addColumn('comment', 'text', ['null' => true])
            ->addColumn('created', 'datetime')
            ->addIndex(['revision_id', 'id'])
            ->addForeignKey('revision_id', 'cde_revisions', 'id')
            ->create();
    }
}
