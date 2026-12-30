<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddCdeReviewAnnotations extends BaseMigration
{
    /**
     * Existing comments remain valid without a location or BCF image.
     */
    public function change(): void
    {
        $this->table('cde_review_events')
            ->addColumn('anchor', 'text', ['null' => true])
            ->addColumn('snapshot', 'binary', ['null' => true, 'limit' => 16777215])
            ->update();
    }
}
