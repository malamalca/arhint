<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class LinkCdeAnnotationChanges extends BaseMigration
{
    /**
     * Link changes to the first comment without rewriting earlier review events.
     */
    public function change(): void
    {
        $this->table('cde_review_events')
            ->addColumn('annotation_id', 'integer', ['null' => true])
            ->addIndex(['annotation_id', 'action'])
            ->update();
    }
}
